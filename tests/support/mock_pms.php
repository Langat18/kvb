<?php
// A tiny stand-in for the KVB register, for tests only. Run: php -S 127.0.0.1:PORT tests/support/mock_pms.php
// VTC91111 is held for ID 99999999; every other number is not found.
header('Content-Type: application/json');
$reg = strtoupper((string) ($_GET['reg_number'] ?? ''));

if ($reg === 'VTC91111') {
    echo json_encode(['success' => true, 'data' => ['reg_number' => 'VTC91111', 'id_passport_number' => '99999999', 'first_name' => 'Mock', 'last_name' => 'Person']]);
    return;
}

http_response_code(404);
echo json_encode(['success' => false, 'message' => 'Not found']);
