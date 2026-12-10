<?php

declare(strict_types=1);

/**
 * Sends one reversal record to PMS for one practitioner, to learn whether PMS accepts negative points.
 * Usage: php scripts/pms_negative_test.php REG_NO [--send]
 * Without --send it only shows the record. Nothing is written to this system either way.
 */
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$reg  = strtoupper(trim((string) ($argv[1] ?? '')));
$send = in_array('--send', $argv, true);
if ($reg === '') {
    fwrite(STDERR, "Give the registration number.\n");
    exit(1);
}

$pdo  = VetBoard\Database::getInstance()->getPdo();
$stmt = $pdo->prepare(
    "SELECT s.event_id, s.pms_reg_no, s.activity_number, s.cpd_points, s.cpd_hours, s.created_at, e.title, e.end_date, e.provider_name
     FROM pms_points_sends s JOIN events e ON e.id = s.event_id
     WHERE s.reg_no = :r AND s.status = 'sent' ORDER BY s.id DESC"
);
$stmt->execute([':r' => $reg]);
$rows = $stmt->fetchAll();

if (!$rows) {
    fwrite(STDERR, "No sent points found for that number.\n");
    exit(1);
}

$row = $rows[0];
if (count($rows) > 1) {
    echo count($rows) . " sends found; using the latest (event " . $row['event_id'] . ").\n";
}

$record = [
    'record_sn'        => 'R' . VetBoard\PmsPointsSender::recordSn((int) $row['event_id'], $reg),
    'kvb_reg_number'   => $row['pms_reg_no'],
    'activity_number'  => $row['activity_number'],
    'activity_title'   => $row['title'],
    'date_of_activity' => (string) $row['end_date'],
    'cpd_hours'        => -abs((float) $row['cpd_hours']),
    'cpd_points'       => -abs((float) $row['cpd_points']),
];

echo "Originally sent " . $row['created_at'] . "\nRecord:\n" . json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

if (!$send) {
    echo "\nNothing was sent. Run again with --send to send this one record.\n";
    exit(0);
}

$reply = (new VetBoard\PmsClient())->uploadPoints([$record], trim((string) ($row['provider_name'] ?? '')));
echo "\nPMS answered (HTTP " . $reply['http'] . ", " . $reply['ms'] . "ms):\n" . json_encode($reply['json'] ?? $reply['message'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
