<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';

use VetBoard\Auth;
use VetBoard\Event;
use VetBoard\PmsRetraction;

Auth::startSession();
Auth::requireLogin();

if (!Auth::can('send_pms_points')) {
    http_response_code(403);
    \VetBoard\ErrorPage::stop('Access denied.');
}

$event = empty($_GET['token']) ? null : (new Event())->findByViewToken(trim((string) $_GET['token']));
if (!$event) {
    $_SESSION['error'] = 'Event not found.';
    header('Location: /events/index.php');
    exit;
}

$eventId   = (int) $event['id'];
$viewToken = urlencode((string) $event['view_token']);
$self      = '/events/pms_retract.php?token=' . $viewToken;
$back      = '/events/pms_points.php?token=' . $viewToken;
$retract   = new PmsRetraction();
$h         = static fn($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::validateCsrf((string) ($_POST['csrf_token'] ?? ''))) {
        $_SESSION['pp_flash'] = ['warn', 'The page expired. Please try again.'];
        header('Location: ' . $self);
        exit;
    }

    $act     = (string) ($_POST['action'] ?? '');
    $staffId = (int) ($_SESSION['user_id'] ?? 0) ?: null;

    if ($act === 'retract_step') {
        header('Content-Type: application/json');
        $ids = array_filter((array) ($_POST['ids'] ?? []), 'is_scalar');
        try {
            if (empty($_POST['confirm'])) {
                throw new \InvalidArgumentException('Tick the confirmation box first.');
            }
            $out = $retract->retract($eventId, array_map('intval', $ids), (string) ($_POST['reason'] ?? ''), $staffId, (string) $event['end_date'], (string) $event['title'], trim((string) ($event['provider_name'] ?? '')));
        } catch (\InvalidArgumentException $e) {
            echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
            exit;
        } catch (\Throwable $e) {
            error_log('PMS retraction failed: ' . $e->getMessage());
            echo json_encode(['ok' => false, 'message' => 'A system error occurred. Check the list before trying again.']);
            exit;
        }
        echo json_encode(['ok' => true] + $out);
        exit;
    }

    if ($act === 'release') {
        $_SESSION['pp_flash'] = ['ok', $retract->releaseUncertain($eventId) . ' record(s) released for retry.'];
    } elseif ($act === 'resend') {
        $n = $retract->allowResend($eventId, array_map('intval', array_filter((array) ($_POST['ids'] ?? []), 'is_scalar')));
        $_SESSION['pp_flash'] = $n > 0 ? ['ok', $n . ' person(s) can be sent to PMS again from the PMS Points page.'] : ['warn', 'Nothing was selected.'];
    }
    header('Location: ' . $self);
    exit;
}

$flash = $_SESSION['pp_flash'] ?? null;
unset($_SESSION['pp_flash']);
if ($flash === null && isset($_GET['r'])) {
    $flash = [((int) ($_GET['f'] ?? 0) + (int) ($_GET['u'] ?? 0)) > 0 ? 'warn' : 'ok',
        (int) $_GET['r'] . ' retracted from PMS' . ((int) ($_GET['f'] ?? 0) ? ', ' . (int) $_GET['f'] . ' not accepted' : '') . ((int) ($_GET['u'] ?? 0) ? ', ' . (int) $_GET['u'] . ' outcome unclear' : '') . '.'];
}

$items   = $retract->retractable($eventId);
$history = $retract->history($eventId);
$unclear = $retract->unclear($eventId);
$one     = trim((string) ($_GET['reg_no'] ?? ''));
$all     = !empty($_GET['all']);
$fmt     = static fn($v): string => number_format((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 1);
$title   = (string) $event['title'];
$csrf    = Auth::csrfToken();

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/index.php'],
    ['label' => 'Events', 'url' => '/events/index.php'],
    ['label' => $title, 'url' => '/events/view.php?token=' . $viewToken],
    ['label' => 'PMS Points', 'url' => $back],
    ['label' => 'Retract points', 'url' => null],
];

