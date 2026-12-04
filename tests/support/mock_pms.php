<?php
// A tiny stand-in for the KVB register, for tests only. Run: php -S 127.0.0.1:PORT tests/support/mock_pms.php
// VTC91111 is held for ID 99999999, and a few other numbers are held for the provider-check tests; every other number is not found.
header('Content-Type: application/json');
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
