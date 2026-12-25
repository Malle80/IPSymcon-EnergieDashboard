<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$id = isset($_GET['instanceID']) ? (int)$_GET['instanceID'] : 0;
if ($id <= 0 || !IPS_InstanceExists($id)) {
    http_response_code(400);
    echo json_encode(['error' => 'Ungültige oder fehlende instanceID']);
    exit;
}
try {
    if (isset($_GET['date'])) {
        echo json_encode(EDASH_GetDayChartData($id, (string)$_GET['date']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        echo json_encode(EDASH_GetDashboardData($id), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