$user = Auth::user();
require __DIR__ . '/../templates/sidebar_data.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Retract points - <?= $h($title) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.css?v=<?= \VetBoard\Assets::version('/assets/css/style.css') ?>">
<?php require __DIR__ . '/../templates/pms_points_styles.php'; ?>
</head>
<body class="has-app-sidebar">
<?php require __DIR__ . '/../templates/nav.php'; ?>
<div class="page-with-sidebar">
<div class="pp">

    <div class="pp-head">
        <div>
            <h1>Retract points</h1>
            <p class="pp-sub"><b><?= $h($title) ?></b> &middot; <span class="pp-mono"><?= $h((string) ($event['event_code'] ?? '')) ?></span></p>
        </div>
        <a href="<?= $h($back) ?>" class="pp-btn">Back to PMS Points</a>
    </div>

    <?php if ($flash): ?><div class="pp-flash <?= $h($flash[0]) ?>" role="status"><?= $h($flash[1]) ?></div><?php endif; ?>

    <?php if ($unclear > 0): ?>
    <section class="pp-flash warn">
        <b><?= $unclear ?> reversal(s) have an unclear outcome.</b> Check those people in PMS before releasing them for another try.
        <form method="post" style="display:inline"><input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="release">
            <button class="pp-btn" data-confirm="Only do this after checking in PMS that these were not taken back. Continue?">Release for retry</button></form>
    </section>
    <?php endif; ?>

    <section class="pp-card" aria-label="Points to retract">
        <?php if (!$items): ?>
        <div class="pp-empty">No points sent to PMS for this event can be retracted.</div>
        <?php else: ?>
        <form id="pr-form" data-url="<?= $h($self) ?>" data-csrf="<?= $h($csrf) ?>" data-next="<?= $h($self) ?>">
            <div class="pp-bar-t">
                <label class="pp-confirm"><input type="checkbox" id="pr-all"<?= $all ? ' checked' : '' ?>> <span>Select all <?= count($items) ?></span></label>
                <div class="pp-find">
                    <input type="search" id="pr-find" class="pp-search" placeholder="Search name or reg no" aria-label="Search" autocomplete="off">
                    <span class="pp-note" id="pr-count"></span>
                </div>
            </div>
            <div class="pp-scroll">
            <table class="pp-table">
                <thead><tr><th class="pp-check"></th><th>Reg No</th><th>Name</th><th class="n">Points</th><th class="n">Hours</th></tr></thead>
                <tbody id="pr-body">
                <?php foreach ($items as $it): ?>
                <tr data-find="<?= $h(mb_strtolower($it['reg_no'] . ' ' . ($it['name'] ?? ''))) ?>">
                    <td class="pp-check"><input type="checkbox" class="pr-pick" value="<?= (int) $it['id'] ?>" aria-label="Retract <?= $h($it['reg_no']) ?>"<?= ($all || ($one !== '' && strcasecmp($one, (string) $it['reg_no']) === 0)) ? ' checked' : '' ?>></td>
                    <td class="pp-mono"><?= $h($it['reg_no']) ?></td>
                    <td><?= $h($it['name'] ?? '') ?></td>
                    <td class="n"><b><?= $h($fmt($it['cpd_points'])) ?></b></td>
                    <td class="n"><?= $h($fmt($it['cpd_hours'])) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <div class="pp-form">
                <label class="pp-lab" for="pr-reason">Reason</label>
                <textarea id="pr-reason" maxlength="300" required></textarea>
                <label class="pp-confirm"><input type="checkbox" id="pr-confirm"> <span>I have checked the list. Take these points back from PMS.</span></label>
                <div class="actions" style="display:flex;gap:.75rem;align-items:center">
                    <button type="submit" class="pp-btn danger" id="pr-go">Retract from PMS</button>
                    <span class="pp-note" id="pr-msg"></span>
                </div>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <?php if ($history): ?>
    <section class="pp-card" aria-label="Already retracted">
        <div class="pp-bar-t"><b>Retracted</b><span class="pp-note"><?= count($history) ?> person(s)</span></div>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="resend">
            <div class="pp-scroll">
            <table class="pp-table">
                <thead><tr><th class="pp-check"></th><th>Reg No</th><th>Name</th><th class="n">Points</th><th>Reason</th><th>By</th></tr></thead>
                <tbody>
                <?php foreach ($history as $r): ?>
                <tr>
                    <td class="pp-check"><?php if ($r['can_resend']): ?><input type="checkbox" name="ids[]" value="<?= (int) $r['send_id'] ?>" aria-label="Allow sending again for <?= $h($r['reg_no']) ?>"><?php endif; ?></td>
                    <td class="pp-mono"><?= $h($r['reg_no']) ?></td>
                    <td><?= $h($r['name'] ?? '') ?></td>
                    <td class="n"><b>-<?= $h($fmt($r['cpd_points'])) ?></b></td>
                    <td><?= $h($r['reason']) ?></td>
                    <td><?= $h(($r['staff_name'] ?? '') . ' ' . date('d M', strtotime((string) $r['updated_at']))) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <div class="pp-form"><div><button class="pp-btn" data-confirm="Let the ticked people be sent to PMS again?">Allow sending again</button> <span class="pp-note">Only if the points are to be sent to PMS once more.</span></div></div>
        </form>
    </section>
    <?php endif; ?>

</div>
</div>
<script src="/assets/js/ui-actions.js?v=<?= \VetBoard\Assets::version('/assets/js/ui-actions.js') ?>" defer></script>
<script src="/assets/js/pms-retract.js?v=<?= \VetBoard\Assets::version('/assets/js/pms-retract.js') ?>" defer></script>
</body>
</html>
