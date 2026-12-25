<?php

declare(strict_types=1);

class EnergieDashboard extends IPSModule
{
    private const TIMER_INTERVAL = 60000;

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Sources', '[]');
        $this->RegisterPropertyInteger('RetentionDays', 800);
        $this->RegisterPropertyInteger('ArchiveID', 0);
        $this->RegisterPropertyInteger('TotalVariableID', 0);
        $this->RegisterAttributeString('Samples', '{}');
        $this->RegisterVariableString('HTML', 'HTML Dashboard', '~HTMLBox');
        $this->RegisterTimer('Collect', self::TIMER_INTERVAL, 'EDASH_Collect($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('Collect', self::TIMER_INTERVAL);

        $totalID = $this->ReadPropertyInteger('TotalVariableID');
        if ($totalID > 0 && IPS_VariableExists($totalID)) {
            $this->RegisterMessage($totalID, VM_UPDATE);
            $this->RegisterReference($totalID);
        }
        foreach ($this->GetConfiguredSources() as $source) {
            $id = $source['VariableID'];
            if (IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
                $this->RegisterReference($id);
            }
        }
        $this->Collect();
    }

    public function GetConfigurationForm()
    {
        $form = file_get_contents(__DIR__ . '/form.json');
        return $form === false ? '{"elements":[],"actions":[]}' : $form;
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE) {
            $this->CollectSource((int)$SenderID);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'Refresh') {
            $this->Collect();
        }
    }

    public function Collect()
    {
        $now = time();
        foreach ($this->GetConfiguredSources() as $source) {
            $this->CollectSource($source['VariableID'], $now);
        }
        $this->PruneSamples($now);
        $this->UpdateHTMLVariable();
    }

    public function GetDashboardData(): array
    {
        $now = time();
        $today = strtotime('today', $now);
        $yesterday = strtotime('-1 day', $today);
        $month = strtotime(date('Y-m-01 00:00:00', $now));
        $prevMonth = strtotime('-1 month', $month);
        $year = strtotime(date('Y-01-01 00:00:00', $now));
        $prevYear = strtotime('-1 year', $year);
        $rows = [];
        $daily = [];
        $monthly = [];
        for ($i = 29; $i >= 0; $i--) {
            $ts = strtotime('-' . $i . ' days', $today);
            $daily[date('Y-m-d', $ts)] = 0.0;
        }
        for ($i = 11; $i >= 0; $i--) {
            $ts = strtotime('-' . $i . ' months', $month);
            $monthly[date('Y-m', $ts)] = 0.0;
        }

        foreach ($this->GetConfiguredSources() as $source) {
            $id = (int)$source['VariableID'];
            $todayValue = $this->GetCounterAggregate($id, 1, $today, $now);
            $yesterdayValue = $this->GetCounterAggregate($id, 1, $yesterday, $today - 1);
            $monthValue = $this->GetCounterAggregate($id, 1, $month, $now);
            $prevMonthValue = $this->GetCounterAggregate($id, 1, $prevMonth, $month - 1);
            $yearValue = $this->GetCounterAggregate($id, 1, $year, $now);
            $prevYearValue = $this->GetCounterAggregate($id, 1, $prevYear, $year - 1);
            $rows[] = [
                'name'=>$source['Name'], 'variableID'=>$id,
                'today'=>$todayValue, 'yesterday'=>$yesterdayValue,
                'month'=>$monthValue, 'previousMonth'=>$prevMonthValue,
                'year'=>$yearValue, 'previousYear'=>$prevYearValue, 'total'=>0.0
            ];
            foreach ($daily as $date => &$value) {
                $start = strtotime($date . ' 00:00:00');
                $value += $this->GetCounterAggregate($id, 1, $start, min($start + 86400 - 1, $now));
            }
            unset($value);
            foreach ($monthly as $date => &$value) {
                $start = strtotime($date . '-01 00:00:00');
                $value += $this->GetCounterAggregate($id, 3, $start, min(strtotime('+1 month', $start) - 1, $now));
            }
            unset($value);
        }
        $totalID = $this->ReadPropertyInteger('TotalVariableID');
        $totals = [
            'today'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $today, $now) : 0.0,
            'yesterday'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $yesterday, $today - 1) : 0.0,
            'month'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $month, $now) : 0.0,
            'previousMonth'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $prevMonth, $month - 1) : 0.0,
            'year'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $year, $now) : 0.0,
            'previousYear'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $prevYear, $year - 1) : 0.0
        ];
        return [
            'generatedAt'=>date(DATE_ATOM, $now), 'unit'=>'kWh',
            'totals'=>[
                'today'=>$totals['today'], 'yesterday'=>$totals['yesterday'],
                'month'=>$totals['month'], 'previousMonth'=>$totals['previousMonth'],
                'year'=>$totals['year'], 'previousYear'=>$totals['previousYear']
            ],
            'sources'=>$rows,
            'daily'=>array_map(static fn($k,$v)=>['date'=>$k,'value'=>round($v,3)],array_keys($daily),array_values($daily)),
            'monthly'=>array_map(static fn($k,$v)=>['month'=>$k,'value'=>round($v,3)],array_keys($monthly),array_values($monthly))
        ];
    }

    private function GetCounterAggregate(int $variableID, int $level, int $start, int $end): float
    {
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) || $end < $start) return 0.0;
        if (AC_GetAggregationType($archiveID, $variableID) !== 1) {
            $this->SendDebug('Aggregation', 'Variable ' . $variableID . ' ist nicht als Zähler konfiguriert.', 0);
            return 0.0;
        }
        $entries = AC_GetAggregatedValues($archiveID, $variableID, $level, $start, $end, 0);
        $sum = 0.0;
        foreach ($entries as $entry) {
            if (isset($entry['Avg']) && is_numeric($entry['Avg'])) $sum += (float)$entry['Avg'];
        }
        return round($sum, 3);
    }

    private function UpdateHTMLVariable(): void
    {
        $data = $this->GetDashboardData();
        $sources = $data['sources'];
        usort($sources, static fn($a, $b) => $b['today'] <=> $a['today']);
        $maxToday = max(0.001, ...array_column($sources, 'today'));
        $maxYesterday = max(0.001, ...array_column($sources, 'yesterday'));
        $maxYear = max(0.001, ...array_column($sources, 'year'));
        $fmt = static fn($v): string => number_format((float)$v, 2, ',', '.') . ' kWh';
        $html = '<meta name="viewport" content="width=device-width, initial-scale=1"><style>
        *{box-sizing:border-box}
        html,body{margin:0;padding:0;background:#050505;color:#f5f5f5}
        .ed{font-family:Arial,Helvetica,sans-serif;background:#050505;color:#f5f5f5;width:100%;padding:12px 10px;overflow:hidden}
        .source{display:grid;grid-template-columns:minmax(105px,1.05fr) minmax(0,2fr);gap:12px;padding:13px 2px 15px;border-bottom:1px solid #252525;align-items:center}
        .device{min-width:0}.name{font-size:14px;font-weight:600;line-height:1.25;overflow-wrap:anywhere;margin-bottom:17px}
        .power{font-size:17px;font-weight:600;text-align:center;white-space:nowrap;color:#f2f2f2}
        .rows{display:flex;flex-direction:column;gap:10px;min-width:0}
        .meter-row{display:grid;grid-template-columns:52px minmax(45px,1fr) 76px;gap:8px;align-items:center;min-width:0}
        .period{font-size:12px;color:#f0f0f0;white-space:nowrap}
        .amount{font-size:12px;text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
        .track{height:14px;border-radius:10px;background:#777;overflow:hidden;position:relative}
        .track:after{content:"";position:absolute;inset:0;background:repeating-linear-gradient(to right,transparent 0,transparent calc(16.666% - 1px),rgba(255,255,255,.75) calc(16.666% - 1px),rgba(255,255,255,.75) 16.666%);pointer-events:none}
        .fill{height:100%;border-radius:10px 0 0 10px;min-width:3px}
        .today{background:#168ee8}.yesterday{background:#34a853}.year{background:#42a65a}
        .updated{font-size:10px;color:#777;text-align:right;padding:12px 2px 2px}
        @media(max-width:390px){.ed{padding:9px 7px}.source{grid-template-columns:minmax(88px,.9fr) minmax(0,2fr);gap:8px}.meter-row{grid-template-columns:46px minmax(35px,1fr) 69px;gap:6px}.name{font-size:13px}.period,.amount{font-size:11px}.power{font-size:15px}}
        .summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin:2px 0 16px}
        .summary-card{background:#18232d;border:1px solid #293744;border-radius:11px;padding:11px 9px;min-width:0}
        .summary-label{font-size:11px;color:#aab8c5;margin-bottom:6px}
        .summary-value{font-size:clamp(16px,4vw,22px);font-weight:700;color:#fff;white-space:nowrap}
        .section-title{font-size:14px;font-weight:700;color:#e8eef4;margin:8px 2px 5px}
        </style><div class="ed"><div class="summary">'; 
        foreach (['today'=>'Heute gesamt','yesterday'=>'Gestern gesamt','year'=>'Jahr gesamt'] as $key=>$label) {
            $html .= '<div class="summary-card"><div class="summary-label">' . $label . '</div><div class="summary-value">' . $fmt($data['totals'][$key]) . '</div></div>';
        }
        $html .= '</div><div class="section-title">Geräte-Ranking · sortiert nach Tagesverbrauch</div>';
        foreach ($sources as $source) {
            $todayWidth = min(100, ((float)$source['today'] / $maxToday) * 100);
            $yesterdayWidth = min(100, ((float)$source['yesterday'] / $maxYesterday) * 100);
            $yearWidth = min(100, ((float)$source['year'] / $maxYear) * 100);
            $power = $this->GetCurrentPowerW((int)$source['variableID']);
            $html .= '<section class="source"><div class="device"><div class="name">'
                . htmlspecialchars($source['name'], ENT_QUOTES, 'UTF-8')
                . '</div><div class="power">' . number_format($power, 1, ',', '.') . ' W</div></div><div class="rows">';
            foreach ([
                ['label'=>'heute','value'=>$source['today'],'width'=>$todayWidth,'class'=>'today'],
                ['label'=>'gestern','value'=>$source['yesterday'],'width'=>$yesterdayWidth,'class'=>'yesterday'],
                ['label'=>'Jahr','value'=>$source['year'],'width'=>$yearWidth,'class'=>'year']
            ] as $row) {
                $html .= '<div class="meter-row"><span class="period">' . $row['label'] . '</span><div class="track"><div class="fill ' . $row['class'] . '" style="width:' . number_format($row['width'], 2, '.', '') . '%"></div></div><span class="amount">' . $fmt($row['value']) . '</span></div>';
            }
            $html .= '</div></section>';
        }
        $html .= '<div class="updated">Aktualisiert: ' . date('d.m.Y H:i:s') . '</div></div>';
        SetValue($this->GetIDForIdent('HTML'), $html);
    }

    private function GetCurrentPowerW(int $variableID): float
    {
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID)) return 0.0;
        $values = AC_GetLoggedValues($archiveID, $variableID, 0, time(), 2);
        if (!is_array($values) || count($values) < 2) return 0.0;
        // AC_GetLoggedValues liefert die neuesten Werte zuerst.
        $newer = $values[0];
        $older = $values[1];
        $seconds = (int)$newer['TimeStamp'] - (int)$older['TimeStamp'];
        $delta = (float)$newer['Value'] - (float)$older['Value'];
        if ($seconds <= 0 || $delta < 0) return 0.0;
        return round(($delta * 3600000) / $seconds, 1);
    }

    private function GetArchiveConsumption(int $variableID, int $start, int $end, array $fallback): float
    {
        if ($end <= $start) return 0.0;
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID > 0 && IPS_InstanceExists($archiveID)) {
            // Letzten Zählerstand zu beiden Zeitpunkten direkt aus dem Archiv holen.
            $from = AC_GetLoggedValues($archiveID, $variableID, 0, $start, 1);
            $to = AC_GetLoggedValues($archiveID, $variableID, 0, $end, 1);
            if (isset($from[0]['Value'], $to[0]['Value'])) {
                $delta = (float)$to[0]['Value'] - (float)$from[0]['Value'];
                return $delta >= 0 ? round($delta, 3) : 0.0;
            }
        }
        return $this->GetConsumption($fallback, $start, $end);
    }

    private function GetArchiveHistory(int $variableID): array
    {
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID)) return [];
        $start = time() - max(90, $this->ReadPropertyInteger('RetentionDays')) * 86400;
        $values = AC_GetLoggedValues($archiveID, $variableID, $start, time(), 0);
        if (!is_array($values)) return [];
        $history = [];
        foreach ($values as $entry) {
            if (!isset($entry['TimeStamp'], $entry['Value']) || !is_numeric($entry['Value'])) continue;
            $history[] = ['t'=>(int)$entry['TimeStamp'], 'v'=>(float)$entry['Value']];
        }
        usort($history, static fn($a,$b) => $a['t'] <=> $b['t']);
        $previous = AC_GetLoggedValues($archiveID, $variableID, 0, $start - 1, 1);
        if (is_array($previous) && isset($previous[0]['TimeStamp'], $previous[0]['Value'])) {
            array_unshift($history, ['t'=>(int)$previous[0]['TimeStamp'], 'v'=>(float)$previous[0]['Value']]);
        }
        return $history;
    }

    private function RenderSvgChart(array $items, string $key, string $label): string
    {
        if (count($items) < 2) return '<div style="color:#718096;padding:12px">Noch nicht genügend Archivwerte für ein Diagramm.</div>';
        $values = array_map(static fn($item) => (float)$item['value'], $items);
        $max = max(0.001, max($values));
        $width = 640; $height = 190; $left = 34; $right = 10; $top = 12; $bottom = 28;
        $points = [];
        $count = count($items);
        foreach ($items as $i=>$item) {
            $x = $left + ($count <= 1 ? 0 : $i * ($width-$left-$right) / ($count-1));
            $y = $top + ($height-$top-$bottom) * (1 - ((float)$item['value'] / $max));
            $points[] = round($x,1) . ',' . round($y,1);
        }
        $polyline = implode(' ', $points);
        return '<svg viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'" style="display:block;width:100%;height:auto;max-height:220px">'
            . '<line x1="'.$left.'" y1="'.($height-$bottom).'" x2="'.$width.'" y2="'.($height-$bottom).'" stroke="#cbd5e1"/>'
            . '<polyline points="'.$polyline.'" fill="none" stroke="#2684c7" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>'
            . '<text x="'.$left.'" y="'.($height-7).'" font-size="11" fill="#64748b">'.htmlspecialchars((string)($items[0][$key] ?? ''),ENT_QUOTES,'UTF-8').'</text>'
            . '<text x="'.($width-$right).'" y="'.($height-7).'" text-anchor="end" font-size="11" fill="#64748b">'.htmlspecialchars((string)($items[$count-1][$key] ?? ''),ENT_QUOTES,'UTF-8').'</text></svg>';
    }

    private function CollectSource(int $variableID, ?int $timestamp = null): void
    {
        if (!IPS_VariableExists($variableID)) return;
        $value = GetValue($variableID);
        if (!is_numeric($value)) return;

        $samples = json_decode($this->ReadAttributeString('Samples'), true) ?: [];
        $key = (string)$variableID;
        $samples[$key] = $samples[$key] ?? [];
        $timestamp = $timestamp ?? time();
        $last = end($samples[$key]);

        if ($last && $timestamp <= (int)$last['t']) return;
        $samples[$key][] = ['t'=>$timestamp, 'v'=>(float)$value];
        $this->WriteAttributeString('Samples', json_encode($samples, JSON_PRESERVE_ZERO_FRACTION));
    }

    private function GetConsumption(array $history, int $start, int $end): float
    {
        if ($end <= $start || count($history) < 2) return 0.0;
        $before = null;
        $after = null;
        foreach ($history as $sample) {
            $t = (int)$sample['t'];
            if ($t <= $start) {
                $before = $sample;
            }
            if ($t <= $end) {
                $after = $sample;
            } else {
                break;
            }
        }

        // Bei einer frisch angelegten Instanz gibt es noch keinen Messpunkt
        // vor Periodenbeginn. Dann den ersten Messpunkt innerhalb des
        // Zeitraums als Start-Basis verwenden (Teilzeitraum statt immer 0).
        if ($before === null && isset($history[0]) && (int)$history[0]['t'] >= $start && (int)$history[0]['t'] <= $end) {
            $before = $history[0];
        }

        if ($before === null || $after === null) return 0.0;
        $delta = (float)$after['v'] - (float)$before['v'];
        return $delta >= 0 ? round($delta, 3) : 0.0;
    }

    private function GetLifetimeConsumption(array $history): float
    {
        $total = 0.0;
        for ($i=1; $i<count($history); $i++) {
            $delta = (float)$history[$i]['v'] - (float)$history[$i-1]['v'];
            if ($delta > 0) $total += $delta;
        }
        return round($total, 3);
    }

    private function PruneSamples(int $now): void
    {
        $cutoff = $now - max(90, $this->ReadPropertyInteger('RetentionDays')) * 86400;
        $samples = json_decode($this->ReadAttributeString('Samples'), true) ?: [];
        foreach ($samples as &$history) {
            $anchor = null;
            foreach ($history as $index => $sample) {
                if ((int)$sample['t'] <= $cutoff) $anchor = $index; else break;
            }
            if ($anchor !== null && $anchor > 0) $history = array_slice($history, $anchor);
        }
        unset($history);
        $this->WriteAttributeString('Samples', json_encode($samples, JSON_PRESERVE_ZERO_FRACTION));
    }

    private function GetConfiguredSources(): array
    {
        $configured = json_decode($this->ReadPropertyString('Sources'), true) ?: [];
        $result = [];
        foreach ($configured as $source) {
            $name = trim((string)($source['Name'] ?? ''));
            $id = (int)($source['VariableID'] ?? 0);
            if ($name !== '' && $id > 0) $result[] = ['Name'=>$name, 'VariableID'=>$id];
        }
        return $result;
    }
}
