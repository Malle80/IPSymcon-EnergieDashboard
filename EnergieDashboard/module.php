<?php

declare(strict_types=1);

require_once __DIR__ . '/libs/WebHookModule.php';

class EnergieDashboard extends WebHookModule
{
    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Sources', '[]');
        $this->RegisterPropertyString('SortBy', 'today');
        $this->RegisterPropertyInteger('RefreshSeconds', 60);
        $this->RegisterPropertyFloat('GaugeDailyConsumptionMax', 15.0);
        $this->RegisterPropertyFloat('GaugeDailySolarMax', 4.0);
        $this->RegisterPropertyFloat('GaugeDailyConsumptionRed', 12.0);
        $this->RegisterPropertyFloat('GaugeDailySolarRed', 3.2);
        $this->RegisterPropertyFloat('GaugeMonthlyConsumptionMax', 500.0);
        $this->RegisterPropertyFloat('GaugeMonthlySolarMax', 80.0);
        $this->RegisterPropertyFloat('GaugeMonthlyConsumptionRed', 400.0);
        $this->RegisterPropertyFloat('GaugeMonthlySolarRed', 64.0);
        $this->RegisterPropertyFloat('AnnualComparisonMax', 6000.0);
        $this->RegisterPropertyFloat('AnnualConsumptionRed', 4500.0);
        $this->RegisterPropertyFloat('AnnualSolarGreen', 1000.0);
        $this->RegisterPropertyFloat('SourceDailyMax', 2.0);
        $this->RegisterPropertyFloat('SourceDailyRed', 1.5);
        $this->RegisterPropertyFloat('SourceYearMax', 400.0);
        $this->RegisterPropertyFloat('SourceYearRed', 300.0);
        $this->RegisterPropertyFloat('WaterYearMax', 500.0);
        $this->RegisterPropertyFloat('WaterYearRed', 400.0);
        $this->RegisterPropertyFloat('PowerConsumptionMax', 2000.0);
        $this->RegisterPropertyFloat('PowerConsumptionRed', 1500.0);
        $this->RegisterPropertyFloat('PowerSolarMax', 600.0);
        $this->RegisterPropertyFloat('PowerSolarRed', 100.0);
        $this->RegisterPropertyInteger('ArchiveID', 0);
        $this->RegisterPropertyInteger('TotalVariableID', 0);
        $this->RegisterPropertyInteger('SevenDayConsumptionVariableID', 0);
        $this->RegisterPropertyInteger('CurrentPowerVariableID', 0);
        $this->RegisterPropertyInteger('HouseSolarPowerVariableID', 0);
        $this->RegisterPropertyInteger('SolarEnergyVariableID', 0);
        $this->RegisterPropertyInteger('SolarPowerVariableID', 0);
        $this->RegisterPropertyInteger('WaterVariableID', 0);
        $this->RegisterPropertyInteger('AnnualVariableCurrentID', 0);
        $this->RegisterPropertyInteger('AnnualVariablePrevious1ID', 0);
        $this->RegisterPropertyInteger('AnnualVariablePrevious2ID', 0);
        $this->RegisterPropertyInteger('AnnualVariablePrevious3ID', 0);
        $this->RegisterAttributeString('Samples', '{}');
        $this->RegisterAttributeString('LiveToken', '');
        $this->RegisterVariableString('HTML', 'HTML Dashboard', '~HTMLBox');
        $this->RegisterVariableString('PowerHTML', 'Energieanzeige', '~HTMLBox');
        $this->RegisterTimer('Collect', 60000, 'EDASH_Collect($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        if ($this->ReadAttributeString('LiveToken') === '') {
            $this->WriteAttributeString('LiveToken', bin2hex(random_bytes(24)));
        }
        $refreshSeconds = max(5, min(3600, $this->ReadPropertyInteger('RefreshSeconds')));
        $this->SetTimerInterval('Collect', $refreshSeconds * 1000);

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
        $waterID = $this->ReadPropertyInteger('WaterVariableID');
        if ($waterID > 0 && IPS_VariableExists($waterID)) {
            $this->RegisterMessage($waterID, VM_UPDATE);
            $this->RegisterReference($waterID);
        }
        foreach ([$this->ReadPropertyInteger('SolarEnergyVariableID'), $this->ReadPropertyInteger('SolarPowerVariableID'), $this->ReadPropertyInteger('HouseSolarPowerVariableID')] as $solarID) {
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

    public function GetConfigurationForm()
    {
        $form = file_get_contents(__DIR__ . '/form.json');
        return $form === false ? '{"elements":[],"actions":[]}' : $form;
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);
        if ($Message === IPS_KERNELMESSAGE && isset($Data[0]) && $Data[0] === KR_READY) return;
        if ($Message === VM_UPDATE) $this->CollectSource((int)$SenderID);
    }


