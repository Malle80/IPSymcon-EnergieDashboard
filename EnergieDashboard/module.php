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
        $this->RegisterPropertyInteger('CurrentPowerVariableID', 0);
        $this->RegisterPropertyInteger('SolarEnergyVariableID', 0);
        $this->RegisterPropertyInteger('SolarPowerVariableID', 0);
        $this->RegisterPropertyInteger('AnnualVariableCurrentID', 0);
        $this->RegisterPropertyInteger('AnnualVariablePrevious1ID', 0);
        $this->RegisterPropertyInteger('AnnualVariablePrevious2ID', 0);
        $this->RegisterPropertyInteger('AnnualVariablePrevious3ID', 0);
        $this->RegisterAttributeString('Samples', '{}');
        $this->RegisterVariableString('HTML', 'HTML Dashboard', '~HTMLBox');
        $this->RegisterTimer('Collect', self::TIMER_INTERVAL, 'EDASH_Collect($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('Collect', self::TIMER_INTERVAL);
        $this->RegisterLegacyHook();

        $totalID = $this->ReadPropertyInteger('TotalVariableID');
        if ($totalID > 0 && IPS_VariableExists($totalID)) {
            $this->RegisterMessage($totalID, VM_UPDATE);
            $this->RegisterReference($totalID);
        }
        foreach ([$this->ReadPropertyInteger('AnnualVariableCurrentID'), $this->ReadPropertyInteger('AnnualVariablePrevious1ID'), $this->ReadPropertyInteger('AnnualVariablePrevious2ID'), $this->ReadPropertyInteger('AnnualVariablePrevious3ID')] as $annualID) {
            if ($annualID > 0 && IPS_VariableExists($annualID)) {
                $this->RegisterMessage($annualID, VM_UPDATE);
                $this->RegisterReference($annualID);
            }
        }
        $currentPowerID = $this->ReadPropertyInteger('CurrentPowerVariableID');
        if ($currentPowerID > 0 && IPS_VariableExists($currentPowerID)) {
            $this->RegisterMessage($currentPowerID, VM_UPDATE);
            $this->RegisterReference($currentPowerID);
        }
        foreach ([$this->ReadPropertyInteger('SolarEnergyVariableID'), $this->ReadPropertyInteger('SolarPowerVariableID')] as $solarID) {
            if ($solarID > 0 && IPS_VariableExists($solarID)) {
                $this->RegisterMessage($solarID, VM_UPDATE);
                $this->RegisterReference($solarID);
            }
        }
        foreach ($this->GetConfiguredSources() as $source) {
            $id = $source['VariableID'];
            if (IPS_VariableExists($id)) {
                $this->RegisterMessage($id, VM_UPDATE);
                $this->RegisterReference($id);
            }
            $powerID = (int)($source['PowerVariableID'] ?? 0);
            if ($powerID > 0 && IPS_VariableExists($powerID)) {
                $this->RegisterMessage($powerID, VM_UPDATE);
                $this->RegisterReference($powerID);
            }
        }
        $this->Collect();
    }

    private function RegisterLegacyHook(): void
    {
        $webHookInstances = IPS_GetInstanceListByModuleID('{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}');
        if (count($webHookInstances) === 0) {
            $this->SendDebug('Webhook', 'WebHook Control nicht gefunden', 0);
            return;
        }
        $webHookID = $webHookInstances[0];
        $hookPath = '/hook/edash' . $this->InstanceID;
        $hooks = json_decode(IPS_GetProperty($webHookID, 'Hooks'), true);
        if (!is_array($hooks)) $hooks = [];
        $found = false;
        foreach ($hooks as &$hook) {
            if (($hook['Hook'] ?? '') === $hookPath) {
                $hook['TargetID'] = $this->InstanceID;
                $found = true;
                break;
            }
        }
        unset($hook);
        if (!$found) $hooks[] = ['Hook' => $hookPath, 'TargetID' => $this->InstanceID];
        IPS_SetProperty($webHookID, 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($webHookID);
    }

    protected function ProcessHookData($JSONString)
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        try {
            $date = isset($_GET['date']) ? (string)$_GET['date'] : date('Y-m-d');
            echo json_encode($this->GetDayChartData($date), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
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
        $year2Start = strtotime('-2 years', $year);
        $year3Start = strtotime('-3 years', $year);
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
                'currentPowerW'=>$this->GetConfiguredPowerW($source),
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
        $solarEnergyID = $this->ReadPropertyInteger('SolarEnergyVariableID');
        $dailyTotal = [];
        for ($i = 6; $i >= 0; $i--) {
            $dayStart = strtotime('-' . $i . ' days', $today);
            $dayEnd = min($dayStart + 86399, $now);
            $dailyTotal[] = [
                'date'=>date('D', $dayStart),
                'value'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $dayStart, $dayEnd) : 0.0,
                'solar'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $dayStart, $dayEnd) : 0.0
            ];
        }
        $hourlyTotal = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $hourStart = $today + ($hour * 3600);
            $hourEnd = min($hourStart + 3599, $now);
            $currentHour = $hourStart > $now || $totalID <= 0 ? 0.0 : $this->GetCounterAggregate($totalID, 0, $hourStart, $hourEnd);
            $solarIDForChart = $this->ReadPropertyInteger('SolarEnergyVariableID');
            $solarHour = $hourStart > $now || $solarIDForChart <= 0 ? 0.0 : $this->GetCounterAggregate($solarIDForChart, 0, $hourStart, $hourEnd);
            $averageHour = 0.0;
            if ($totalID > 0) {
                // Durchschnittliches Stundenprofil aus den letzten sieben vollständig abgeschlossenen Tagen.
                for ($dayOffset = 1; $dayOffset <= 7; $dayOffset++) {
                    $sampleStart = strtotime('-' . $dayOffset . ' days', $today) + ($hour * 3600);
                    $averageHour += $this->GetCounterAggregate($totalID, 0, $sampleStart, $sampleStart + 3599);
                }
                $averageHour /= 7;
            }
            $hourlyTotal[] = [
                'hour'=>sprintf('%02d', $hour),
                'value'=>$currentHour,
                'average'=>$averageHour,
                'solar'=>$solarHour
            ];
        }
        $totals = [
            'today'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $today, $now) : 0.0,
            'yesterday'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $yesterday, $today - 1) : 0.0,
            'month'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $month, $now) : 0.0,
            'previousMonth'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $prevMonth, $month - 1) : 0.0,
            'year'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $year, $now) : 0.0,
            'previousYear'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $prevYear, $year - 1) : 0.0,
            'year2'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $year2Start, $prevYear - 1) : 0.0,
            'year3'=>$totalID > 0 ? $this->GetCounterAggregate($totalID, 1, $year3Start, $year2Start - 1) : 0.0
        ];
        $annualIDs = [
            $this->ReadPropertyInteger('AnnualVariableCurrentID'),
            $this->ReadPropertyInteger('AnnualVariablePrevious1ID'),
            $this->ReadPropertyInteger('AnnualVariablePrevious2ID'),
            $this->ReadPropertyInteger('AnnualVariablePrevious3ID')
        ];
        foreach (['year','previousYear','year2','year3'] as $index=>$key) {
            $annualID = (int)$annualIDs[$index];
            if ($annualID > 0 && IPS_VariableExists($annualID)) {
                $annualValue = GetValue($annualID);
                if (is_numeric($annualValue)) $totals[$key] = (float)$annualValue;
            }
        }
        $solarEnergyID = $this->ReadPropertyInteger('SolarEnergyVariableID');
        $solarPowerID = $this->ReadPropertyInteger('SolarPowerVariableID');
        $solar = [
            'today'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $today, $now) : 0.0,
            'yesterday'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $yesterday, $today - 1) : 0.0,
            'month'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $month, $now) : 0.0,
            'previousMonth'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $prevMonth, $month - 1) : 0.0,
            'year'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $year, $now) : 0.0,
            'previousYear'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $prevYear, $year - 1) : 0.0,
            'year2'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $year2Start, $prevYear - 1) : 0.0,
            'year3'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $year3Start, $year2Start - 1) : 0.0,
            'powerW'=>$solarPowerID > 0 && IPS_VariableExists($solarPowerID) ? (float)GetValue($solarPowerID) : 0.0
        ];
        return [
            'generatedAt'=>date(DATE_ATOM, $now), 'unit'=>'kWh',
            'totals'=>[
                'today'=>$totals['today'], 'yesterday'=>$totals['yesterday'],
                'month'=>$totals['month'], 'previousMonth'=>$totals['previousMonth'],
                'year'=>$totals['year'], 'previousYear'=>$totals['previousYear'],
                'year2'=>$totals['year2'], 'year3'=>$totals['year3']
            ],
            'solar'=>$solar,
            'dailyTotal'=>$dailyTotal,
            'hourlyTotal'=>$hourlyTotal,
            'sources'=>$rows,
            'daily'=>array_map(static fn($k,$v)=>['date'=>$k,'value'=>round($v,3)],array_keys($daily),array_values($daily)),
            'monthly'=>array_map(static fn($k,$v)=>['month'=>$k,'value'=>round($v,3)],array_keys($monthly),array_values($monthly))
        ];
    }

    public function GetDayChartData(string $date): array
    {
        // Erwartet ausschließlich ISO-Datum YYYY-MM-DD aus der Tagesnavigation.
        if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            throw new InvalidArgumentException('Ungültiges Datumsformat: ' . $date);
        }
        $dayStart = mktime(0, 0, 0, (int)$parts[2], (int)$parts[3], (int)$parts[1]);
        $todayStart = mktime(0, 0, 0);
        if ($dayStart > $todayStart) {
            throw new InvalidArgumentException('Das gewählte Datum liegt in der Zukunft.');
        }

        $now = time();
        $powerID = $this->ReadPropertyInteger('CurrentPowerVariableID');
        $solarPowerID = $this->ReadPropertyInteger('SolarPowerVariableID');
        $items = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $start = $dayStart + $hour * 3600;
            $end = min($start + 3599, $now);
            $value = ($start > $now || $powerID <= 0) ? 0.0 : $this->GetPowerAverageAggregate($powerID, $start, $end);
            $solar = ($start > $now || $solarPowerID <= 0) ? 0.0 : $this->GetPowerAverageAggregate($solarPowerID, $start, $end);
            $average = 0.0;
            if ($powerID > 0) {
                for ($offset = 1; $offset <= 7; $offset++) {
                    $sampleStart = $start - $offset * 86400;
                    $average += $this->GetPowerAverageAggregate($powerID, $sampleStart, $sampleStart + 3599);
                }
                $average /= 7;
            }
            $items[] = ['hour'=>sprintf('%02d', $hour), 'value'=>$value, 'average'=>$average, 'solar'=>$solar];
        }
        return ['date'=>$date, 'unit'=>'W', 'hourlyTotal'=>$items];
    }

    private function GetPowerAverageAggregate(int $variableID, int $start, int $end): float
    {
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) || !IPS_VariableExists($variableID) || $end < $start) {
            return 0.0;
        }

        // Rohdaten eines einzelnen Stundenfensters lesen und zeitgewichtet mitteln.
        // So umgehen wir die fehleranfällige Aggregatabfrage für diese Leistungskurven.
        $records = AC_GetLoggedValues($archiveID, $variableID, $start, $end + 1, 0);
        $weightedSum = 0.0;
        $weightedSeconds = 0;
        foreach ($records as $record) {
            if (!isset($record['TimeStamp'], $record['Value']) || !is_numeric($record['Value'])) {
                continue;
            }
            $recordStart = (int)$record['TimeStamp'];
            $duration = max(1, (int)($record['Duration'] ?? 1));
            $recordEnd = $recordStart + $duration;
            $overlap = max(0, min($recordEnd, $end + 1) - max($recordStart, $start));
            if ($overlap > 0) {
                $weightedSum += (float)$record['Value'] * $overlap;
                $weightedSeconds += $overlap;
            }
        }
        return $weightedSeconds > 0 ? round($weightedSum / $weightedSeconds, 1) : 0.0;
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
        $fmt = static fn($v): string => number_format((float)$v, 2, ',', '.') . ' kWh';
        $fmtYear = static fn($v): string => number_format((float)$v, 0, ',', '.') . ' kWh';
        $yearNow = (int)date('Y');
        $html = '<meta name="viewport" content="width=device-width, initial-scale=1"><style>
        *{box-sizing:border-box}
        html,body{margin:0;padding:0;background:#07111d;color:#f4f7fb;height:auto;width:100%;overflow:auto;overscroll-behavior:auto;touch-action:auto}
        body{position:static;overflow-y:auto!important;-webkit-overflow-scrolling:touch}
        .ed{font-family:Arial,Helvetica,sans-serif;background:#07111d;color:#f4f7fb;width:100%;padding:7px;overflow:visible;touch-action:auto}
        .head{margin:0 2px 9px}.heading{font-size:21px;font-weight:750;letter-spacing:-.4px}.sub{font-size:12px;color:#a0afbf;margin-top:4px}
        .summary{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;margin-bottom:10px}
        .summary-card{border-radius:11px;padding:8px 7px;min-width:0;border:1px solid}
        .summary-card.today{background:linear-gradient(145deg,#102f4c,#10243a);border-color:#1769a8}
        .summary-card.yesterday{background:linear-gradient(145deg,#123b30,#102a25);border-color:#26734f}
        .summary-card.year{background:linear-gradient(145deg,#28264d,#1b1b38);border-color:#514b91}
        .summary-top{display:flex;align-items:center;gap:5px;margin-bottom:4px;font-size:10px;font-weight:700;white-space:nowrap}
        .summary-icon{font-size:14px;line-height:1}
        .today .summary-top{color:#8ed2ff}.yesterday .summary-top{color:#8be8a5}.year .summary-top{color:#c0b9ff}
        .summary-value{font-size:clamp(12px,3.2vw,17px);font-weight:800;color:#fff;white-space:nowrap;letter-spacing:-.4px}
        .overview-title{font-size:15px;font-weight:800;color:#dce8f3;margin:3px 2px 7px}.overview-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin-bottom:10px}.gauge{position:relative;aspect-ratio:1/1;min-width:0;display:block;background:#08131d;border-radius:50%;overflow:hidden}.gauge svg{position:absolute;inset:0;width:100%;height:100%}.gauge .gauge-ring{fill:none;stroke:#263b48;stroke-width:4}.gauge .gauge-upper{fill:none;stroke:#55c878;stroke-width:4;stroke-linecap:round}.gauge .gauge-lower{fill:none;stroke:#e6c92c;stroke-width:4;stroke-linecap:round}.gauge .gauge-divider{stroke:#425363;stroke-width:1}.gauge .gauge-content{position:absolute;inset:0;display:block;text-align:center}.gauge .gauge-top{position:absolute;top:23%;left:3%;right:3%;display:flex;flex-direction:column;align-items:center;gap:1px}.gauge .gauge-bottom{position:absolute;top:56%;left:3%;right:3%;display:flex;flex-direction:column;align-items:center;gap:1px}.gauge .v{font-size:clamp(13px,3.5vw,18px);font-weight:800;color:#fff;white-space:nowrap;letter-spacing:-.25px}.gauge .l{font-size:clamp(7px,1.8vw,9px);color:#c0ccd8;white-space:nowrap}.gauge .solar-v{font-size:clamp(12px,3.2vw,17px);font-weight:800;color:#f5dc45;white-space:nowrap;letter-spacing:-.2px}.gauge .solar-l{font-size:clamp(7px,1.7vw,8px);color:#c8b95a;white-space:nowrap}.gauge.power{border:1px solid #b18b25;background:#211e13;display:flex;align-items:center;justify-content:center;text-align:center}.gauge.power .gauge-content{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px}.chart-card{background:#17212d;border:1px solid #354555;border-radius:11px;padding:9px 8px;margin:8px 0 11px}.chart-title{font-size:16px;font-weight:800;margin:0 0 8px;color:#dce8f3}.chart{width:100%;height:auto;display:block}.chart-label{font-size:14px;fill:#c5d1dd;font-weight:600}.chart-value{font-size:18px;fill:#ffffff;font-weight:900;paint-order:stroke;stroke:#17212d;stroke-width:3px;stroke-linejoin:round}
        .section-title{display:flex;align-items:center;gap:9px;font-size:19px;font-weight:800;color:#f2f6fa;margin:0 2px 13px}
        .section-icon{font-size:20px;color:#219cf0}.section-sub{font-size:12px;font-weight:400;color:#aab8c7;margin-left:auto;white-space:nowrap}
        .device-card{background:linear-gradient(145deg,#101f2d,#0e1a27);border:1px solid #354555;border-radius:11px;padding:7px 9px;margin-bottom:5px;min-width:0}
        .device-card.top{border:2px solid #168fe0;background:linear-gradient(145deg,#10283c,#101e2b 75%)}
        .device-head{display:flex;align-items:center;gap:7px;margin-bottom:5px;min-width:0}
        .rank{width:24px;height:24px;flex:0 0 24px;border-radius:7px;background:#344657;color:#dce7f0;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800}
        .top .rank{background:#128fe3;color:#fff}
        .device-icon{font-size:19px;line-height:1;width:23px;text-align:center;flex:0 0 23px}
        .device-name{font-size:13px;font-weight:800;overflow-wrap:anywhere;flex:1}
        .device-current{display:flex;flex-direction:column;align-items:flex-end;gap:2px;white-space:nowrap}.today-value{font-size:12px;font-weight:800;color:#fff;font-variant-numeric:tabular-nums;letter-spacing:-.4px}.power-value{font-size:11px;font-weight:700;color:#7dcaff;font-variant-numeric:tabular-nums}
        .bar{height:6px;background:#405165;border-radius:8px;overflow:hidden;margin-bottom:5px}
        .bar-fill{height:100%;border-radius:12px;background:linear-gradient(90deg,#0795f3,#39b6ff)}
        .stats{display:grid;grid-template-columns:1fr 1fr;gap:5px}
        .stat{background:#1b2b3a;border-radius:8px;padding:5px 7px;min-width:0}
        .stat-head{display:flex;align-items:center;justify-content:space-between;gap:4px}
        .stat-label{font-size:10px;color:#c0ccd8}
        .stat-value{font-size:12px;font-weight:800;color:#f4f7fb;white-space:nowrap;font-variant-numeric:tabular-nums}
        .yesterday .stat-value,.year .stat-value{color:#8be99b}
        .stat-bar{height:5px;background:#405165;border-radius:8px;overflow:hidden;margin-top:4px}
        .stat-bar-fill{height:100%;border-radius:10px;background:linear-gradient(90deg,#43d65e,#7bea79)}
        .updated{font-size:9px;color:#71869a;text-align:right;padding:5px 2px 1px}
        @media(max-width:390px){.ed{padding:6px 5px}.head{margin-bottom:14px}.heading{font-size:18px}.sub{font-size:11px}.summary{gap:5px;margin-bottom:8px}.summary-card{padding:7px 5px;border-radius:10px}.summary-top{font-size:10px;gap:4px;margin-bottom:6px}.summary-icon{font-size:15px}.summary-value{font-size:clamp(12px,3.3vw,17px)}.section-title{font-size:16px;gap:6px;margin-bottom:10px}.section-sub{font-size:10px}.device-card{padding:6px 7px;border-radius:10px;margin-bottom:5px}.device-head{gap:5px;margin-bottom:4px}.rank{width:22px;height:22px;flex-basis:22px;font-size:11px}.device-icon{font-size:17px;width:20px;flex-basis:20px}.device-name{font-size:12px}.today-value{font-size:11px}.power-value{font-size:10px}.bar{height:5px;margin-bottom:4px}.stats{gap:5px}.stat{padding:5px 6px;border-radius:7px}.stat-label{font-size:9px}.stat-value{font-size:11px}.stat-bar{height:4px;margin-top:4px}}
        </style><div class="ed"><div class="overview-title">Gesamtverbrauch</div><div class="overview-grid">';
        $gaugeItems = [
            ['today','Heute',$data['totals']['today'],$data['solar']['today']],
            ['yesterday','Gestern',$data['totals']['yesterday'],$data['solar']['yesterday']],
            ['month','aktueller Monat',$data['totals']['month'],$data['solar']['month']],
            ['previousMonth','letzter Monat',$data['totals']['previousMonth'],$data['solar']['previousMonth']],
            ['year','Jahr '.$yearNow,$data['totals']['year'],$data['solar']['year']],
            ['previousYear','Jahr '.($yearNow-1),$data['totals']['previousYear'],$data['solar']['previousYear']],
            ['year2','Jahr '.($yearNow-2),$data['totals']['year2'],$data['solar']['year2']],
            ['year3','Jahr '.($yearNow-3),$data['totals']['year3'],$data['solar']['year3']]
        ];
        $gaugeColor = static function(float $value, float $max, float $greenAt): string {
            $ratio = max(0.0, min(1.0, $value / max(0.001, $greenAt)));
            // Rot bei 0, über Gelb zu Grün am Zielwert.
            if ($ratio < 0.5) {
                $t = $ratio * 2;
                $r = 235; $g = (int)round(55 + 150 * $t); $b = 45;
            } else {
                $t = ($ratio - 0.5) * 2;
                $r = (int)round(235 - 190 * $t); $g = (int)round(205 + 30 * $t); $b = (int)round(45 + 35 * $t);
            }
            return sprintf('#%02x%02x%02x', $r, $g, $b);
        };
        foreach ($gaugeItems as $item) {
            $key = $item[0];
            $isDay = in_array($key, ['today','yesterday'], true);
            $isMonth = in_array($key, ['month','previousMonth'], true);
            $consumptionMax = $isDay ? 15.0 : ($isMonth ? 500.0 : 4500.0);
            $solarMax = $isDay ? 4.0 : ($isMonth ? 80.0 : 800.0);
            $consumptionRatio = max(0.0, min(1.0, (float)$item[2] / max(0.001, $consumptionMax)));
            $solarRatio = max(0.0, min(1.0, (float)$item[3] / max(0.001, $solarMax)));
            $consumptionDash = number_format($consumptionRatio * 100.0, 2, '.', '');
            $solarDash = number_format($solarRatio * 100.0, 2, '.', '');
            $html .= '<div class="gauge"><svg viewBox="0 0 100 100" aria-hidden="true"><defs><linearGradient id="cons'.$key.'" x1="5" y1="50" x2="95" y2="50" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#35bd68"/><stop offset="38%" stop-color="#8acb45"/><stop offset="62%" stop-color="#f0d52c"/><stop offset="82%" stop-color="#f28a24"/><stop offset="100%" stop-color="#e43b32"/></linearGradient><linearGradient id="solar'.$key.'" x1="95" y1="50" x2="5" y2="50" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#35bd68"/><stop offset="38%" stop-color="#8acb45"/><stop offset="62%" stop-color="#f0d52c"/><stop offset="82%" stop-color="#f28a24"/><stop offset="100%" stop-color="#e43b32"/></linearGradient></defs><path class="gauge-ring" d="M 5 50 A 45 45 0 0 1 95 50" pathLength="100"/><path class="gauge-ring" d="M 95 50 A 45 45 0 0 1 5 50" pathLength="100"/><path d="M 5 50 A 45 45 0 0 1 95 50" pathLength="100" fill="none" stroke="url(#cons'.$key.')" stroke-width="4" stroke-linecap="round" stroke-dasharray="'.$consumptionDash.' 100"/><path d="M 95 50 A 45 45 0 0 1 5 50" pathLength="100" fill="none" stroke="url(#solar'.$key.')" stroke-width="4" stroke-linecap="round" stroke-dasharray="'.$solarDash.' 100"/><line class="gauge-divider" x1="13" y1="50" x2="87" y2="50"/></svg><div class="gauge-content"><div class="gauge-top"><div class="v">'.number_format((float)$item[2], 1, ',', '.').'</div><div class="l">'.htmlspecialchars($item[1],ENT_QUOTES,'UTF-8').'</div></div><div class="gauge-bottom"><div class="solar-v">'.number_format((float)$item[3], 1, ',', '.').'</div><div class="solar-l"></div></div></div></div>';
        }
        $html .= '</div>';
        $chartItems = $data['dailyTotal'];
        $maxChart = 1.0;
        foreach ($chartItems as $point) $maxChart = max($maxChart, (float)$point['value'] + (float)$point['solar']);
        $chart = '<svg class="chart" viewBox="0 0 560 205" role="img" aria-label="Gesamtverbrauch und Solarertrag der letzten sieben Tage">';
        $chart .= '<line x1="38" y1="165" x2="548" y2="165" stroke="#9aa8b6" stroke-width="1"/><line x1="38" y1="95" x2="548" y2="95" stroke="#596879" stroke-dasharray="5 6"/><line x1="38" y1="25" x2="548" y2="25" stroke="#596879" stroke-dasharray="5 6"/>';
        foreach ($chartItems as $i=>$point) {
            $x = 48 + $i * 72;
            $consumptionH = 125 * ((float)$point['value'] / $maxChart);
            $solarH = 125 * ((float)$point['solar'] / $maxChart);
            $consumptionY = 165 - $consumptionH;
            $solarY = $consumptionY - $solarH;
            $chart .= '<rect x="'.$x.'" y="'.round($consumptionY,1).'" width="43" height="'.max(0.5,round($consumptionH,1)).'" rx="2" fill="#1764b2" stroke="#39a9ff" stroke-width="1.5"/>';
            if ($solarH > 0) $chart .= '<rect x="'.$x.'" y="'.round($solarY,1).'" width="43" height="'.max(1,round($solarH,1)).'" rx="2" fill="#d9ca22" stroke="#fff06a" stroke-width="1"/>';
            $labelY = max(20, $solarY - 8);
            $chart .= '<text x="'.($x+21).'" y="'.round($labelY,1).'" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="25" font-weight="900" fill="#ffffff" stroke="#17212d" stroke-width="4" paint-order="stroke" stroke-linejoin="round">'.number_format((float)$point['value'],1,',','.').'</text><text class="chart-label" x="'.($x+21).'" y="187" text-anchor="middle">'.htmlspecialchars($point['date'],ENT_QUOTES,'UTF-8').'</text>';
        }
        $chart .= '</svg>';
        $html .= '<div class="chart-card">'.$chart.'</div>';
        $dayChart = '<div class="day-nav"><button type="button" class="day-arrow" id="dayPrev">‹ Vortag</button><strong id="dayDate">'.date('d.m.Y').'</strong><button type="button" class="day-arrow" id="dayNext" disabled>Nächster Tag ›</button></div><div id="dayChartSvg"></div><div class="chart-label"><span style="color:#168de0">━</span> Verbrauch &nbsp; <span style="color:#f0c84b">┄</span> Durchschnitt (7 Tage) &nbsp; <span style="color:#55c878">━</span> Solarertrag</div>';
        $dayChart .= '<style>.day-nav{display:grid;grid-template-columns:1fr auto 1fr;align-items:center;gap:8px;margin:2px 0 10px;color:#e8f0f7;font-size:13px}.day-nav strong{font-size:13px;white-space:nowrap}.day-arrow{border:1px solid #45627b;background:linear-gradient(180deg,#29445c,#1b3043);color:#fff;border-radius:8px;min-width:0;width:100%;height:34px;padding:0 8px;font-size:12px;font-weight:700;line-height:20px;cursor:pointer}.day-arrow:last-child{text-align:center}.day-arrow:disabled{opacity:.3}.day-chart-svg{touch-action:pan-y;user-select:none}</style>';
        $dayChart .= '<script>(function(){const root=document.currentScript.parentElement,dateEl=root.querySelector("#dayDate"),svgEl=root.querySelector("#dayChartSvg"),prev=root.querySelector("#dayPrev"),next=root.querySelector("#dayNext");let selected=new Date();selected.setHours(0,0,0,0);const pad=n=>String(n).padStart(2,"0"),iso=d=>d.getFullYear()+"-"+pad(d.getMonth()+1)+"-"+pad(d.getDate());function draw(items){let max=.001;items.forEach(p=>max=Math.max(max,+p.value,+p.average,+p.solar));const L=22,R=548,T=18,B=148;function points(key){return items.map((p,i)=>{const x=L+i/23*(R-L),y=B-(+p[key]/max)*(B-T);return x.toFixed(1)+","+y.toFixed(1)}).join(" ")}const line=points("value"),avg=points("average"),solar=points("solar"),area=L+","+B+" "+line+" "+R+","+B;let s="<svg class=\"chart day-chart-svg\" viewBox=\"0 0 560 185\" role=\"img\" aria-label=\"Tagesverlauf\">";for(let h=0;h<=24;h+=2){const x=L+h/24*(R-L);s+="<line x1=\""+x+"\" y1=\""+T+"\" x2=\""+x+"\" y2=\""+B+"\" stroke=\"#718096\" stroke-dasharray=\"3 7\" opacity=\".55\"/>"}s+="<line x1=\""+L+"\" y1=\""+B+"\" x2=\""+R+"\" y2=\""+B+"\" stroke=\"#d4dbe3\" stroke-width=\"2\"/><polygon points=\""+area+"\" fill=\"#7436a8\" opacity=\".48\"/><polyline points=\""+line+"\" fill=\"none\" stroke=\"#168de0\" stroke-width=\"3\" stroke-linecap=\"round\"/><polyline points=\""+avg+"\" fill=\"none\" stroke=\"#f0c84b\" stroke-width=\"2.5\" stroke-dasharray=\"6 4\"/><polyline points=\""+solar+"\" fill=\"none\" stroke=\"#55c878\" stroke-width=\"2.5\"/>";[0,6,12,18,23].forEach(h=>{const x=L+h/23*(R-L);s+="<text x=\""+x+"\" y=\"174\" text-anchor=\""+(h===0?"start":h===23?"end":"middle")+"\" font-size=\"12\" fill=\"#aebdca\">"+(h===23?"24":pad(h))+"</text>"});svgEl.innerHTML=s+"</svg>"}async function load(){const d=iso(selected);dateEl.textContent=selected.toLocaleDateString("de-DE");next.disabled=d===iso(new Date());try{const url="/hook/edash'.(int)$this->InstanceID.'?date="+d;const r=await fetch(url,{cache:"no-store"});if(!r.ok){const detail=await r.text();throw Error("HTTP "+r.status+(detail?" – "+detail.substring(0,180):""))}const data=await r.json();if(data.error)throw Error(data.error);if(!Array.isArray(data.hourlyTotal)||data.hourlyTotal.length!==24)throw Error("Ungültige Tagesdaten vom Gesamtverbrauch");draw(data.hourlyTotal)}catch(e){const err=document.createElement("div");err.style.cssText="color:#e8a0a0;padding:12px";err.textContent="Tagesdaten konnten nicht geladen werden: "+String(e.message||e);svgEl.replaceChildren(err)}}function move(n){selected.setDate(selected.getDate()+n);if(selected>new Date(new Date().setHours(0,0,0,0)))selected=new Date();load()}prev.addEventListener("click",()=>move(-1));next.addEventListener("click",()=>move(1));setInterval(load,60000);let x0=0;root.addEventListener("touchstart",e=>{x0=e.changedTouches[0].screenX},{passive:true});root.addEventListener("touchend",e=>{const dx=e.changedTouches[0].screenX-x0;if(Math.abs(dx)>45)move(dx<0?-1:1)},{passive:true});load()})();</script>';
        $html .= '<div class="chart-card"><div class="chart-title">Tagesverlauf</div>'.$dayChart.'</div>';
        foreach ($sources as $index=>$source) {
            $todayWidth = min(100, ((float)$source['today'] / $maxToday) * 100);
            $yesterdayWidth = min(100, ((float)$source['yesterday'] / $maxYesterday) * 100);
            $name = mb_strtolower($source['name']);
            $deviceIcon = '⚡';
            if (strpos($name, 'tv') !== false || strpos($name, 'fernseher') !== false) $deviceIcon = '▣';
            elseif (strpos($name, 'spül') !== false || strpos($name, 'geschirr') !== false) $deviceIcon = '▤';
            elseif (strpos($name, 'wasch') !== false) $deviceIcon = '▥';
            elseif (strpos($name, 'trock') !== false) $deviceIcon = '◫';
            elseif (strpos($name, 'auto') !== false) $deviceIcon = '▰';
            elseif (strpos($name, 'druck') !== false) $deviceIcon = '▧';
            $html .= '<section class="device-card' . ($index === 0 && (float)$source['today'] > 0 ? ' top' : '') . '"><div class="device-head"><div class="rank">' . ($index + 1) . '</div><span class="device-icon">' . $deviceIcon . '</span><div class="device-name">' . htmlspecialchars($source['name'], ENT_QUOTES, 'UTF-8') . '</div><div class="device-current"><span class="today-value">' . $fmt($source['today']) . '</span><span class="power-value">' . number_format((float)$source['currentPowerW'], 0, ',', '.') . ' W</span></div></div>';
            $html .= '<div class="bar"><div class="bar-fill" style="width:' . number_format($todayWidth, 2, '.', '') . '%"></div></div>';
            $html .= '<div class="stats"><div class="stat yesterday"><div class="stat-head"><span class="stat-label">Gestern</span><span class="stat-value">' . $fmt($source['yesterday']) . '</span></div><div class="stat-bar"><div class="stat-bar-fill" style="width:' . number_format($yesterdayWidth, 2, '.', '') . '%"></div></div></div><div class="stat year"><div class="stat-head"><span class="stat-label">Jahr</span><span class="stat-value">' . $fmtYear($source['year']) . '</span></div></div></div></section>';
        }
        $html .= '<div class="updated">Aktualisiert: ' . date('d.m.Y H:i:s') . '</div></div>';
        SetValue($this->GetIDForIdent('HTML'), $html);
    }

    private function GetConfiguredPowerW(array $source): float
    {
        $powerID = (int)($source['PowerVariableID'] ?? 0);
        if ($powerID <= 0 || !IPS_VariableExists($powerID)) return 0.0;
        $value = GetValue($powerID);
        return is_numeric($value) ? (float)$value : 0.0;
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
            $powerID = (int)($source['PowerVariableID'] ?? 0);
            if ($name !== '' && $id > 0) $result[] = ['Name'=>$name, 'VariableID'=>$id, 'PowerVariableID'=>$powerID];
        }
        return $result;
    }
}
