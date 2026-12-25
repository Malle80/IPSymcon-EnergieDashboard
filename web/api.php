<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$instanceID = isset($_GET['instanceID']) ? (int)$_GET['instanceID'] : 0;
if ($instanceID <= 0 || !IPS_InstanceExists($instanceID)) {
    http_response_code(400);
    echo json_encode(['error' => 'Ungültige oder fehlende instanceID']);
    exit;
}

try {
    $data = EDASH_GetDashboardData($instanceID);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
