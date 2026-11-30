<?php

declare(strict_types=1);

/*
 * Receives Content-Security-Policy violation reports from browsers. No session, no database.
 * Writes one cleaned line per report (what was blocked and on which page; no query strings, so no event tokens).
 */

require_once __DIR__ . '/../vendor/autoload.php';

use VetBoard\Csp;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

http_response_code(204);

$raw = (string) file_get_contents('php://input', false, null, 0, 8192);
$body = json_decode($raw, true);

if (is_array($body) && Csp::allowReport()) {
    $line = Csp::describeReport($body);
    if ($line !== null) {
        error_log($line);
    }
}
