<?php
// A tiny stand-in for the KVB register, for tests only. Run: php -S 127.0.0.1:PORT tests/support/mock_pms.php
// VTC91111 is held for ID 99999999, and a few other numbers are held for the provider-check tests; every other number is not found.
header('Content-Type: application/json');
if (str_ends_with((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/cpd-points/upload-points')) {
    // Points uploads: every record is kept in a log file for the tests. VTX00001 is rejected, VTX00002 gets no answer.
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $recs = $body['records'] ?? [];
    foreach ($recs as $rec) {
        file_put_contents(sys_get_temp_dir() . '/mock_pms_uploads.jsonl', json_encode($rec) . "\n", FILE_APPEND);
    }
    $regs = array_column($recs, 'kvb_reg_number');
    if (in_array('VTX00002', $regs, true)) {
        http_response_code(502);
        echo 'Bad gateway';
        return;
    }
    $errors = [];
    if (in_array('VTX00001', $regs, true)) {
        $errors[] = ['kvb_reg_number' => 'VTX00001', 'message' => 'Rejected'];
    }
    echo json_encode(['success' => true, 'processed' => count($recs) - count($errors), 'failed' => count($errors), 'errors' => $errors]);
    return;
}

$reg = strtoupper((string) ($_GET['reg_number'] ?? ''));

if ($reg === 'VTC91111') {
    echo json_encode(['success' => true, 'data' => ['reg_number' => 'VTC91111', 'id_passport_number' => '99999999', 'first_name' => 'Mock', 'last_name' => 'Person']]);
    return;
}

$known = [
    // Complete record: can be registered.
    'VTC92222' => ['reg_number' => 'VTC92222', 'id_passport_number' => '55555555', 'first_name' => 'Full', 'last_name' => 'Record', 'email' => 'full.record@example.test', 'phone_number' => '0722000000'],
    // No email or phone: cannot be registered here.
    'VTC94444' => ['reg_number' => 'VTC94444', 'id_passport_number' => '66666666', 'first_name' => 'Thin', 'last_name' => 'Record'],
    // The same digits held under two prefixes.
    'VTA09333' => ['reg_number' => 'VTA09333', 'id_passport_number' => '71111111', 'first_name' => 'Twin', 'last_name' => 'One'],
    'VTB09333' => ['reg_number' => 'VTB09333', 'id_passport_number' => '72222222', 'first_name' => 'Twin', 'last_name' => 'Two'],
];
if (isset($known[$reg])) {
    echo json_encode(['success' => true, 'data' => $known[$reg]]);
    return;
}

http_response_code(404);
echo json_encode(['success' => false, 'message' => 'Not found']);
