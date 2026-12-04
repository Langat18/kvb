<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';

use VetBoard\Auth;
use VetBoard\Event;
use VetBoard\ProviderCheck;
use VetBoard\ProviderClearance;
use VetBoard\ProviderSheet;
use VetBoard\ProviderSheetException;

Auth::startSession();
Auth::requirePermission('verify_provider_points');

$user  = Auth::user();
$token = trim($_GET['token'] ?? '');
$event = $token !== '' ? (new Event())->findByViewToken($token) : null;

if (!$event) {
    $_SESSION['error'] = 'Event not found.';
    header('Location: /events/index.php');
    exit;
}

$check     = new ProviderCheck();
$clearance = new ProviderClearance();
$eventId  = (int) $event['id'];
$viewUrl  = '/events/view.php?token=' . urlencode($token);
$self     = '/events/provider_check.php?token=' . urlencode($token);
$uploadId = (int) ($_GET['upload'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        \VetBoard\ErrorPage::stop('Invalid security token.');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'upload') {
        $file = $_FILES['sheet'] ?? null;

        try {
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
                throw new ProviderSheetException('Choose a file to upload.');
            }
            if ($check->tooManyRecent((int) $user['id'])) {
                throw new ProviderSheetException('Too many uploads in the last hour. Try again later.');
            }

            $parsed = ProviderSheet::parse((string) $file['tmp_name'], (string) $file['name']);

            if (!ProviderCheck::sameActivity($parsed['code'], $event['event_code'] ?? null)) {
                throw new ProviderSheetException('This sheet is for ' . $parsed['code'] . ', not for this event.');
            }

            $id = $check->store($event, (int) $user['id'], hash_file('sha256', (string) $file['tmp_name']), (string) $file['name'], $parsed);

            header('Location: ' . $self . '&upload=' . $id);
            exit;
        } catch (ProviderSheetException $e) {
            $_SESSION['provider_error'] = $e->getMessage();
        } catch (\Throwable $e) {
            error_log('Provider check upload failed: ' . $e->getMessage());
            $_SESSION['provider_error'] = 'A system error occurred. Please try again.';
        }

        header('Location: ' . $self);
        exit;
    }

    if ($action === 'use' || $action === 'skip') {
        $post = (int) ($_POST['upload'] ?? 0);
        if ($check->find($post, $eventId) !== null) {
            $result = $check->resolve($post, $eventId, (string) ($_POST['ref'] ?? ''), $action);
            $_SESSION[$result['ok'] ? 'provider_success' : 'provider_error'] = $result['message'];
        }
        header('Location: ' . $self . '&upload=' . $post);
        exit;
    }

    if ($action === 'clear' || $action === 'waive') {
        $post = (int) ($_POST['upload'] ?? 0);
        try {
            if ($action === 'clear') {
                if ($check->find($post, $eventId) === null) {
                    throw new ProviderSheetException('Open a checked sheet first.');
                }
                if ($check->unmatched($post, $eventId) !== []) {
                    throw new ProviderSheetException('Use or skip the numbers that were not matched first.');
                }
                $clearance->clear($eventId, (int) $user['id'], ProviderClearance::CHECKED, $post, '');
                $_SESSION['provider_success'] = 'Check completed. Virtual points can now go to PMS.';
            } else {
                $note = trim((string) ($_POST['note'] ?? ''));
                if ($note === '') {
                    throw new ProviderSheetException('Say why there is no sheet.');
                }
                $clearance->clear($eventId, (int) $user['id'], ProviderClearance::WAIVED, null, $note);
                $_SESSION['provider_success'] = 'Virtual points released without a sheet.';
            }
        } catch (ProviderSheetException $e) {
            $_SESSION['provider_error'] = $e->getMessage();
        }
        header('Location: ' . $self . ($action === 'clear' ? '&upload=' . $post : ''));
        exit;
    }

    header('Location: ' . $self);
    exit;
}

$cleared = $clearance->find($eventId);
$success = $_SESSION['provider_success'] ?? null;
$error   = $_SESSION['provider_error'] ?? null;
unset($_SESSION['provider_success'], $_SESSION['provider_error']);

$upload = $uploadId > 0 ? $check->find($uploadId, $eventId) : null;

if ($upload) {
    $comparison = $check->compare($uploadId, $event);
    $unmatched  = $check->unmatched($uploadId, $eventId);
} else {
    $recent = $check->recent($eventId);
}

$h           = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/index.php'],
    ['label' => 'Events', 'url' => '/events/index.php'],
    ['label' => $event['title'], 'url' => $viewUrl],
    ['label' => 'Provider check', 'url' => null],
];

