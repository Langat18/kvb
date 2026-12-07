<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';

use VetBoard\Auth;
use VetBoard\Event;
use VetBoard\PmsAutofill;
use VetBoard\StaffRegistration;

Auth::startSession();
Auth::requirePermission('record_manual_attendance');

$user = Auth::user();

$token = trim($_GET['token'] ?? '');
$event = $token !== '' ? (new Event())->findByViewToken($token) : null;

if (!$event) {
    $_SESSION['error'] = 'Event not found.';
    header('Location: /events/index.php');
    exit;
}

$fromUpload = (int) ($_GET['upload'] ?? 0);
$self = '/events/register_for.php?token=' . urlencode($token) . ($fromUpload > 0 ? '&upload=' . $fromUpload : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        \VetBoard\ErrorPage::stop('Invalid security token.');
    }

    $input  = [];
    foreach (['reg_no', 'name', 'id_number', 'email', 'phone', 'note'] as $k) {
        $input[$k] = trim((string) ($_POST[$k] ?? ''));
    }

    $result = (new StaffRegistration())->register((int) $event['id'], $input, (int) $user['id'], PmsAutofill::clientIp());

    if ($result['ok']) {
        $_SESSION['reg_for_success'] = $result['message'];
    } else {
        $_SESSION['reg_for_error'] = $result['message'];
        $_SESSION['reg_for_form']  = $input;
    }

    header('Location: ' . $self);
    exit;
}

$success = $_SESSION['reg_for_success'] ?? null;
$error   = $_SESSION['reg_for_error']   ?? null;
$form    = $_SESSION['reg_for_form']    ?? [];
unset($_SESSION['reg_for_success'], $_SESSION['reg_for_error'], $_SESSION['reg_for_form']);

if ($form === [] && $fromUpload > 0 && \VetBoard\RegNo::isValid(\VetBoard\RegNo::normalise((string) ($_GET['reg_no'] ?? '')))) {
    $form = ['reg_no' => \VetBoard\RegNo::normalise((string) $_GET['reg_no']), 'name' => mb_substr(trim((string) ($_GET['name'] ?? '')), 0, 120), 'note' => 'Attended virtually per the provider sheet'];
}

$staffSvc = new StaffRegistration();
$recent   = $staffSvc->recentForEvent((int) $event['id'], 8);
$total    = $staffSvc->countForEvent((int) $event['id']);

$h   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$val = static fn(string $k): string => $h($form[$k] ?? '');

$viewUrl     = '/events/view.php?token=' . urlencode($token);
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/index.php'],
    ['label' => 'Events', 'url' => '/events/index.php'],
    ['label' => $event['title'], 'url' => $viewUrl],
    ['label' => 'Register a person', 'url' => null],
];

require __DIR__ . '/../templates/sidebar_data.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Register a person - <?= $h($event['title']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.css?v=<?= \VetBoard\Assets::version('/assets/css/style.css') ?>">
</head>
<body class="has-app-sidebar">
<?php require __DIR__ . '/../templates/nav.php'; ?>
<div class="page-with-sidebar">
<div class="sf">
    <div class="sf-head">
        <div>
            <h1>Register a person</h1>
            <p>For people who cannot use the public form.</p>
        </div>
        <a href="<?= $h($fromUpload > 0 ? '/events/provider_check.php?token=' . urlencode($token) . '&upload=' . $fromUpload : $viewUrl) ?>" class="btn btn-ghost"><?= $fromUpload > 0 ? 'Back to provider check' : 'Back to event' ?></a>
    </div>

    <?php if ($success): ?><div class="alert alert-success"><?= $h($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= $h($error) ?></div><?php endif; ?>

    <div class="sf-layout">
    <section class="sf-card">
        <div class="sf-card-h"><h2>Person details</h2></div>
        <form method="POST" action="<?= $h($self) ?>" class="sf-card-b" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">

            <div class="sf-grid">
                <div class="sf-field">
                    <label for="reg_no">Registration number <span class="req">*</span></label>
                    <input type="text" id="reg_no" name="reg_no" required maxlength="10" autocapitalize="characters" placeholder="e.g. 1234 or VTA12345" value="<?= $val('reg_no') ?>">
                </div>
                <div class="sf-field">
                    <label for="name">Full name <span class="req">*</span></label>
                    <input type="text" id="name" name="name" required autocomplete="off" value="<?= $val('name') ?>">
                </div>
                <div class="sf-field">
                    <label for="id_number">ID or passport number <span class="req">*</span></label>
                    <input type="text" id="id_number" name="id_number" required inputmode="text" value="<?= $val('id_number') ?>">
                </div>
                <div class="sf-field">
                    <label for="phone">Phone <span class="req">*</span></label>
                    <input type="tel" id="phone" name="phone" required value="<?= $val('phone') ?>">
                </div>
                <div class="sf-field sf-wide">
                    <label for="email">Email <span class="req">*</span></label>
                    <input type="email" id="email" name="email" required value="<?= $val('email') ?>">
                </div>
                <div class="sf-field sf-wide">
                    <label for="note">Reason <span class="req">*</span></label>
                    <input type="text" id="note" name="note" required minlength="<?= StaffRegistration::NOTE_MIN ?>" maxlength="<?= StaffRegistration::NOTE_MAX ?>" placeholder="e.g. No ID on the KVB register" value="<?= $val('note') ?>">
                    <small>Saved with your name. Existing people must match the ID on file.</small>
                </div>
            </div>

            <div class="sf-actions">
                <button type="submit" class="btn btn-primary">Register</button>
            </div>
        </form>
    </section>

    <aside class="sf-card">
        <div class="sf-card-h">
            <h2>Registered by staff</h2>
            <span class="sf-count"><?= (int) $total ?></span>
        </div>
        <?php if (!$recent): ?>
            <p class="sf-empty">No one yet for this event.</p>
        <?php else: ?>
            <ul class="sf-list">
                <?php foreach ($recent as $r): ?>
                    <li>
                        <div class="sf-li-top"><strong><?= $h($r['reg_no']) ?></strong><span><?= $h(date('j M, H:i', strtotime((string) $r['registered_at']))) ?></span></div>
                        <div class="sf-li-name"><?= $h($r['name']) ?></div>
                        <div class="sf-li-note"><?= $h($r['staff_note']) ?><?= $r['staff_name'] ? ' · ' . $h($r['staff_name']) : '' ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($total > count($recent)): ?>
                <p class="sf-more">Showing the latest <?= count($recent) ?> of <?= (int) $total ?>.</p>
            <?php endif; ?>
        <?php endif; ?>
    </aside>
    </div>
</div>
</div>
</body>
</html>