    protected function ProcessHookData()
    {
        // IPSView renders HTMLBox content from a data: origin (origin "null").
        // JSONP via a script element avoids fetch/XHR CORS restrictions.
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        $token = (string)($_GET['token'] ?? '');
        $expectedToken = $this->ReadAttributeString('LiveToken');
        if ($expectedToken === '' || !hash_equals($expectedToken, $token)) {
            http_response_code(403);
            echo '/* forbidden */';
            return;
        }
        $power = [];
        foreach ($this->GetConfiguredSources() as $source) {
            $powerID = (int)($source['PowerVariableID'] ?? 0);
            if ($powerID > 0 && IPS_VariableExists($powerID)) {
                $value = GetValue($powerID);
                $power[(string)$powerID] = is_numeric($value) ? (float)$value : 0.0;
            }
        }
        $housePowerID = $this->ReadPropertyInteger('HouseSolarPowerVariableID');
        $solarPowerID = $this->ReadPropertyInteger('SolarPowerVariableID');
        $housePower = $housePowerID > 0 && IPS_VariableExists($housePowerID) ? (float)GetValue($housePowerID) : 0.0;
        $solarPower = $solarPowerID > 0 && IPS_VariableExists($solarPowerID) ? (float)GetValue($solarPowerID) : 0.0;
        $payload = json_encode(['updatedAt'=>time(), 'power'=>$power, 'housePower'=>$housePower, 'solarPower'=>$solarPower], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo 'if(typeof window.EDASH_liveUpdate === \'function\')window.EDASH_liveUpdate(' . $payload . ');if(typeof window.EDASH_energyUpdate === \'function\')window.EDASH_energyUpdate(' . $payload . ');';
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
        $this->UpdatePowerHTMLVariable();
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
                'powerVariableID'=>(int)($source['PowerVariableID'] ?? 0),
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
        $waterID = $this->ReadPropertyInteger('WaterVariableID');
        $waterYears = [];
        if ($waterID > 0 && IPS_VariableExists($waterID)) {
            for ($offset = 0; $offset < 5; $offset++) {
                $start = strtotime('-' . $offset . ' years', $year);
                $end = $offset === 0 ? $now : strtotime('-' . ($offset - 1) . ' years', $year) - 1;
                $waterYears[] = ['year'=>(int)date('Y', $start), 'value'=>$this->GetCounterAggregate($waterID, 1, $start, $end)];
            }
        }
        $totalID = $this->ReadPropertyInteger('TotalVariableID');
        $sevenDayConsumptionID = $this->ReadPropertyInteger('SevenDayConsumptionVariableID');
        $solarEnergyID = $this->ReadPropertyInteger('SolarEnergyVariableID');
        $dailyTotal = [];
        for ($i = 6; $i >= 0; $i--) {
            $dayStart = strtotime('-' . $i . ' days', $today);
            $dayEnd = min($dayStart + 86399, $now);
            $dailyTotal[] = [
                'date'=>['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'][(int)date('N', $dayStart) - 1],
                'value'=>$sevenDayConsumptionID > 0 ? $this->GetCounterAggregate($sevenDayConsumptionID, 1, $dayStart, $dayEnd) : 0.0,
                'solar'=>$solarEnergyID > 0 ? $this->GetCounterAggregate($solarEnergyID, 1, $dayStart, $dayEnd) : 0.0
            ];
        }
        // 365-Tage-Tagesprofil aus der stündlichen Archivaggregation berechnen.
        // Wichtig: AC_GetLoggedValues liefert maximal 10.000 Rohdatensätze. Bei häufig
        // aktualisierten Zählern wären das nur wenige Stunden. Die Stundenaggregation
        // liefert für 365 Tage ca. 8.760 Datensätze und ist für diesen Zweck geeignet.
        // Bei Aggregationstyp Zähler enthält Avg die Summe der positiven Deltas je Stunde.
        $hourlyAverages = array_fill(0, 24, ['sum'=>0.0, 'count'=>0]);
        if ($totalID > 0) {
            $archiveID = $this->ReadPropertyInteger('ArchiveID');
            $historyStart = strtotime('-365 days', $today);
            if ($archiveID > 0 && IPS_InstanceExists($archiveID)
                && AC_GetAggregationType($archiveID, $totalID) === 1) {
                $hourlyEntries = AC_GetAggregatedValues($archiveID, $totalID, 0, $historyStart, $today - 1, 0);
                foreach ($hourlyEntries as $entry) {
                    if (!isset($entry['TimeStamp'], $entry['Avg']) || !is_numeric($entry['Avg'])) continue;
                    $hourOfDay = (int)date('G', (int)$entry['TimeStamp']);
                    $hourlyAverages[$hourOfDay]['sum'] += max(0.0, (float)$entry['Avg']);
                    $hourlyAverages[$hourOfDay]['count']++;
                }
            }
        }
        $hourlyTotal = [];
        $forecast = [];
        $currentHourIndex = (int)date('G', $now);
        $currentMinute = (int)date('i', $now);
        $currentSecond = (int)date('s', $now);
        $currentDayPosition = ($currentHourIndex + ($currentMinute * 60 + $currentSecond) / 3600) / 24;
        $solarIDForChart = $this->ReadPropertyInteger('SolarEnergyVariableID');
        for ($hour = 0; $hour <= $currentHourIndex; $hour++) {
            $hourStart = $today + ($hour * 3600);
            $hourEnd = min($hourStart + 3599, $now);
            $currentHour = $totalID <= 0 ? 0.0 : $this->GetCounterAggregate($totalID, 0, $hourStart, $hourEnd);
            $solarHour = $solarIDForChart <= 0 ? 0.0 : $this->GetCounterAggregate($solarIDForChart, 0, $hourStart, $hourEnd);
            $averageHour = $hourlyAverages[$hour]['count'] > 0
                ? $hourlyAverages[$hour]['sum'] / $hourlyAverages[$hour]['count']
                : 0.0;
            $hourlyTotal[] = [
                'hour'=>sprintf('%02d', $hour),
                'position'=>$hour / 24,
                'value'=>$currentHour,
                'average'=>$averageHour,
                'solar'=>$solarHour
            ];
        }
        // Separate Prognosereihe: die historischen Stundenmittelwerte ab jetzt
        // bis Mitternacht. Sie wird unabhängig von den Ist-Daten gerendert.
        for ($hour = $currentHourIndex; $hour <= 24; $hour++) {
            $profileHour = min(23, $hour);
            $forecastValue = $hourlyAverages[$profileHour]['count'] > 0
                ? $hourlyAverages[$profileHour]['sum'] / $hourlyAverages[$profileHour]['count']
                : 0.0;
            $forecast[] = [
                'position'=>$hour === $currentHourIndex ? $currentDayPosition : $hour / 24,
                'average'=>$forecastValue
            ];
        }
        // Letzten Punkt bis zur aktuellen Uhrzeit verlängern und dort die momentane Leistung zeigen.
        // Die Leistung in W wird durch 1000 geteilt, damit sie zur kWh-pro-Stunde-Skala passt.
        $currentPowerID = $this->ReadPropertyInteger('CurrentPowerVariableID');
        $currentPowerW = ($currentPowerID > 0 && IPS_VariableExists($currentPowerID))
            ? (float)GetValue($currentPowerID)
            : ($totalID > 0 ? $this->GetCurrentPowerW($totalID) : 0.0);
        $solarPowerID = $this->ReadPropertyInteger('SolarPowerVariableID');
        $currentSolarPowerW = ($solarPowerID > 0 && IPS_VariableExists($solarPowerID))
            ? (float)GetValue($solarPowerID)
            : ($solarIDForChart > 0 ? $this->GetCurrentPowerW($solarIDForChart) : 0.0);
        $currentAverage = $hourlyAverages[$currentHourIndex]['count'] > 0
            ? $hourlyAverages[$currentHourIndex]['sum'] / $hourlyAverages[$currentHourIndex]['count']
            : 0.0;
        $hourlyTotal[] = [
            'hour'=>date('H:i', $now),
            'position'=>$currentDayPosition,
            'value'=>max(0.0, $currentPowerW / 1000.0),
            'average'=>$currentAverage,
            'solar'=>max(0.0, $currentSolarPowerW / 1000.0)
        ];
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
            'waterYears'=>$waterYears,
            'dailyTotal'=>$dailyTotal,
            'hourlyTotal'=>$hourlyTotal,
            'forecast'=>$forecast,
            'sources'=>$rows,
            'daily'=>array_map(static fn($k,$v)=>['date'=>$k,'value'=>round($v,3)],array_keys($daily),array_values($daily)),
            'monthly'=>array_map(static fn($k,$v)=>['month'=>$k,'value'=>round($v,3)],array_keys($monthly),array_values($monthly))
        ];
    }