require __DIR__ . '/../templates/sidebar_data.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Provider check - <?= $h($event['title']) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.css?v=<?= \VetBoard\Assets::version('/assets/css/style.css') ?>">
</head>
<body class="has-app-sidebar">
<?php require __DIR__ . '/../templates/nav.php'; ?>
<div class="page-with-sidebar">
<div class="sf">
    <div class="sf-head">
        <div><h1><?= $upload ? 'Check results' : 'Provider check' ?></h1></div>
        <a href="<?= $h($viewUrl) ?>" class="btn btn-ghost">Back to event</a>
    </div>

    <?php if ($success): ?><div class="alert alert-success"><?= $h($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= $h($error) ?></div><?php endif; ?>

<?php if ($cleared): ?>
    <section class="sf-card pc-pad pc-meta">
        <div>
            <strong><?= $cleared['kind'] === ProviderClearance::WAIVED ? 'Released without a sheet' : 'Check completed' ?></strong>
            <div class="pc-muted"><?= $h(date('d M Y, H:i', strtotime((string) $cleared['cleared_at']))) ?><?= $cleared['staff_name'] ? ' &middot; ' . $h($cleared['staff_name']) : '' ?><?= $cleared['note'] !== '' ? ' &middot; ' . $h($cleared['note']) : '' ?></div>
        </div>
        <span class="pc-ok">Virtual points can go to PMS</span>
    </section>
<?php endif; ?>

<?php if (!$upload): ?>
    <section class="sf-card">
        <div class="sf-card-h"><h2>Provider sheet</h2></div>
        <form method="POST" action="<?= $h($self) ?>" enctype="multipart/form-data" class="sf-card-b">
            <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
            <input type="hidden" name="action" value="upload">
            <div class="sf-field">
                <label for="sheet">Sheet</label>
                <input type="file" id="sheet" name="sheet" required accept=".xlsx,.csv">
                <small>.xlsx or .csv, up to 5 MB</small>
            </div>
            <div class="sf-actions"><button type="submit" class="btn btn-primary">Check sheet</button></div>
        </form>
    </section>

    <?php if (!$cleared): ?>
    <section class="sf-card">
        <div class="sf-card-h"><h2>No sheet from the provider</h2></div>
        <form method="POST" action="<?= $h($self) ?>" class="sf-card-b">
            <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
            <input type="hidden" name="action" value="waive">
            <div class="sf-field">
                <label for="note">Reason</label>
                <input type="text" id="note" name="note" maxlength="300" required>
            </div>
            <div class="sf-actions"><button type="submit" class="btn btn-ghost" data-confirm="Release the virtual points to PMS without a provider sheet?">Release virtual points</button></div>
        </form>
    </section>
    <?php endif; ?>

    <?php if ($recent): ?>
    <section class="sf-card">
        <div class="sf-card-h"><h2>Earlier checks</h2></div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Date</th><th>File</th><th>By</th><th>Rows</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($recent as $r): ?>
                    <tr>
                        <td><?= $h(date('d M, H:i', strtotime((string) $r['created_at']))) ?></td>
                        <td><?= $h($r['file_name']) ?></td>
                        <td><?= $h($r['staff_name'] ?? '') ?></td>
                        <td><?= (int) $r['row_count'] ?></td>
                        <td><a href="<?= $h($self . '&upload=' . (int) $r['id']) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

<?php else: ?>
    <section class="sf-card pc-pad pc-meta">
        <div>
            <strong><?= $h($upload['sheet_code']) ?></strong>
            <div class="pc-muted"><?= $h(date('d M', strtotime($event['start_date']))) ?> to <?= $h(date('d M Y', strtotime($event['end_date']))) ?></div>
        </div>
        <span class="pc-ok">Matches this event</span>
    </section>

    <section class="sf-card pc-pad">
        <div class="pc-stats">
            <div><b><?= $comparison['agree'] ?></b><span>agree</span></div>
            <div><b><?= $comparison['add'] + $comparison['reduce'] ?></b><span>differ</span></div>
            <div><b><?= count($comparison['not_in_sheet']) ?></b><span>not in sheet</span></div>
            <div><b><?= count($unmatched) ?></b><span>not matched</span></div>
        </div>
        <?php if ($comparison['onsite'] || $comparison['ambiguous'] || (int) $upload['rejected_count']): ?>
            <p class="pc-muted">
                Left out:
                <?= implode(', ', array_filter([
                    $comparison['onsite'] ? $comparison['onsite'] . ' signed in on-site' : '',
                    $comparison['ambiguous'] ? $comparison['ambiguous'] . ' with two different figures in the sheet' : '',
                    (int) $upload['rejected_count'] ? (int) $upload['rejected_count'] . ' unreadable rows' : '',
                ])) ?>
            </p>
        <?php endif; ?>
    </section>

    <?php if ($unmatched): ?>
    <section class="sf-card">
        <div class="sf-card-h"><h2>Not matched</h2></div>
        <div class="table-scroll">
            <table class="data-table">
                <thead><tr><th>Sheet says</th><th>Closest in system</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($unmatched as $u): ?>
                    <tr>
                        <td><?= $h($u['ref']) ?></td>
                        <td>
                            <?php if ($u['suggestion']): ?>
                                <?= $h($u['suggestion']) ?><?= $u['suggestion_name'] ? ' &middot; ' . $h($u['suggestion_name']) : '' ?>
                            <?php else: ?><span class="pc-muted">No match</span><?php endif; ?>
                        </td>
                        <td>
                            <form method="POST" action="<?= $h($self) ?>" class="pc-inline">
                                <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
                                <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
                                <input type="hidden" name="ref" value="<?= $h($u['ref']) ?>">
                                <?php if ($u['suggestion']): ?><button name="action" value="use" class="btn btn-ghost btn-sm">Use</button><?php endif; ?>
                                <button name="action" value="skip" class="btn btn-ghost btn-sm">Skip</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php if (!$cleared): ?>
    <form method="POST" action="<?= $h($self) ?>" class="pc-inline">
        <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
        <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
        <button name="action" value="clear" class="btn btn-primary"<?= $unmatched ? ' disabled' : '' ?> data-confirm="Mark this check complete and let virtual points go to PMS?">Mark check complete</button>
    </form>
    <?php endif; ?>
    <a href="<?= $h($self) ?>" class="btn btn-ghost">Upload a different sheet</a>
<?php endif; ?>
</div>
</div>
</body>
</html>
