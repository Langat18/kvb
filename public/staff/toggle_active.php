<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';

use VetBoard\Auth;
use VetBoard\Staff;

Auth::startSession();
Auth::requirePermission('manage_staff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    \VetBoard\ErrorPage::stop('Invalid request.');
}

$id     = (int) ($_POST['id']     ?? 0);
$active = ($_POST['active'] ?? '') === '1';

$user = Auth::user();
if ($id === (int) $user['id']) {
    $_SESSION['error'] = 'You cannot deactivate your own account.';
    header('Location: /staff/index.php');
    exit;
}

$staffModel = new Staff();

try {
    $staffModel->setActive($id, $active, (string) $user['role']);
    $_SESSION['success'] = $active ? 'Account reactivated.' : 'Account deactivated.';
} catch (\InvalidArgumentException $e) {
    $_SESSION['error'] = $e->getMessage();
}

header('Location: /staff/index.php');
exit;
