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
        $this->RegisterAttributeString('SourceMeta', '{}');

        $this->RegisterTimer('Collect', self::TIMER_INTERVAL, 'EDASH_Collect($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->SetTimerInterval('Collect', self::TIMER_INTERVAL);
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        foreach ($this->GetConfiguredSources() as $source) {
            $id = $source['VariableID'];
            if (IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
                $this->RegisterReference($id);
            }
        }

        $this->Collect();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === VM_UPDATE) {
            $this->CollectSource((int)$SenderID);
        }
    }

    public function Collect()
    {
        $now = time();
        foreach ($this->GetConfiguredSources() as $source) {
            $this->CollectSource($source['VariableID'], $now);
        }
        $this->PruneSamples($now);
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
        $sources = $this->GetConfiguredSources();
        $rows = [];
        $dailySeries = [];
        $monthlySeries = [];

        for ($i = 29; $i >= 0; $i--) {
            $day = strtotime('-' . $i . ' days', $todayStart);
            $dailySeries[date('Y-m-d', $day)] = 0.0;
        }
        for ($i = 11; $i >= 0; $i--) {
            $month = strtotime('-' . $i . ' months', $monthStart);
            $monthlySeries[date('Y-m', $month)] = 0.0;
        }

        foreach ($sources as $source) {
            $key = (string)$source['VariableID'];
            $history = $samples[$key] ?? [];
            $today = $this->GetConsumption($history, $todayStart, $now);
            $yesterday = $this->GetConsumption($history, $yesterdayStart, $todayStart);
            $month = $this->GetConsumption($history, $monthStart, $now);
            $previousMonth = $this->GetConsumption($history, $previousMonthStart, $monthStart);
            $year = $this->GetConsumption($history, $yearStart, $now);
            $previousYear = $this->GetConsumption($history, $previousYearStart, $yearStart);
            $rows[] = [
                'name' => $source['Name'],
                'variableID' => $source['VariableID'],
                'today' => $today,
                'yesterday' => $yesterday,
                'month' => $month,
                'previousMonth' => $previousMonth,
                'year' => $year,
                'previousYear' => $previousYear,
                'total' => $this->GetLifetimeConsumption($history)
            ];

            foreach ($dailySeries as $date => &$sum) {
                $start = strtotime($date . ' 00:00:00');
                $sum += $this->GetConsumption($history, $start, min($start + 86400, $now));
            }
            unset($sum);

            foreach ($monthlySeries as $date => &$sum) {
                $start = strtotime($date . '-01 00:00:00');
                $end = min(strtotime('+1 month', $start), $now);
                $sum += $this->GetConsumption($history, $start, $end);
            }
            unset($sum);
        }

        $sum = static function (array $rows, string $field): float {
            return array_sum(array_map(static fn($row) => (float)$row[$field], $rows));
        };

        return [
            'generatedAt' => date(DATE_ATOM, $now),
            'unit' => 'kWh',
            'totals' => [
                'today' => $sum($rows, 'today'),
                'yesterday' => $sum($rows, 'yesterday'),
                'month' => $sum($rows, 'month'),
                'previousMonth' => $sum($rows, 'previousMonth'),
                'year' => $sum($rows, 'year'),
                'previousYear' => $sum($rows, 'previousYear')
            ],
            'sources' => $rows,
            'daily' => array_map(static fn($date, $value) => ['date' => $date, 'value' => round($value, 3)], array_keys($dailySeries), array_values($dailySeries)),
            'monthly' => array_map(static fn($date, $value) => ['month' => $date, 'value' => round($value, 3)], array_keys($monthlySeries), array_values($monthlySeries))
        ];
    }

    private function CollectSource(int $variableID, ?int $timestamp = null)
    {
        if (!IPS_VariableExists($variableID)) {
            return;
        }
        $value = GetValue($variableID);
        if (!is_numeric($value)) {
            return;
        }

        $timestamp = $timestamp ?? time();
        $samples = json_decode($this->ReadAttributeString('Samples'), true) ?: [];
        $key = (string)$variableID;
        if (!isset($samples[$key])) {
            $samples[$key] = [];
        }

        $last = end($samples[$key]);
        if ($last && $timestamp <= (int)$last['t']) {
            return;
        }

        $samples[$key][] = ['t' => $timestamp, 'v' => (float)$value];
        $this->WriteAttributeString('Samples', json_encode($samples, JSON_PRESERVE_ZERO_FRACTION));
    }

    private function GetConsumption(array $history, int $start, int $end): float
    {
        if ($end <= $start || count($history) < 2) {
            return 0.0;
        }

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

        if ($before === null || $after === null) {
            return 0.0;
        }
        $delta = (float)$after['v'] - (float)$before['v'];
        return $delta >= 0 ? round($delta, 3) : 0.0;
    }

    private function GetLifetimeConsumption(array $history): float
    {
        if (count($history) < 2) {
            return 0.0;
        }
        $total = 0.0;
        for ($i = 1; $i < count($history); $i++) {
            $delta = (float)$history[$i]['v'] - (float)$history[$i - 1]['v'];
            if ($delta > 0) {
                $total += $delta;
            }
        }
        return round($total, 3);
    }

    private function PruneSamples(int $now)
    {
        $cutoff = $now - max(90, $this->ReadPropertyInteger('RetentionDays')) * 86400;
        $samples = json_decode($this->ReadAttributeString('Samples'), true) ?: [];
        foreach ($samples as &$history) {
            if (count($history) < 2) {
                continue;
            }
            $anchor = null;
            foreach ($history as $index => $sample) {
                if ((int)$sample['t'] <= $cutoff) {
                    $anchor = $index;
                } else {
                    break;
                }
            }
            if ($anchor !== null && $anchor > 0) {
                $history = array_slice($history, $anchor);
            }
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
            if ($name !== '' && $id > 0) {
                $result[] = ['Name' => $name, 'VariableID' => $id];
            }
        }
        return $result;
    }

    public function GetConfigurationForm()
    {
        return json_encode([
            'elements' => [
                ['type' => 'NumberSpinner', 'name' => 'RetentionDays', 'caption' => 'Aufbewahrungsdauer (Tage)', 'minimum' => 90, 'maximum' => 5000]
            ],
            'actions' => [
                [
                    'type' => 'List',
                    'name' => 'Sources',
                    'caption' => 'Verbrauchsquellen',
                    'rowCount' => 10,
                    'add' => true,
                    'delete' => true,
                    'columns' => [
                        ['name' => 'Name', 'caption' => 'Bezeichnung', 'width' => '200px'],
                        ['name' => 'VariableID', 'caption' => 'Zählerstandsvariable (kWh)', 'width' => '250px', 'edit' => ['type' => 'SelectVariable']]
                    ]
                ]
            ]
        ]);
    }

    public function RequestAction($Ident)
    {
        if ($Ident === 'Refresh') {
            $this->Collect();
        }
    }
}

function EDASH_Collect($InstanceID)
{
    $instance = IPS_GetInstance($InstanceID);
    if ($instance['ModuleInfo']['ModuleID'] !== 'Malle.EnergieDashboard') {
        return;
    }
    (new EnergieDashboard())->Collect();
}
