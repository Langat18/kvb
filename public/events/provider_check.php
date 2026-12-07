<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';

use VetBoard\Auth;
use VetBoard\Event;
use VetBoard\CsvCell;
use VetBoard\ProviderApply;
use VetBoard\ProviderCheck;
use VetBoard\ProviderPmsCheck;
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

    if ($action === 'remove') {
        $result = $check->remove((int) ($_POST['upload'] ?? 0), $eventId);
        $_SESSION[$result['ok'] ? 'provider_success' : 'provider_error'] = $result['message'];
        header('Location: ' . $self);
        exit;
    }

    if (in_array($action, ['use', 'skip', 'match', 'skip_all'], true)) {
        $post = (int) ($_POST['upload'] ?? 0);
        if ($check->find($post, $eventId) !== null) {
            if ($action === 'skip_all') {
                $_SESSION['provider_success'] = $check->skipAll($post) . ' number(s) left out.';
            } else {
                $ref    = (string) ($_POST['ref'] ?? '');
                $result = $action === 'match'
                    ? $check->resolveTo($post, $eventId, $ref, (string) ($_POST['reg_no'] ?? ''))
                    : $check->resolve($post, $eventId, $ref, $action);
                $_SESSION[$result['ok'] ? 'provider_success' : 'provider_error'] = $result['message'];
            }
        }
        header('Location: ' . $self . '&upload=' . $post . '#unmatched');
        exit;
    }

    if (in_array($action, ['pms_check', 'pms_register_all'], true)) {
        header('Content-Type: application/json');
        $post = (int) ($_POST['upload'] ?? 0);
        if ($check->find($post, $eventId) === null) {
            echo json_encode(['left' => 0, 'message' => 'That check no longer exists.']);
            exit;
        }

        $pmsCheck = new ProviderPmsCheck();
        if ($action === 'pms_check') {
            $step = $pmsCheck->check($post, $eventId);
            if ($step['unavailable']) {
                $_SESSION['provider_error'] = 'PMS did not answer for some numbers. Check again in a moment.';
            }
            echo json_encode(['left' => $step['unavailable'] ? 0 : $step['left'], 'message' => '']);
        } else {
            $step = $pmsCheck->registerBatch($post, $event, (int) $user['id'], \VetBoard\PmsAutofill::clientIp());
            $tally = empty($_POST['first']) ? ($_SESSION['provider_register'] ?? ['done' => 0, 'failed' => 0]) : ['done' => 0, 'failed' => 0];
            $tally['done']   += $step['done'];
            $tally['failed'] += $step['failed'];
            if ($step['left'] === 0) {
                $_SESSION['provider_success'] = $tally['done'] . ' registered and matched.' . ($tally['failed'] > 0 ? ' ' . $tally['failed'] . ' need a look: PMS holds no ID, email or phone for them, or the ID differs.' : '');
                unset($_SESSION['provider_register']);
            } else {
                $_SESSION['provider_register'] = $tally;
            }
            echo json_encode(['left' => $step['left'], 'message' => '']);
        }
        exit;
    }

    if ($action === 'pms_register' || $action === 'skip_missing') {
        $post = (int) ($_POST['upload'] ?? 0);
        if ($check->find($post, $eventId) !== null) {
            if ($action === 'skip_missing') {
                $_SESSION['provider_success'] = (new ProviderPmsCheck())->skipNotInPms($post) . ' number(s) not in PMS left out.';
            } else {
                $result = (new ProviderPmsCheck())->registerFound($post, $event, (string) ($_POST['ref'] ?? ''), (int) $user['id'], \VetBoard\PmsAutofill::clientIp());
                $_SESSION[$result['ok'] ? 'provider_success' : 'provider_error'] = $result['message'];
            }
        }
        header('Location: ' . $self . '&upload=' . $post . '#unmatched');
        exit;
    }

    if ($action === 'choose') {
        $post = (int) ($_POST['upload'] ?? 0);
        if ($check->find($post, $eventId) !== null && preg_match('/^[A-Za-z0-9]{1,12}$/', (string) ($_POST['reg_no'] ?? '')) === 1) {
            $check->chooseFigure($post, (string) $_POST['reg_no'], (int) ($_POST['day'] ?? 0), (float) ($_POST['points'] ?? 0));
        }
        header('Location: ' . $self . '&upload=' . $post . '#figures');
        exit;
    }

    if ($action === 'release') {
        $post = (int) ($_POST['upload'] ?? 0);
        $regs = [];
        foreach ((array) ($_POST['keys'] ?? []) as $k) {
            if (is_string($k) && preg_match('/^([A-Za-z0-9]{1,12})\|\d{4}-\d{2}-\d{2}$/', $k, $m) === 1) {
                $regs[] = $m[1];
            }
        }
        try {
            if ($regs === []) {
                throw new ProviderSheetException('Tick at least one person to release.');
            }
            $count = $clearance->release($eventId, $regs, (int) $user['id'], trim((string) ($_POST['note'] ?? '')));
            $_SESSION['provider_success'] = $count . ' released to PMS with their points as they are.';
        } catch (ProviderSheetException | \InvalidArgumentException $e) {
            $_SESSION['provider_error'] = $e->getMessage();
        }
        header('Location: ' . $self . '&upload=' . $post . '#absent');
        exit;
    }

    if ($action === 'apply') {
        $post = (int) ($_POST['upload'] ?? 0);
        if ($check->find($post, $eventId) !== null) {
            $keys = array_values(array_filter((array) ($_POST['keys'] ?? []), static fn($k): bool => is_string($k) && preg_match('/^[A-Za-z0-9]{1,12}\|\d{4}-\d{2}-\d{2}$/', $k) === 1));
            if ($keys === []) {
                $_SESSION['provider_error'] = 'Tick at least one change to apply.';
            } else {
                try {
                    $done = (new ProviderApply())->apply($post, $event, array_slice($keys, 0, 5000), (int) $user['id']);
                    $_SESSION['provider_success'] = trim(
                        $done['added'] . ' added, ' . $done['reduced'] . ' reduced'
                        . ($done['unchanged'] + $done['refused'] > 0 ? ', ' . ($done['unchanged'] + $done['refused']) . ' left as they were' : '') . '.'
                        . ($done['sent_to_pms'] > 0 ? ' ' . $done['sent_to_pms'] . ' of these were already sent to PMS and are listed there for correction.' : '')
                        . ($done['cleared'] ? ' Points can now go to PMS, apart from anyone left suspended.' : ' Deal with the numbers not matched to release virtual points.')
                    );
                } catch (\Throwable $e) {
                    $_SESSION['provider_error'] = 'A system error occurred. Nothing was changed.';
                }
            }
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
                $left = count($check->unmatched($post, $eventId));
                (new ProviderApply())->complete($post, $event, (int) $user['id'], $left > 0 ? $left . ' number(s) from the sheet left without points' : '');
                $_SESSION['provider_success'] = 'Check completed. Points can now go to PMS, apart from anyone left suspended.';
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

$export = (string) ($_GET['export'] ?? '');
if (in_array($export, ['unmatched', 'applied'], true) && $uploadId > 0 && $check->find($uploadId, $eventId) !== null) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="provider-' . $export . '-' . $uploadId . '.csv"');
    $out = fopen('php://output', 'w');
    if ($export === 'unmatched') {
        fputcsv($out, ['Number in sheet', 'Rows', 'Closest registered', 'Name']);
        foreach ($check->unmatched($uploadId, $eventId) as $u) {
            fputcsv($out, [CsvCell::safe($u['ref']), $u['rows'], CsvCell::safe((string) $u['suggestion']), CsvCell::safe((string) $u['suggestion_name'])]);
        }
    } else {
        fputcsv($out, ['Reg No', 'Name', 'Day', 'Change', 'Reason']);
        foreach ($check->adjustments($uploadId) as $a) {
            fputcsv($out, [CsvCell::safe($a['reg_no']), CsvCell::safe($a['name']), $a['day'], $a['points'], CsvCell::safe($a['reason'])]);
        }
    }
    fclose($out);
    exit;
}
$success = $_SESSION['provider_success'] ?? null;
$error   = $_SESSION['provider_error'] ?? null;
unset($_SESSION['provider_success'], $_SESSION['provider_error']);

$upload = $uploadId > 0 ? $check->find($uploadId, $eventId) : null;

if ($upload) {
    $check->rematch($uploadId, $eventId);
    $suspension = $clearance->suspended($eventId);
    $comparison = $check->compare($uploadId, $event);
    $unmatched  = $check->unmatched($uploadId, $eventId);
    $applied    = $check->adjustments($uploadId);
    $inPms      = $check->sentToPms($eventId);
    $names      = $check->names(array_merge(array_column($comparison['rows'], 'reg_no'), array_column($comparison['not_in_sheet'], 'reg_no')));
    $byName     = static function (array $x, array $y) use ($names): int {
        return [$names[$x['reg_no']] ?? '', $x['reg_no'], $x['date']] <=> [$names[$y['reg_no']] ?? '', $y['reg_no'], $y['date']];
    };
    $diffRows = $comparison['rows'];
    $absent   = $comparison['not_in_sheet'];
    usort($diffRows, $byName);
    usort($absent, $byName);
    $signed = static fn(float $v): string => ($v > 0 ? '+' : '-') . \VetBoard\Points::format(abs($v));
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
        <span class="pc-ok">Points can go to PMS</span>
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
                        <td class="pc-row-actions">
                            <a href="<?= $h($self . '&upload=' . (int) $r['id']) ?>">Open</a>
                            <?php if (empty($r['in_use'])): ?>
                            <form method="post" action="<?= $h($self) ?>" class="pc-inline">
                                <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
                                <input type="hidden" name="upload" value="<?= (int) $r['id'] ?>">
                                <button name="action" value="remove" class="pc-link-btn" data-confirm="Remove this uploaded file? Nothing was applied from it.">Remove</button>
                            </form>
                            <?php else: ?><span class="pc-muted" title="Points were applied from this check">In use</span><?php endif; ?>
                        </td>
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
            <div><b><?= count($absent) ?></b><span>not in sheet</span></div>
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
    <?php
        $pmsPending = count(array_filter($unmatched, static fn(array $u): bool => $u['pms_status'] === null));
        $pmsFound   = count(array_filter($unmatched, static fn(array $u): bool => $u['pms_status'] === 'found'));
        $pmsMissing = count(array_filter($unmatched, static fn(array $u): bool => $u['pms_status'] === 'not_found'));
        $pmsLabel   = ['not_found' => 'Not in PMS', 'ambiguous' => 'More than one in PMS'];
    ?>
    <section class="sf-card" id="unmatched" data-pc-ajax="<?= $h($self) ?>" data-csrf="<?= $h(Auth::csrfToken()) ?>" data-upload="<?= (int) $uploadId ?>">
        <div class="sf-card-h">
            <h2>Not matched (<?= count($unmatched) ?>)</h2>
            <div class="pc-tools">
                <?php if ($pmsPending > 0): ?><button type="button" class="btn btn-primary btn-sm" data-pc-run="pms_check">Check <?= $pmsPending ?> in PMS</button><?php endif; ?>
                <?php if ($pmsFound > 0): ?><button type="button" class="btn btn-primary btn-sm" data-pc-run="pms_register_all" data-pc-confirm="Register the <?= $pmsFound ?> people PMS found for this event?">Register <?= $pmsFound ?> found</button><?php endif; ?>
                <a class="btn btn-ghost btn-sm" href="<?= $h($self . '&upload=' . $uploadId . '&export=unmatched') ?>">Download list</a>
                <form method="POST" action="<?= $h($self) ?>" class="pc-inline">
                    <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
                    <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
                    <?php if ($pmsMissing > 0): ?><button name="action" value="skip_missing" class="btn btn-ghost btn-sm" data-confirm="Leave out the <?= $pmsMissing ?> numbers PMS does not hold?">Skip <?= $pmsMissing ?> not in PMS</button><?php endif; ?>
                    <button name="action" value="skip_all" class="btn btn-ghost btn-sm" data-confirm="Leave out all <?= count($unmatched) ?> numbers?">Skip all</button>
                </form>
            </div>
        </div>
        <p class="pc-muted pc-pad pc-run-msg" data-pc-msg hidden></p>
        <div class="pc-scroll">
            <table class="data-table no-wrap no-cards">
                <thead><tr><th>Sheet says</th><th>PMS</th><th>Match to</th></tr></thead>
                <tbody>
                <?php foreach ($unmatched as $u): ?>
                    <tr>
                        <td><?= $h($u['ref']) ?></td>
                        <td>
                            <?php if ($u['pms_status'] === 'found' || $u['pms_status'] === 'review'): ?>
                                <?= $h($u['pms_name']) ?> <span class="pc-muted pc-mono"><?= $h($u['pms_reg_no']) ?></span>
                                <?php if ($u['pms_note']): ?><div class="pc-muted"><?= $h($u['pms_note']) ?></div><?php endif; ?>
                            <?php elseif ($u['pms_status'] !== null): ?>
                                <span class="pc-tag"><?= $h($pmsLabel[$u['pms_status']] ?? '') ?></span>
                            <?php else: ?><span class="pc-muted">Not checked</span><?php endif; ?>
                            <?php if ($u['suggestion']): ?><div class="pc-muted">Registered: <?= $h($u['suggestion']) ?><?= $u['suggestion_name'] ? ' &middot; ' . $h($u['suggestion_name']) : '' ?></div><?php endif; ?>
                        </td>
                        <td>
                            <form method="POST" action="<?= $h($self) ?>" class="pc-inline">
                                <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
                                <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
                                <input type="hidden" name="ref" value="<?= $h($u['ref']) ?>">
                                <?php if ($u['pms_status'] === 'found'): ?><button name="action" value="pms_register" class="btn btn-primary btn-sm">Register</button><?php endif; ?>
                                <?php if ($u['pms_status'] === 'review' && $u['pms_reg_no']): ?><a class="btn btn-primary btn-sm" href="<?= $h('/events/register_for.php?token=' . urlencode($token) . '&reg_no=' . urlencode((string) $u['pms_reg_no']) . '&name=' . urlencode((string) $u['pms_name']) . '&upload=' . (int) $uploadId) ?>">Add details</a><?php endif; ?>
                                <?php if ($u['suggestion']): ?><button name="action" value="use" class="btn btn-ghost btn-sm">Use</button><?php endif; ?>
                                <input type="text" name="reg_no" class="pc-reg" placeholder="Reg no" maxlength="12" aria-label="Registration number for <?= $h($u['ref']) ?>">
                                <button name="action" value="match" class="btn btn-ghost btn-sm">Match</button>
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

    <?php if ($diffRows): ?>
    <form method="POST" action="<?= $h($self) ?>" id="pc-apply" data-pc>
        <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
        <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">

        <?php if ($diffRows): ?>
        <section class="sf-card">
            <div class="sf-card-h">
                <h2>Differences (<?= count($diffRows) ?>)</h2>
                <div class="pc-tools">
                    <button type="button" class="pc-chip on" data-pc-filter="all">All</button>
                    <button type="button" class="pc-chip" data-pc-filter="add">Add <?= $comparison['add'] ?></button>
                    <button type="button" class="pc-chip" data-pc-filter="reduce">Reduce <?= $comparison['reduce'] ?></button>
                    <input type="search" class="pc-search" placeholder="Search" aria-label="Search differences" data-pc-search>
                </div>
            </div>
            <div class="pc-scroll">
                <table class="data-table no-wrap no-cards">
                    <thead><tr>
                        <th class="pc-tick"><input type="checkbox" checked data-pc-all="diff" aria-label="Tick all shown"></th>
                        <th>Person</th><th>Day</th><th class="pc-n">System</th><th class="pc-n">Sheet</th><th class="pc-n">Change</th><th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($diffRows as $r): ?>
                        <?php $who = $names[$r['reg_no']] ?? ''; ?>
                        <tr data-kind="<?= $h($r['kind']) ?>" data-text="<?= $h(mb_strtolower($who . ' ' . $r['reg_no'])) ?>">
                            <td class="pc-tick"><input type="checkbox" name="keys[]" value="<?= $h($r['reg_no'] . '|' . $r['date']) ?>" checked data-pc-row="diff" aria-label="Apply for <?= $h($r['reg_no']) ?>"></td>
                            <td><?= $h($who) ?> <span class="pc-muted pc-mono"><?= $h($r['reg_no']) ?></span></td>
                            <td>Day <?= (int) $r['day_no'] ?> <span class="pc-muted"><?= $h(date('d M', strtotime($r['date']))) ?></span></td>
                            <td class="pc-n"><?= \VetBoard\Points::format($r['system']) ?></td>
                            <td class="pc-n"><?= \VetBoard\Points::format($r['file']) ?></td>
                            <td class="pc-n <?= $r['kind'] === 'add' ? 'pc-up' : 'pc-down' ?>"><?= $h($signed($r['change'])) ?></td>
                            <td>
                                <?php if ($r['system'] == 0): ?><span class="pc-tag">No points yet</span><?php endif; ?>
                                <?php if (isset($inPms[$r['reg_no']])): ?><span class="pc-tag pc-tag-warn">Sent to PMS</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>


        <div class="pc-bar">
            <span class="pc-muted" data-pc-count>0 selected</span>
            <button name="action" value="apply" class="btn btn-primary" data-confirm="Apply the ticked changes to the points?">Apply selected</button>
        </div>
    </form>
    <?php endif; ?>

    <?php if ($comparison['conflicts']): ?>
    <section class="sf-card" id="figures">
        <div class="sf-card-h"><h2>Two figures in the sheet (<?= count($comparison['conflicts']) ?>)</h2><span class="pc-muted">Choose the one to use</span></div>
        <div class="pc-scroll">
            <table class="data-table no-wrap no-cards">
                <thead><tr><th>Person</th><th>Day</th><th>Use</th></tr></thead>
                <tbody>
                <?php foreach ($comparison['conflicts'] as $c): ?>
                    <tr>
                        <td><?= $h($names[$c['reg_no']] ?? '') ?> <span class="pc-muted pc-mono"><?= $h($c['reg_no']) ?></span></td>
                        <td>Day <?= (int) $c['day_no'] ?></td>
                        <td>
                            <form method="POST" action="<?= $h($self) ?>" class="pc-inline">
                                <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
                                <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
                                <input type="hidden" name="reg_no" value="<?= $h($c['reg_no']) ?>">
                                <input type="hidden" name="day" value="<?= (int) $c['day_no'] ?>">
                                <button name="points" value="<?= $h(number_format($c['low'], 1, '.', '')) ?>" class="btn btn-ghost btn-sm"><?= \VetBoard\Points::format($c['low']) ?></button>
                                <button name="points" value="<?= $h(number_format($c['high'], 1, '.', '')) ?>" class="btn btn-ghost btn-sm"><?= \VetBoard\Points::format($c['high']) ?></button>
                                <input type="hidden" name="action" value="choose">
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <?php if ($absent): ?>
    <form method="POST" action="<?= $h($self) ?>" id="absent" data-pc>
        <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
        <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
        <section class="sf-card">
            <div class="sf-card-h">
                <h2>Not in the sheet (<?= count($absent) ?>)</h2>
                <span class="pc-muted"><?= $cleared ? 'Suspended from PMS until you decide' : 'They will stay suspended after the check' ?></span>
            </div>
            <div class="pc-scroll">
                <table class="data-table no-wrap no-cards">
                    <thead><tr>
                        <th class="pc-tick"><input type="checkbox" data-pc-all="absent" aria-label="Tick all"></th>
                        <th>Person</th><th>Day</th><th class="pc-n">System</th><th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($absent as $r): ?>
                        <?php $state = $suspension[$r['reg_no']] ?? null; ?>
                        <tr>
                            <td class="pc-tick"><?php if ($state !== 'released'): ?><input type="checkbox" name="keys[]" value="<?= $h($r['reg_no'] . '|' . $r['date']) ?>" data-pc-row="absent" aria-label="Choose <?= $h($r['reg_no']) ?>"><?php endif; ?></td>
                            <td><?= $h($names[$r['reg_no']] ?? '') ?> <span class="pc-muted pc-mono"><?= $h($r['reg_no']) ?></span></td>
                            <td><?= $h(date('d M', strtotime($r['date']))) ?></td>
                            <td class="pc-n"><?= \VetBoard\Points::format($r['system']) ?></td>
                            <td>
                                <?php if ($state === 'suspended'): ?><span class="pc-tag pc-tag-warn">Suspended</span><?php endif; ?>
                                <?php if ($state === 'released'): ?><span class="pc-tag">Released</span><?php endif; ?>
                                <?php if (isset($inPms[$r['reg_no']])): ?><span class="pc-tag pc-tag-warn">Sent to PMS</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <div class="pc-bar">
            <span class="pc-muted" data-pc-count>0 selected</span>
            <div class="pc-tools">
                <?php if ($cleared): ?>
                    <input type="text" name="note" class="pc-search" maxlength="300" placeholder="Reason to release" aria-label="Reason to release">
                    <button name="action" value="release" class="btn btn-ghost" data-confirm="Release the ticked people to PMS with their points as they are?">Release, keep points</button>
                <?php endif; ?>
                <button name="action" value="apply" class="btn btn-primary" data-confirm="Take the ticked days to 0?">Take to 0</button>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <?php if (!$diffRows && !$absent && !$comparison['conflicts'] && !$unmatched): ?>
    <section class="sf-card pc-pad"><span class="pc-ok">Nothing to change. The system agrees with the sheet.</span></section>
    <?php endif; ?>

    <?php if ($applied): ?>
    <section class="sf-card">
        <div class="sf-card-h">
            <h2>Applied from this sheet (<?= count($applied) ?>)</h2>
            <a class="btn btn-ghost btn-sm" href="<?= $h($self . '&upload=' . $uploadId . '&export=applied') ?>">Download report</a>
        </div>
        <div class="pc-scroll">
            <table class="data-table no-wrap no-cards">
                <thead><tr><th>Person</th><th>Day</th><th class="pc-n">Change</th></tr></thead>
                <tbody>
                <?php foreach ($applied as $a): ?>
                    <tr>
                        <td><?= $h($a['name']) ?> <span class="pc-muted pc-mono"><?= $h($a['reg_no']) ?></span></td>
                        <td><?= $h(date('d M', strtotime($a['day']))) ?></td>
                        <td class="pc-n <?= $a['points'] > 0 ? 'pc-up' : 'pc-down' ?>"><?= $h($signed($a['points'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <div class="pc-foot">
        <?php if ($cleared): ?>
            <a href="/events/pms_points.php?token=<?= $h(urlencode($token)) ?>" class="btn btn-primary">Continue to PMS Points</a>
        <?php else: ?>
            <form method="POST" action="<?= $h($self) ?>" class="pc-inline">
                <input type="hidden" name="csrf_token" value="<?= $h(Auth::csrfToken()) ?>">
                <input type="hidden" name="upload" value="<?= (int) $uploadId ?>">
                <button name="action" value="clear" class="btn btn-primary" data-confirm="<?= $unmatched ? $h(count($unmatched) . ' number(s) from the sheet will get no points. ') : '' ?>Mark this check complete and let points go to PMS?">Mark check complete</button>
            </form>
        <?php endif; ?>
        <a href="<?= $h($self) ?>" class="btn btn-ghost">Upload a different sheet</a>
    </div>
<?php endif; ?>
</div>
</div>
<script src="/assets/js/provider-check.js?v=<?= \VetBoard\Assets::version('/assets/js/provider-check.js') ?>" defer></script>
</body>
</html>
