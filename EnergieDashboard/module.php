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
        $fmtYear = static fn($v): string => number_format((float)$v, 0, ',', '.') . ' kWh';
        $html = '<meta name="viewport" content="width=device-width, initial-scale=1"><style>
        *{box-sizing:border-box}
        html,body{margin:0;padding:0;background:#0b1118;color:#f4f7fb}
        .ed{font-family:Arial,Helvetica,sans-serif;background:#0b1118;color:#f4f7fb;width:100%;padding:10px;overflow:hidden}
        .head{display:flex;justify-content:space-between;align-items:center;margin:2px 2px 14px;gap:8px}
        .heading{font-size:18px;font-weight:750;letter-spacing:-.3px}.sub{font-size:10px;color:#8e9baa;margin-top:3px}
        .summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:7px;margin-bottom:14px}
        .summary-card{background:linear-gradient(145deg,#1b2937,#14202b);border:1px solid #293a49;border-radius:11px;padding:9px 7px;min-width:0}
        .summary-label{font-size:10px;color:#a8b7c5;margin-bottom:5px}
        .summary-value{font-size:clamp(12px,3.2vw,17px);font-weight:750;color:#fff;white-space:nowrap;letter-spacing:-.4px}
        .section-title{font-size:12px;font-weight:700;color:#e8eef4;margin:0 2px 8px}
        .section-sub{font-size:10px;font-weight:400;color:#8796a5;margin-left:4px}
        .device-card{background:#151f29;border:1px solid #263441;border-radius:12px;padding:10px;margin-bottom:8px;min-width:0}
        .device-card.top{border-color:#277fc0;background:linear-gradient(135deg,#192b3b,#151f29 70%)}
        .device-head{display:flex;align-items:center;gap:7px;margin-bottom:8px;min-width:0}
        .rank{width:22px;height:22px;flex:0 0 22px;border-radius:7px;background:#293846;color:#b9c7d4;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700}
        .top .rank{background:#167ac0;color:#fff}
        .device-name{font-size:12px;font-weight:700;overflow-wrap:anywhere;flex:1}
        .today-block{display:flex;justify-content:flex-end;align-items:baseline;gap:8px;margin:0 0 7px}
        .today-label{display:none}.today-value{font-size:16px;font-weight:750;color:#fff;white-space:nowrap;font-variant-numeric:tabular-nums}
        .bar{height:7px;background:#344351;border-radius:10px;overflow:hidden;margin-bottom:9px}
        .bar-fill{height:100%;border-radius:10px;background:linear-gradient(90deg,#168ee8,#43b5ff)}\n        .bar-yesterday .bar-fill{background:linear-gradient(90deg,#36b86b,#70df91)}\n        .stat-bar{height:6px;background:#344351;border-radius:8px;overflow:hidden;margin-top:7px}.stat-bar-fill{height:100%;border-radius:8px;background:linear-gradient(90deg,#36b86b,#70df91)}
        .stats{display:grid;grid-template-columns:1fr 1fr;gap:6px}
        .stat{background:#202d39;border-radius:8px;padding:7px 8px;min-width:0}
        .stat-label{font-size:9px;color:#a5b3c0;margin-bottom:4px}
        .stat-value{font-size:12px;font-weight:700;color:#f4f7fb;white-space:nowrap;font-variant-numeric:tabular-nums}
        .yesterday .stat-value{color:#65c987}.year .stat-value{color:#72c99a}
        .updated{font-size:10px;color:#71808e;text-align:right;padding:8px 2px 2px}
        @media(max-width:390px){.ed{padding:8px 7px}.summary{gap:5px}.summary-card{padding:8px 5px}.summary-label{font-size:9px}.summary-value{font-size:clamp(11px,3vw,15px)}.device-card{padding:9px}.today-value{font-size:15px}.stat{padding:7px}.stat-value{font-size:11px}}
        </style><div class="ed"><div class="head"><div><div class="heading">Stromverbrauch</div><div class="sub">Verbrauchsübersicht deiner Geräte</div></div></div><div class="summary">';
        foreach (['today'=>'Heute','yesterday'=>'Gestern','year'=>'Jahr'] as $key=>$label) {
            $html .= '<div class="summary-card"><div class="summary-label">' . $label . '</div><div class="summary-value">' . ($key === 'year' ? $fmtYear($data['totals'][$key]) : $fmt($data['totals'][$key])) . '</div></div>';
        }
        $html .= '</div><div class="section-title">Geräte-Ranking <span class="section-sub">nach Tagesverbrauch</span></div>';
        foreach ($sources as $index=>$source) {
            $todayWidth = min(100, ((float)$source['today'] / $maxToday) * 100);
            $yesterdayWidth = min(100, ((float)$source['yesterday'] / $maxYesterday) * 100);
            $html .= '<section class="device-card' . ($index === 0 && (float)$source['today'] > 0 ? ' top' : '') . '"><div class="device-head"><div class="rank">' . ($index + 1) . '</div><div class="device-name">' . htmlspecialchars($source['name'], ENT_QUOTES, 'UTF-8') . '</div><span class="today-value">' . $fmt($source['today']) . '</span></div>';
            $html .= '<div class="bar"><div class="bar-fill" style="width:' . number_format($todayWidth, 2, '.', '') . '%"></div></div>';
            $html .= '<div class="stats"><div class="stat yesterday"><div class="stat-label">GESTERN</div><div class="stat-value">' . $fmt($source['yesterday']) . '</div><div class="stat-bar bar-yesterday"><div class="stat-bar-fill" style="width:' . number_format($yesterdayWidth, 2, '.', '') . '%"></div></div></div><div class="stat year"><div class="stat-label">JAHR</div><div class="stat-value">' . $fmtYear($source['year']) . '</div></div></div></section>';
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
