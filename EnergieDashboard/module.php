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
        $this->RegisterAttributeString('Samples', '{}');
        $this->RegisterVariableString('HTML', 'HTML Dashboard', '~HTMLBox');
        $this->RegisterTimer('Collect', self::TIMER_INTERVAL, 'EDASH_Collect($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('Collect', self::TIMER_INTERVAL);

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
        $todayStart = strtotime('today', $now);
        $yesterdayStart = $todayStart - 86400;
        $monthStart = strtotime(date('Y-m-01 00:00:00', $now));
        $previousMonthStart = strtotime('-1 month', $monthStart);
        $yearStart = strtotime(date('Y-01-01 00:00:00', $now));
        $previousYearStart = strtotime('-1 year', $yearStart);
        $samples = json_decode($this->ReadAttributeString('Samples'), true) ?: [];
        $rows = [];
        $daily = [];
        $monthly = [];

        for ($i = 29; $i >= 0; $i--) {
            $start = strtotime('-' . $i . ' days', $todayStart);
            $daily[date('Y-m-d', $start)] = 0.0;
        }
        for ($i = 11; $i >= 0; $i--) {
            $start = strtotime('-' . $i . ' months', $monthStart);
            $monthly[date('Y-m', $start)] = 0.0;
        }

        foreach ($this->GetConfiguredSources() as $source) {
            $history = $samples[(string)$source['VariableID']] ?? [];
            $row = [
                'name' => $source['Name'],
                'variableID' => $source['VariableID'],
                'today' => $this->GetConsumption($history, $todayStart, $now),
                'yesterday' => $this->GetConsumption($history, $yesterdayStart, $todayStart),
                'month' => $this->GetConsumption($history, $monthStart, $now),
                'previousMonth' => $this->GetConsumption($history, $previousMonthStart, $monthStart),
                'year' => $this->GetConsumption($history, $yearStart, $now),
                'previousYear' => $this->GetConsumption($history, $previousYearStart, $yearStart),
                'total' => $this->GetLifetimeConsumption($history)
            ];
            $rows[] = $row;

            foreach ($daily as $date => &$value) {
                $start = strtotime($date . ' 00:00:00');
                $value += $this->GetConsumption($history, $start, min($start + 86400, $now));
            }
            unset($value);

            foreach ($monthly as $date => &$value) {
                $start = strtotime($date . '-01 00:00:00');
                $value += $this->GetConsumption($history, $start, min(strtotime('+1 month', $start), $now));
            }
            unset($value);
        }

        $sum = static fn(string $field): float => array_sum(array_column($rows, $field));
        return [
            'generatedAt' => date(DATE_ATOM, $now),
            'unit' => 'kWh',
            'totals' => [
                'today' => $sum('today'), 'yesterday' => $sum('yesterday'),
                'month' => $sum('month'), 'previousMonth' => $sum('previousMonth'),
                'year' => $sum('year'), 'previousYear' => $sum('previousYear')
            ],
            'sources' => $rows,
            'daily' => array_map(static fn($k,$v) => ['date'=>$k,'value'=>round($v,3)], array_keys($daily), array_values($daily)),
            'monthly' => array_map(static fn($k,$v) => ['month'=>$k,'value'=>round($v,3)], array_keys($monthly), array_values($monthly))
        ];
    }


    private function UpdateHTMLVariable(): void
    {
        $data = $this->GetDashboardData();
        $fmt = static fn($v): string => number_format((float)$v, 2, ',', '.') . ' kWh';
        $html = '<div style="font-family:Arial,sans-serif;color:#243447;padding:12px">'
            . '<h2>Stromverbrauch</h2><div style="display:flex;flex-wrap:wrap;gap:12px">';
        foreach (['today'=>'Heute','yesterday'=>'Gestern','month'=>'Dieser Monat','year'=>'Dieses Jahr'] as $key=>$label) {
            $html .= '<div style="background:#edf3f8;border-radius:10px;padding:14px;min-width:130px;flex:1">'
                . '<div style="font-size:13px;color:#526579">' . $label . '</div><strong style="font-size:24px">'
                . $fmt($data['totals'][$key]) . '</strong></div>';
        }
        $html .= '</div><h3>Verbrauch je Quelle</h3><table style="width:100%;border-collapse:collapse">'
            . '<tr><th style="text-align:left;padding:8px;border-bottom:1px solid #ccd5df">Verbraucher</th>'
            . '<th style="text-align:right;padding:8px;border-bottom:1px solid #ccd5df">Heute</th>'
            . '<th style="text-align:right;padding:8px;border-bottom:1px solid #ccd5df">Gestern</th>'
            . '<th style="text-align:right;padding:8px;border-bottom:1px solid #ccd5df">Monat</th>'
            . '<th style="text-align:right;padding:8px;border-bottom:1px solid #ccd5df">Jahr</th></tr>';
        foreach ($data['sources'] as $source) {
            $html .= '<tr><td style="padding:8px;border-bottom:1px solid #e1e6eb">' . htmlspecialchars($source['name'], ENT_QUOTES, 'UTF-8') . '</td>';
            foreach (['today','yesterday','month','year'] as $key) {
                $html .= '<td style="text-align:right;padding:8px;border-bottom:1px solid #e1e6eb">' . $fmt($source[$key]) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table><div style="font-size:11px;color:#718096;margin-top:10px">Aktualisiert: '
            . date('d.m.Y H:i:s') . '</div></div>';
        SetValue($this->GetIDForIdent('HTML'), $html);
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