    private function GetPowerAverageAggregate(int $variableID, int $start, int $end): float
    {
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) || !IPS_VariableExists($variableID) || $end < $start) {
            return 0.0;
        }

        // Leistungsvariablen in Watt sind normale numerische Messwerte,
        // keine Zähler. Deshalb ausschließlich den Stundenmittelwert (Avg)
        // aus der stündlichen Aggregation verwenden.
        $entries = AC_GetAggregatedValues($archiveID, $variableID, 0, $start, $end + 1, 0);
        $sum = 0.0;
        $count = 0;
        foreach ($entries as $entry) {
            if (isset($entry['Avg']) && is_numeric($entry['Avg'])) {
                $sum += (float)$entry['Avg'];
                $count++;
            }
        }
        return $count > 0 ? round($sum / $count, 1) : 0.0;
    }

    private function GetCounterAggregate(int $variableID, int $level, int $start, int $end): float
    {
        $archiveID = $this->ReadPropertyInteger('ArchiveID');
        if ($archiveID <= 0 || !IPS_InstanceExists($archiveID) || !IPS_VariableExists($variableID) || $end < $start) return 0.0;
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
        $sortBy = $this->ReadPropertyString('SortBy');
        if (!in_array($sortBy, ['today', 'yesterday', 'year'], true)) $sortBy = 'today';
        usort($sources, static function ($a, $b) use ($sortBy): int {
            if ($sortBy !== 'year') {
                $order = round((float)$b[$sortBy], 2) <=> round((float)$a[$sortBy], 2);
                if ($order !== 0) return $order;
            }
            return (float)$b['year'] <=> (float)$a['year'];
        });
        $maxToday = max(0.001, ...array_column($sources, 'today'));
        $maxYesterday = max(0.001, ...array_column($sources, 'yesterday'));
        $fmt = static fn($v): string => number_format((float)$v, 2, ',', '.') . ' kWh';
        $fmtYear = static fn($v): string => number_format((float)$v, 0, ',', '.') . ' kWh';
        $yearNow = (int)date('Y');
        $html = '<meta name="viewport" content="width=device-width, initial-scale=1"><style>
        *{box-sizing:border-box}
        html,body{margin:0;padding:0;background:#07111d;color:#f4f7fb;min-height:100%;width:100%;height:100%;overflow:auto;overscroll-behavior:contain;touch-action:pan-y pan-x;pointer-events:auto}
        body{position:static;inset:auto;overflow:auto;-webkit-overflow-scrolling:touch;}
        .ed{font-family:Arial,Helvetica,sans-serif;background:#07111d;color:#f4f7fb;width:100%;min-height:100%;height:auto;padding:7px;overflow:visible;touch-action:pan-y pan-x;pointer-events:auto}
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
        .year .stat-bar{height:5px;background:#405165;border-radius:8px;overflow:hidden;margin-top:4px}
        .year .stat-bar-fill{height:100%;border-radius:10px}
        .updated{font-size:9px;color:#71869a;text-align:right;padding:5px 2px 1px}
        @media(max-width:390px){.ed{padding:6px 5px}.head{margin-bottom:14px}.heading{font-size:18px}.sub{font-size:11px}.summary{gap:5px;margin-bottom:8px}.summary-card{padding:7px 5px;border-radius:10px}.summary-top{font-size:10px;gap:4px;margin-bottom:6px}.summary-icon{font-size:15px}.summary-value{font-size:clamp(12px,3.3vw,17px)}.section-title{font-size:16px;gap:6px;margin-bottom:10px}.section-sub{font-size:10px}.device-card{padding:6px 7px;border-radius:10px;margin-bottom:5px}.device-head{gap:5px;margin-bottom:4px}.rank{width:22px;height:22px;flex-basis:22px;font-size:11px}.device-icon{font-size:17px;width:20px;flex-basis:20px}.device-name{font-size:12px}.today-value{font-size:11px}.power-value{font-size:10px}.bar{height:5px;margin-bottom:4px}.stats{gap:5px}.stat{padding:5px 6px;border-radius:7px}.stat-label{font-size:9px}.stat-value{font-size:11px}.stat-bar{height:4px;margin-top:4px}}
        </style><div class="ed"><div class="overview-grid">';
        $gaugeItems = [
            ['today','Heute',$data['totals']['today'],$data['solar']['today']],
            ['yesterday','Gestern',$data['totals']['yesterday'],$data['solar']['yesterday']],
            ['month','aktueller Monat',$data['totals']['month'],$data['solar']['month']],
            ['previousMonth','letzter Monat',$data['totals']['previousMonth'],$data['solar']['previousMonth']],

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
            $consumptionMax = $isDay ? $this->ReadPropertyFloat('GaugeDailyConsumptionMax') : $this->ReadPropertyFloat('GaugeMonthlyConsumptionMax');
            $solarMax = $isDay ? $this->ReadPropertyFloat('GaugeDailySolarMax') : $this->ReadPropertyFloat('GaugeMonthlySolarMax');
            $consumptionRed = $isDay ? $this->ReadPropertyFloat('GaugeDailyConsumptionRed') : $this->ReadPropertyFloat('GaugeMonthlyConsumptionRed');
            $solarRed = $isDay ? $this->ReadPropertyFloat('GaugeDailySolarRed') : $this->ReadPropertyFloat('GaugeMonthlySolarRed');
            $consumptionRedStop = number_format(max(0.0, min(100.0, $consumptionRed / max(0.001, $consumptionMax) * 100.0)), 1, '.', '');
            $solarRedStop = number_format(max(0.0, min(100.0, $solarRed / max(0.001, $solarMax) * 100.0)), 1, '.', '');
            $consumptionYellowStop = number_format((float)$consumptionRedStop * 0.55, 1, '.', '');
            $consumptionOrangeStop = number_format((float)$consumptionRedStop * 0.80, 1, '.', '');
            $solarYellowStop = number_format((float)$solarRedStop * 0.55, 1, '.', '');
            $solarOrangeStop = number_format((float)$solarRedStop * 0.80, 1, '.', '');
            $consumptionRatio = max(0.0, min(1.0, (float)$item[2] / max(0.001, $consumptionMax)));
            $solarRatio = max(0.0, min(1.0, (float)$item[3] / max(0.001, $solarMax)));
            $consumptionDash = number_format($consumptionRatio * 100.0, 2, '.', '');
            $solarDash = number_format($solarRatio * 100.0, 2, '.', '');
            $html .= '<div class="gauge"><svg viewBox="0 0 100 100" aria-hidden="true"><defs><linearGradient id="cons'.$key.'" x1="5" y1="50" x2="95" y2="50" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#35bd68"/><stop offset="'.$consumptionYellowStop.'%" stop-color="#f0d52c"/><stop offset="'.$consumptionOrangeStop.'%" stop-color="#f28a24"/><stop offset="'.$consumptionRedStop.'%" stop-color="#e43b32"/><stop offset="100%" stop-color="#e43b32"/></linearGradient><linearGradient id="solar'.$key.'" x1="95" y1="50" x2="5" y2="50" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#e43b32"/><stop offset="'.$solarRedStop.'%" stop-color="#e43b32"/><stop offset="'.$solarOrangeStop.'%" stop-color="#f28a24"/><stop offset="'.$solarYellowStop.'%" stop-color="#f0d52c"/><stop offset="100%" stop-color="#35bd68"/></linearGradient></defs><path class="gauge-ring" d="M 5 50 A 45 45 0 0 1 95 50" pathLength="100"/><path class="gauge-ring" d="M 95 50 A 45 45 0 0 1 5 50" pathLength="100"/><path d="M 5 50 A 45 45 0 0 1 95 50" pathLength="100" fill="none" stroke="url(#cons'.$key.')" stroke-width="4" stroke-linecap="round" stroke-dasharray="'.$consumptionDash.' 100"/><path d="M 95 50 A 45 45 0 0 1 5 50" pathLength="100" fill="none" stroke="url(#solar'.$key.')" stroke-width="4" stroke-linecap="round" stroke-dasharray="'.$solarDash.' 100"/><line class="gauge-divider" x1="13" y1="50" x2="87" y2="50"/></svg><div class="gauge-content"><div class="gauge-top"><div class="v">'.number_format((float)$item[2], 1, ',', '.').'</div><div class="l">'.htmlspecialchars($item[1],ENT_QUOTES,'UTF-8').'</div></div><div class="gauge-bottom"><div class="solar-v">'.number_format((float)$item[3], 1, ',', '.').'</div><div class="solar-l"></div></div></div></div>';
        }
        $html .= '</div>';
        // Jahresvergleich: horizontale Balken, neuestes Jahr oben.
        $annualItems = [
            ['year'=>$yearNow,'consumption'=>(float)$data['totals']['year'],'solar'=>(float)$data['solar']['year']],
            ['year'=>$yearNow-1,'consumption'=>(float)$data['totals']['previousYear'],'solar'=>(float)$data['solar']['previousYear']],
            ['year'=>$yearNow-2,'consumption'=>(float)$data['totals']['year2'],'solar'=>(float)$data['solar']['year2']],
            ['year'=>$yearNow-3,'consumption'=>(float)$data['totals']['year3'],'solar'=>(float)$data['solar']['year3']]
        ];
        $annualMax = max(0.001, $this->ReadPropertyFloat('AnnualComparisonMax'));
        $annualConsumptionRed = max(0.001, $this->ReadPropertyFloat('AnnualConsumptionRed'));
        $annualRedStop = number_format(max(0.0, min(100.0, $annualConsumptionRed / $annualMax * 100.0)), 1, '.', '');
        $annualYellowStop = number_format((float)$annualRedStop * 0.55, 1, '.', '');
        $annualOrangeStop = number_format((float)$annualRedStop * 0.80, 1, '.', '');
        $annualSolarGreen = max(0.001, $this->ReadPropertyFloat('AnnualSolarGreen'));
        $annualSolarGreenStop = number_format(max(0.0, min(100.0, $annualSolarGreen / $annualMax * 100.0)), 1, '.', '');
        $annualSolarYellowStop = number_format((float)$annualSolarGreenStop * 0.70, 1, '.', '');
        $annualSolarOrangeStop = number_format((float)$annualSolarGreenStop * 0.35, 1, '.', '');
        $annualChart = '<svg class="chart" viewBox="0 0 700 320" role="img" aria-label="Jahresvergleich der letzten vier Jahre, neuestes Jahr oben"><defs><linearGradient id="annualConsumptionGradient" x1="92" y1="0" x2="457" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#35bd68"/><stop offset="'.$annualYellowStop.'%" stop-color="#f0d52c"/><stop offset="'.$annualOrangeStop.'%" stop-color="#f28a24"/><stop offset="'.$annualRedStop.'%" stop-color="#e43b32"/><stop offset="100%" stop-color="#e43b32"/></linearGradient><linearGradient id="annualSolarGradient" x1="92" y1="0" x2="457" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#e43b32"/><stop offset="'.$annualSolarOrangeStop.'%" stop-color="#f28a24"/><stop offset="'.$annualSolarYellowStop.'%" stop-color="#f0d52c"/><stop offset="'.$annualSolarGreenStop.'%" stop-color="#35bd68"/><stop offset="100%" stop-color="#35bd68"/></linearGradient></defs>';
        foreach ($annualItems as $i=>$annual) {
            $y = 36 + ($i * 70);
            $consW = 365 * min(1.0, max(0.0, $annual['consumption'] / $annualMax));
            $solarW = 365 * min(1.0, max(0.0, $annual['solar'] / $annualMax));
            $annualChart .= '<text x="8" y="'.($y+8).'" font-size="25" font-weight="700" fill="#e5edf5">'.$annual['year'].'</text>';
            $annualChart .= '<rect x="92" y="'.($y-19).'" width="365" height="19" rx="7" fill="#26394a"/>';
            $annualChart .= '<rect x="92" y="'.($y-19).'" width="'.max(1,round($consW,1)).'" height="19" rx="7" fill="url(#annualConsumptionGradient)"/>';
            $annualChart .= '<text x="475" y="'.($y-2).'" text-anchor="start" font-size="29" font-weight="700" fill="#ffffff">'.number_format($annual['consumption'],0,',','.').' kWh</text>';
            $annualChart .= '<rect x="92" y="'.($y+8).'" width="365" height="15" rx="6" fill="#26394a"/>';
            $annualChart .= '<rect x="92" y="'.($y+8).'" width="'.max(1,round($solarW,1)).'" height="15" rx="6" fill="url(#annualSolarGradient)"/>';
            $annualChart .= '<text x="475" y="'.($y+24).'" text-anchor="start" font-size="25" font-weight="700" fill="#8be8b7">'.number_format($annual['solar'],0,',','.').' kWh</text>';
        }
        $annualChart .= '</svg>';
        $html .= '<div class="chart-title">Jahresvergleich</div>';
        $html .= '<div class="chart-card">'.$annualChart.'<div style="display:flex;flex-wrap:wrap;gap:14px;font-size:12px;font-weight:700;color:#e5edf5;padding:4px 2px 1px"><span><span style="color:#2499e8">■</span> Verbrauch</span><span><span style="color:#43c98a">■</span> Solarertrag</span></div></div>';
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
            $labelY = max(20, $solarY - 24);
            $chart .= '<text x="'.($x+21).'" y="'.round($labelY,1).'" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="17" font-weight="900" fill="#63baff" stroke="#17212d" stroke-width="3" paint-order="stroke" stroke-linejoin="round">V '.number_format((float)$point['value'],1,',','.').'</text>';
            $chart .= '<text x="'.($x+21).'" y="'.round($labelY+18,1).'" text-anchor="middle" font-family="Arial,Helvetica,sans-serif" font-size="17" font-weight="900" fill="#78e0a9" stroke="#17212d" stroke-width="3" paint-order="stroke" stroke-linejoin="round">S '.number_format((float)$point['solar'],1,',','.').'</text>';
            $chart .= '<text class="chart-label" x="'.($x+21).'" y="187" text-anchor="middle">'.htmlspecialchars($point['date'],ENT_QUOTES,'UTF-8').'</text>';
        }
        $chart .= '</svg>';
        $html .= '<div class="chart-title" style="margin-top:10px">Tagesverlauf – letzte 7 Tage</div>';
        $html .= '<div class="chart-card">'.$chart.'</div>';

        // Tagesverlauf des aktuellen Tages: Verbrauch, Vortag zur gleichen Stunde und Solarertrag.
        $dayItems = $data['hourlyTotal'];
        $dayMax = 0.1;
        foreach ($dayItems as $point) {
            $dayMax = max($dayMax, (float)$point['value'], (float)$point['average'], (float)$point['solar']);
        }
        $plotLeft = 38; $plotRight = 548; $plotTop = 18; $plotBottom = 174;
        $dayPoints = ['value'=>[], 'average'=>[], 'solar'=>[]];
        foreach ($dayItems as $point) {
            $position = isset($point['position']) ? (float)$point['position'] : 0.0;
            $x = $plotLeft + ($position * ($plotRight - $plotLeft));
            foreach (['value','average','solar'] as $seriesKey) {
                $y = $plotBottom - ((float)$point[$seriesKey] / $dayMax) * ($plotBottom - $plotTop);
                $dayPoints[$seriesKey][] = round($x,1).','.round($y,1);
            }
        }
        $consumptionLine = implode(' ', $dayPoints['value']);
        // Prognosepunkte wurden bereits in Collect() mit derselben lokalen
        // Symcon-Uhrzeit wie die Ist-Werte berechnet. Hier nur noch zeichnen.
        foreach (($data['forecast'] ?? []) as $forecastPoint) {
            $forecastX = $plotLeft + ((float)$forecastPoint['position'] * ($plotRight - $plotLeft));
            $forecastY = $plotBottom - ((float)$forecastPoint['average'] / $dayMax) * ($plotBottom - $plotTop);
            $dayPoints['average'][] = round($forecastX,1).','.round($forecastY,1);
        }
        $averageLine = implode(' ', $dayPoints['average']);
        $solarLine = implode(' ', $dayPoints['solar']);
        $dayChart = '<svg class="chart" viewBox="0 0 560 220" role="img" aria-label="Tagesverlauf heute mit Verbrauch, Vortag und Solarertrag">';
        $dayChart .= '<line x1="'.$plotLeft.'" y1="'.$plotBottom.'" x2="'.$plotRight.'" y2="'.$plotBottom.'" stroke="#9aa8b6"/>';
        foreach ([0,6,12,18,24] as $hourMark) {
            $x = $plotLeft + ($hourMark / 24) * ($plotRight - $plotLeft);
            $dayChart .= '<line x1="'.round($x,1).'" y1="'.$plotTop.'" x2="'.round($x,1).'" y2="'.$plotBottom.'" stroke="#596879" stroke-dasharray="3 5"/>';
            $dayChart .= '<text x="'.round($x,1).'" y="197" text-anchor="middle" class="chart-label">'.sprintf('%02d',$hourMark).'</text>';
        }
        $dayChart .= '<polyline points="'.$consumptionLine.'" fill="none" stroke="#2196e8" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>';
        $dayChart .= '<polyline points="'.$averageLine.'" fill="none" stroke="#e6c84a" stroke-width="2.5" stroke-dasharray="6 4" stroke-linejoin="round"/>';
        $dayChart .= '<polyline points="'.$solarLine.'" fill="none" stroke="#54c58b" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>';
        $dayChart .= '</svg>';
        $html .= '<div class="chart-title" style="margin-top:12px">Tagesverlauf</div>';
        $html .= '<div class="chart-card">'.$dayChart.'<div style="display:flex;flex-wrap:wrap;gap:12px;font-size:12px;font-weight:700;color:#e5edf5;padding:4px 2px 1px"><span><span style="color:#2196e8">━</span> Verbrauch</span><span><span style="color:#e6c84a">┄</span> Durchschnitt (365 Tage)</span><span><span style="color:#54c58b">━</span> Solarertrag</span></div></div>';
        // Alle Einzelverbraucher-Balken verwenden denselben durchgehenden Verlauf
        // wie die Leistungsanzeige. Die Hintergrundgrafik wird auf die volle Skala
        // bezogen, damit kurze Füllbalken nicht fälschlich komplett rot erscheinen.
        $barStyle = static function ($value, $maxValue, $redAt): string {
            $maxValue = max(0.001, (float)$maxValue);
            $redAt = max(0.001, min($maxValue, (float)$redAt));
            $value = max(0.0, (float)$value);
            $redStop = max(0.0, min(100.0, $redAt / $maxValue * 100.0));
            $yellowStop = $redStop * 0.55;
            $orangeStop = $redStop * 0.80;
            $gradient = 'linear-gradient(90deg,#22c55e 0%,#facc15 ' . number_format($yellowStop, 2, '.', '') . '%,#f97316 ' . number_format($orangeStop, 2, '.', '') . '%,#ef4444 ' . number_format($redStop, 2, '.', '') . '%,#ef4444 100%)';
            $width = min(100.0, $value / $maxValue * 100.0);
            $backgroundSize = $value > 0.0 ? max(100.0, $maxValue / min($maxValue, $value) * 100.0) : 100.0;
            return 'width:' . number_format($width, 2, '.', '') . '%;background:' . $gradient . ';background-size:' . number_format($backgroundSize, 2, '.', '') . '% 100%;background-position:left center';
        };
        foreach ($sources as $index=>$source) {
            $dailyMax = max(0.001, $this->ReadPropertyFloat('SourceDailyMax'));
            $yearMax = max(0.001, $this->ReadPropertyFloat('SourceYearMax'));
            $dailyRed = max(0.001, $this->ReadPropertyFloat('SourceDailyRed'));
            $yearRed = max(0.001, $this->ReadPropertyFloat('SourceYearRed'));
            $todayStyle = $barStyle($source['today'], $dailyMax, $dailyRed);
            $yesterdayStyle = $barStyle($source['yesterday'], $dailyMax, $dailyRed);
            $yearValue = (float)$source['year'];
            $yearStyle = $barStyle($yearValue, $yearMax, $yearRed);
            $name = mb_strtolower($source['name']);
            $deviceIcon = '⚡';
            if (strpos($name, 'tv') !== false || strpos($name, 'fernseher') !== false) $deviceIcon = '▣';
            elseif (strpos($name, 'spül') !== false || strpos($name, 'geschirr') !== false) $deviceIcon = '▤';
            elseif (strpos($name, 'wasch') !== false) $deviceIcon = '▥';
            elseif (strpos($name, 'trock') !== false) $deviceIcon = '◫';
            elseif (strpos($name, 'auto') !== false) $deviceIcon = '▰';
            elseif (strpos($name, 'druck') !== false) $deviceIcon = '▧';
            $html .= '<section class="device-card' . ($index === 0 && (float)$source['today'] > 0 ? ' top' : '') . '"><div class="device-head"><div class="rank">' . ($index + 1) . '</div><span class="device-icon">' . $deviceIcon . '</span><div class="device-name">' . htmlspecialchars($source['name'], ENT_QUOTES, 'UTF-8') . '</div><div class="device-current"><span class="today-value">' . $fmt($source['today']) . '</span><span class="power-value" data-power-id="' . (int)($source['powerVariableID'] ?? 0) . '">' . number_format((float)$source['currentPowerW'], 0, ',', '.') . ' W</span></div></div>';
            $html .= '<div class="bar"><div class="bar-fill" style="' . $todayStyle . '"></div></div>';
            $html .= '<div class="stats"><div class="stat yesterday"><div class="stat-head"><span class="stat-label">Gestern</span><span class="stat-value">' . $fmt($source['yesterday']) . '</span></div><div class="stat-bar"><div class="stat-bar-fill" style="' . $yesterdayStyle . '"></div></div></div><div class="stat year"><div class="stat-head"><span class="stat-label">Jahr</span><span class="stat-value">' . $fmtYear($source['year']) . '</span></div><div class="stat-bar"><div class="stat-bar-fill" style="' . $yearStyle . '"></div></div></div></div></section>';
        }
        if (!empty($data['waterYears'])) {
            $waterMax = max(0.001, $this->ReadPropertyFloat('WaterYearMax'));
            $waterRed = max(0.001, $this->ReadPropertyFloat('WaterYearRed'));
            $waterRedStop = number_format(max(0.0, min(100.0, $waterRed / $waterMax * 100.0)), 1, '.', '');
            $waterYellowStop = number_format((float)$waterRedStop * 0.55, 1, '.', '');
            $waterOrangeStop = number_format((float)$waterRedStop * 0.80, 1, '.', '');
            $waterChart = '<svg class="chart" viewBox="0 0 700 350" role="img" aria-label="Wasserverbrauch der letzten fünf Jahre"><defs><linearGradient id="waterAnnualGradient" x1="92" y1="0" x2="457" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0%" stop-color="#35bd68"/><stop offset="'.$waterYellowStop.'%" stop-color="#f0d52c"/><stop offset="'.$waterOrangeStop.'%" stop-color="#f28a24"/><stop offset="'.$waterRedStop.'%" stop-color="#e43b32"/><stop offset="100%" stop-color="#e43b32"/></linearGradient></defs>';
            foreach ($data['waterYears'] as $i=>$waterYear) {
                $y = 42 + ($i * 65);
                $waterValue = max(0.0, (float)$waterYear['value']);
                $barW = 365 * min(1.0, $waterValue / $waterMax);
                $waterChart .= '<text x="8" y="'.($y+8).'" font-size="25" font-weight="700" fill="#e5edf5">'.(int)$waterYear['year'].'</text>';
                $waterChart .= '<rect x="92" y="'.($y-15).'" width="365" height="22" rx="7" fill="#26394a"/>';
                $waterChart .= '<rect x="92" y="'.($y-15).'" width="'.max(1,round($barW,1)).'" height="22" rx="7" fill="url(#waterAnnualGradient)"/>';
                $waterChart .= '<text x="475" y="'.($y+3).'" text-anchor="start" font-size="27" font-weight="700" fill="#9beaf0">'.number_format((float)$waterYear['value'],2,',','.').' m³</text>';
            }
            $waterChart .= '</svg>';
            $html .= '<div class="chart-title" style="margin-top:12px">Wasserverbrauch</div>';
            $html .= '<div class="chart-card">'.$waterChart.'</div>';
        }
        // IPSView HTMLBox documents have origin "null"; load the hook as a script
        // (JSONP) so the browser does not apply fetch/XHR CORS restrictions.
        $liveHook = 'hook/edash-live-' . $this->InstanceID;
        $liveToken = $this->ReadAttributeString('LiveToken');
        $html .= '<script>(function(){const hook=' . json_encode($liveHook) . ';const token=' . json_encode($liveToken) . ';window.EDASH_liveUpdate=function(data){if(!data||!data.power)return;document.querySelectorAll(".power-value[data-power-id]").forEach(function(node){const id=node.getAttribute("data-power-id");if(Object.prototype.hasOwnProperty.call(data.power,id)){node.textContent=new Intl.NumberFormat("de-DE",{maximumFractionDigits:0}).format(Number(data.power[id]))+" W";}});};function updateLivePower(){const script=document.createElement("script");script.async=true;script.src=hook+"?token="+encodeURIComponent(token)+"&t="+Date.now();script.onerror=function(){console.warn("EnergieDashboard Live-Update: WebHook-Skript konnte nicht geladen werden.");script.remove();};script.onload=function(){script.remove();};document.head.appendChild(script);}updateLivePower();setInterval(updateLivePower,5000);})();</script>';
        $html .= '<div class="updated">Aktualisiert: ' . date('d.m.Y H:i:s') . '</div></div>';
        SetValue($this->GetIDForIdent('HTML'), $html);
    }

    private function UpdatePowerHTMLVariable(): void
    {
        $housePowerID = $this->ReadPropertyInteger('HouseSolarPowerVariableID');
        $solarPowerID = $this->ReadPropertyInteger('SolarPowerVariableID');
        $housePower = $housePowerID > 0 && IPS_VariableExists($housePowerID) ? (float)GetValue($housePowerID) : 0.0;
        $solarPower = $solarPowerID > 0 && IPS_VariableExists($solarPowerID) ? (float)GetValue($solarPowerID) : 0.0;
        $houseMax = max(0.001, $this->ReadPropertyFloat('PowerConsumptionMax'));
        $houseRed = max(0.001, $this->ReadPropertyFloat('PowerConsumptionRed'));
        $solarMax = max(0.001, $this->ReadPropertyFloat('PowerSolarMax'));
        $solarRed = max(0.0, min($solarMax, $this->ReadPropertyFloat('PowerSolarRed')));
        $houseWidth = number_format(max(0.0, min(100.0, $housePower / $houseMax * 100.0)), 1, '.', '');
        $solarWidth = number_format(max(0.0, min(100.0, $solarPower / $solarMax * 100.0)), 1, '.', '');
        $houseRedStop = number_format(max(0.0, min(100.0, $houseRed / $houseMax * 100.0)), 1, '.', '');
        $houseYellowStop = number_format((float)$houseRedStop * 0.55, 1, '.', '');
        $houseOrangeStop = number_format((float)$houseRedStop * 0.80, 1, '.', '');
        $solarRedStop = number_format(max(0.0, min(100.0, $solarRed / $solarMax * 100.0)), 1, '.', '');
        $solarOrangeStop = number_format((float)$solarRedStop + (100.0-(float)$solarRedStop)*0.45, 1, '.', '');
        $solarYellowStop = number_format((float)$solarRedStop + (100.0-(float)$solarRedStop)*0.75, 1, '.', '');
        $houseGradient = 'linear-gradient(90deg,#22c55e 0%,#facc15 '.$houseYellowStop.'%,#f97316 '.$houseOrangeStop.'%,#ef4444 '.$houseRedStop.'%,#ef4444 100%)';
        $solarGradient = 'linear-gradient(90deg,#ef4444 0%,#ef4444 '.$solarRedStop.'%,#f97316 '.$solarOrangeStop.'%,#facc15 '.$solarYellowStop.'%,#22c55e 100%)';
        // Keep the gradient scaled to the full track, not compressed into the current fill width.
        $houseGradientSize = number_format(max(100.0, $houseMax / max(0.001, min($houseMax, abs($housePower))) * 100.0), 1, '.', '') . '% 100%';
        $solarGradientSize = number_format(max(100.0, $solarMax / max(0.001, min($solarMax, abs($solarPower))) * 100.0), 1, '.', '') . '% 100%';
        $houseText = number_format($housePower, 0, ',', '.');
        $solarText = number_format($solarPower, 0, ',', '.');
        $hook = 'hook/edash-live-' . $this->InstanceID;
        $token = $this->ReadAttributeString('LiveToken');

        $html = '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<style>*{box-sizing:border-box}html,body{margin:0;padding:0;width:95px;height:80px;overflow:hidden;background:#000}'
            . '.energy-mini{width:95px;height:80px;padding:2px 4px;background:#050505;color:#fff;border:0;border-radius:0;display:flex;flex-direction:column;justify-content:space-between;font-family:Arial,Helvetica,sans-serif}'
            . '.energy-row{height:24px;position:relative;display:flex;align-items:center;justify-content:flex-start;gap:2px;white-space:nowrap}'
            . '.energy-row>div{position:absolute;left:50%;transform:translateX(-50%);display:flex;align-items:baseline;white-space:nowrap}'
            . '.energy-icon{width:18px;height:21px;flex:0 0 18px;display:block}'
            . '.energy-number{font-size:20px;font-weight:800;letter-spacing:-1px;line-height:1;font-variant-numeric:tabular-nums}'
            . '.energy-unit{font-size:11px;font-weight:700;margin-left:1px}'
            . '.energy-house{color:#16b8ff}.energy-solar{color:#4be879}'
            . '.energy-bar{height:5px;width:100%;background:#293541;border-radius:8px;overflow:hidden}'
            . '.energy-fill{height:100%;width:0;border-radius:8px;transition:width .25s ease}'
            . '.energy-fill.house,.energy-fill.solar{background:#22c55e}'
            . '.energy-divider{display:none}</style>'
            . '<div class="energy-mini">'
            . '<div><div class="energy-row"><svg class="energy-icon energy-house" viewBox="0 0 24 30" aria-hidden="true"><path fill="currentColor" d="M13.8 0 3 16h7l-1 14L21 12h-7.2L13.8 0z"/></svg><div><span id="house-value" class="energy-number">' . $houseText . '</span><span class="energy-unit energy-house">W</span></div></div>'
            . '<div class="energy-bar"><div id="house-fill" class="energy-fill house" style="width:' . $houseWidth . '%;background:' . $houseGradient . ';background-size:' . $houseGradientSize . ';background-position:left center"></div></div></div>'
            
            . '<div><div class="energy-row"><svg class="energy-icon energy-solar" viewBox="0 0 30 30" aria-hidden="true"><circle cx="15" cy="15" r="6" fill="currentColor"/><g stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M15 1v4M15 25v4M1 15h4M25 15h4M5.1 5.1 8 8M22 22l2.9 2.9M24.9 5.1 22 8M8 22l-2.9 2.9"/></g></svg><div><span id="solar-value" class="energy-number">' . $solarText . '</span><span class="energy-unit energy-solar">W</span></div></div>'
            . '<div class="energy-bar"><div id="solar-fill" class="energy-fill solar" style="width:' . $solarWidth . '%;background:' . $solarGradient . ';background-size:' . $solarGradientSize . ';background-position:left center"></div></div></div>'
            . '</div>'
            . '<script>(function(){const hook=' . json_encode($hook) . ';const token=' . json_encode($token) . ';window.EDASH_energyUpdate=function(data){if(!data)return;const h=Number(data.housePower)||0;const s=Number(data.solarPower)||0;const hv=document.getElementById("house-value");const sv=document.getElementById("solar-value");const hf=document.getElementById("house-fill");const sf=document.getElementById("solar-fill");if(hv)hv.textContent=new Intl.NumberFormat("de-DE",{maximumFractionDigits:0}).format(h);if(sv)sv.textContent=new Intl.NumberFormat("de-DE",{maximumFractionDigits:0}).format(s);if(hf){hf.style.width=Math.max(0,Math.min(100,h/' . json_encode($houseMax) . '*100))+"%";hf.style.background=' . json_encode($houseGradient) . ';hf.style.backgroundSize=Math.max(100,' . json_encode($houseMax) . '/Math.max(0.001,Math.min(' . json_encode($houseMax) . ',Math.abs(h)))*100)+"% 100%";}if(sf){sf.style.width=Math.max(0,Math.min(100,s/' . json_encode($solarMax) . '*100))+"%";sf.style.background=' . json_encode($solarGradient) . ';sf.style.backgroundSize=Math.max(100,' . json_encode($solarMax) . '/Math.max(0.001,Math.min(' . json_encode($solarMax) . ',Math.abs(s)))*100)+"% 100%";}};function poll(){const script=document.createElement("script");script.async=true;script.src=hook+"?token="+encodeURIComponent(token)+"&t="+Date.now();script.onload=function(){script.remove();};script.onerror=function(){script.remove();};document.head.appendChild(script);}poll();setInterval(poll,5000);})();</script>';

        SetValue($this->GetIDForIdent('PowerHTML'), $html);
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
        $start = time() - (800 * 86400);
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
        // Messwerte werden direkt aus dem IP-Symcon-Archiv gelesen.
        // Keine zusätzliche JSON-Historie im Instanzattribut aufbauen.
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
        // Alte, möglicherweise sehr große JSON-Historie sicher verwerfen.
        // Die Dashboard-Auswertung verwendet das IP-Symcon-Archiv.
        $this->WriteAttributeString('Samples', '{}');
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
