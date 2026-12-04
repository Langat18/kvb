<?php
/** @var array $event */
/** @var array $user */
/** @var int $flaggedTotal */

use VetBoard\Auth;

$token     = urlencode((string) $event['view_token']);
$canEdit   = Auth::can('manage_events') || (int) $user['id'] === (int) ($event['created_by'] ?? 0);
$hasVirtual = in_array((string) ($event['event_mode'] ?? ''), ['virtual', 'hybrid'], true);

$menus = [
    'Event' => [
        $canEdit ? ['Edit Event', '/events/edit.php?token=' . $token, false] : null,
        ['Add to Calendar', '/events/calendar.php?token=' . urlencode((string) $event['token']), false],
    ],
    'People' => [
        ['Nominal Roll', '/events/nominal_roll.php?token=' . $token, true],
        Auth::can('record_manual_attendance') ? ['Register a Person', '/events/register_for.php?token=' . $token, false] : null,
        Auth::can('record_manual_attendance') ? ['Record Manual Attendance', '/events/attend_manual.php?token=' . $token, false] : null,
    ],
    'Attendance' => [
        ['Attendance Register', '/events/print.php?token=' . $token, true],
        ['Points by Session', '/events/points_by_session.php?token=' . $token, true],
    ],
    'Points' => [
        $hasVirtual && Auth::can('verify_provider_points') ? ['1. Provider Check', '/events/provider_check.php?token=' . $token, false] : null,
        Auth::can('manage_events') || Auth::can('send_pms_points')
            ? [($hasVirtual ? '2. ' : '') . 'PMS Points', '/events/pms_points.php?token=' . $token, false]
            : null,
    ],
];
?>
<div class="action-row">
    <?php foreach ($menus as $label => $items): ?>
        <?php $items = array_values(array_filter($items)); ?>
        <?php if ($items === []): continue; endif; ?>
        <div class="act-menu">
            <button type="button" class="btn btn-ghost act-trigger" data-menu aria-haspopup="menu" aria-expanded="false"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></button>
            <div class="act-list" role="menu" hidden>
                <?php foreach ($items as [$text, $href, $newTab]): ?>
                    <a role="menuitem" href="<?= htmlspecialchars($href, ENT_QUOTES, 'UTF-8') ?>"<?= $newTab ? ' target="_blank" rel="noopener"' : '' ?>><?= htmlspecialchars($text, ENT_QUOTES, 'UTF-8') ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($flaggedTotal > 0 && Auth::can('review_flagged_attendance')): ?>
        <a href="/events/flagged.php?token=<?= $token ?>" class="btn btn-danger">Review Flagged (<?= (int) $flaggedTotal ?>)</a>
    <?php endif; ?>
</div>
