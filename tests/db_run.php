<?php
// Checks that need a real PostgreSQL database with the schema loaded.
//   TEST_DB_DSN='pgsql:host=localhost;port=5432;dbname=cpd_test' TEST_DB_USER=... TEST_DB_PASS=... php tests/db_run.php
// Everything runs inside one transaction that is rolled back at the end, so nothing is left behind.
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use VetBoard\Database;
use VetBoard\PmsSentReview;
use VetBoard\ProviderCheck;
use VetBoard\PointsReduction;
use VetBoard\PmsPointsSender;
use VetBoard\Registration;

ini_set('error_log', '/dev/null');
date_default_timezone_set('Africa/Nairobi');

$dsn = getenv('TEST_DB_DSN');
if (!$dsn) {
    fwrite(STDERR, "Set TEST_DB_DSN (and TEST_DB_USER, TEST_DB_PASS) to run the database checks.\n");
    exit(2);
}

// The app reads its connection from the environment; point it at the test database.
preg_match('/host=([^;]+)/', $dsn, $h);
preg_match('/port=([^;]+)/', $dsn, $p);
preg_match('/dbname=([^;]+)/', $dsn, $d);
$_ENV['DB_HOST']     = $h[1] ?? 'localhost';
$_ENV['DB_PORT']     = $p[1] ?? '5432';
$_ENV['DB_NAME']     = $d[1] ?? '';
$_ENV['DB_USER']     = getenv('TEST_DB_USER') ?: '';
$_ENV['DB_PASSWORD'] = getenv('TEST_DB_PASS') ?: '';

$pdo  = Database::getInstance()->getPdo();
$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) { $fail++; }
};

/** Runs $fn and returns the SQLSTATE of the database error it caused, or null when it caused none. */
$sqlstate = static function (callable $fn) use ($pdo): ?string {
    $pdo->exec('SAVEPOINT t');
    try {
        $fn();
        $pdo->exec('RELEASE SAVEPOINT t');

        return null;
    } catch (PDOException $e) {
        $pdo->exec('ROLLBACK TO SAVEPOINT t');

        return (string) $e->getCode();
    }
};

$uid   = static fn(): string => bin2hex(random_bytes(6));
$one   = static function (string $sql, array $args = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);

    return $st->fetchColumn();
};
$person = static function (string $reg, string $name = 'Test Person') use ($pdo, $uid): void {
    $pdo->prepare('INSERT INTO participants (reg_no, name, id_number, email) VALUES (?, ?, ?, ?)')
        ->execute([$reg, $name, '1234' . random_int(1000, 9999), $uid() . '@example.test']);
};
$event = static function () use ($one, $uid): int {
    return (int) $one(
        "INSERT INTO events (title, start_date, end_date, token, view_token) VALUES ('Test event', CURRENT_DATE - 5, CURRENT_DATE + 5, ?, ?) RETURNING id",
        [$uid(), $uid()]
    );
};
$session = static function (int $eventId, string $label, string $points) use ($one): int {
    return (int) $one(
        "INSERT INTO event_sessions (event_id, label, start_time, end_time, points) VALUES (?, ?, '08:00', '17:00', ?) RETURNING id",
        [$eventId, $label, $points]
    );
};
$register = static function (int $eventId, string $reg) use ($one): int {
    return (int) $one("INSERT INTO registrations (event_id, reg_no, signature_image, registered_at) VALUES (?, ?, 'data:image/png;base64,AA', now() - interval '3 days') RETURNING id", [$eventId, $reg]);
};
$signIn = static function (int $registrationId, int $sessionId, string $date) use ($one): int {
    return (int) $one(
        "INSERT INTO attendance (registration_id, session_id, method, attendance_date) VALUES (?, ?, 'onsite', ?) RETURNING id",
        [$registrationId, $sessionId, $date]
    );
};

$award = new ReflectionMethod(Registration::class, 'awardPointsLocked');
$award->setAccessible(true);
$reg = new Registration();
$pay = static function (int $attendanceId, int $registrationId, int $sessionId) use ($award, $reg): void {
    $award->invoke($reg, $attendanceId, $registrationId, $sessionId);
};
$total = static fn(int $eventId, string $regNo): string => number_format((float) $one('SELECT COALESCE(SUM(points), 0) FROM points_ledger WHERE event_id = ? AND reg_no = ?', [$eventId, $regNo]), 1, '.', '');
$rows  = static fn(int $eventId, string $regNo): int => (int) $one('SELECT COUNT(*) FROM points_ledger WHERE event_id = ? AND reg_no = ?', [$eventId, $regNo]);

$pdo->beginTransaction();
try {
    // ---- Points: the daily cap and the rules around it -------------------------------------
    $ev = $event();
    $A  = 'VTC' . random_int(10000, 99999);
    $B  = 'VTC' . random_int(10000, 99999);
    $person($A); $person($B);
    $s1 = $session($ev, 'Morning', '5');
    $s2 = $session($ev, 'Afternoon', '5');
    $s3 = $session($ev, 'Evening', '5');
    $s0 = $session($ev, 'Welcome', '0');
    $ra = $register($ev, $A);
    $rb = $register($ev, $B);
    $day1 = date('Y-m-d');
    $day2 = date('Y-m-d', strtotime('+1 day'));

    $a1 = $signIn($ra, $s1, $day1); $pay($a1, $ra, $s1);
    $check('first session pays its points', $total($ev, $A) === '5.0');

    $pay($a1, $ra, $s1);
    $check('paying the same sign-in again adds nothing', $total($ev, $A) === '5.0' && $rows($ev, $A) === 1);

    $a2 = $signIn($ra, $s2, $day1); $pay($a2, $ra, $s2);
    $check('second session is cut to stay within 8 a day', $total($ev, $A) === '8.0');

    $a3 = $signIn($ra, $s3, $day1); $pay($a3, $ra, $s3);
    $check('a third session the same day pays nothing and writes no row', $total($ev, $A) === '8.0' && $rows($ev, $A) === 2);

    $a0 = $signIn($ra, $s0, $day1); $pay($a0, $ra, $s0);
    $check('a session worth 0 writes no ledger row', $rows($ev, $A) === 2);

    $n1 = $signIn($ra, $s1, $day2); $pay($n1, $ra, $s1);
    $check('the cap starts again the next day', $total($ev, $A) === '13.0');

    $b1 = $signIn($rb, $s1, $day1); $pay($b1, $rb, $s1);
    $check('the cap is per person, not shared', $total($ev, $B) === '5.0');

    $check('the database refuses a second ledger row for one sign-in',
        $sqlstate(static fn() => $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason) VALUES (?, ?, ?, 1, 'dup')")->execute([$a1, $A, $ev])) === '23505');

    // ---- Points split by method ---------------------------------------------------------------
    $PM = 'VTC' . random_int(10000, 99999);
    $person($PM);
    $evP = $event();
    $sP1 = $session($evP, 'On-site one', '2.5');
    $sP2 = $session($evP, 'Virtual one', '3');
    $rP  = $register($evP, $PM);
    $aOn = $signIn($rP, $sP1, $day1);
    $pay($aOn, $rP, $sP1);
    $aVi = (int) $one("INSERT INTO attendance (registration_id, session_id, method, attendance_date) VALUES (?, ?, 'virtual', ?) RETURNING id", [$rP, $sP2, $day1]);
    $pay($aVi, $rP, $sP2);
    $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind, bonus_date, session_id) VALUES (NULL, ?, ?, 1, 'staff', 'manual_award', ?, ?)")->execute([$PM, $evP, $day1, $sP2]);
    (new PointsReduction($pdo))->reduce($evP, $PM, $sP2, $day1, '0.5', 'Left early', null);
    $split = (new \VetBoard\PointsByMethod($pdo))->totals($evP);
    $check('points are split into on-site, virtual and staff entries', $split['onsite'] === 2.5 && $split['virtual'] === 3.0 && $split['staff'] === 0.5);
    $check('the split adds up to what the person holds', $split['total'] === (float) $total($evP, $PM));
    $check('a day with nothing on it shows zero', (new \VetBoard\PointsByMethod($pdo))->totals($evP, '2001-01-01')['total'] === 0.0);

    // ---- Late arrival: one point off for every 45 minutes after the session started ---------
    $LA = 'VTC' . random_int(10000, 99999);
    $person($LA);
    $evL = $event();
    $lateDay1 = '2026-03-10';
    $lateDay2 = '2026-03-11';
    $sessionAt = static fn(string $points, string $start, bool $strict = true) => (int) $one(
        "INSERT INTO event_sessions (event_id, label, start_time, end_time, points, require_late_signin) VALUES (?, 'Late test', ?, '17:00', ?, ?) RETURNING id",
        [$evL, $start, $points, $strict ? 'true' : 'false']
    );
    $registeredAt = static function (string $reg, string $when) use ($pdo, $evL, $one): int {
        $pdo->prepare('DELETE FROM registrations WHERE event_id = ? AND reg_no = ?')->execute([$evL, $reg]);

        return (int) $one(
            "INSERT INTO registrations (event_id, reg_no, signature_image, registered_at) VALUES (?, ?, 'data:image/png;base64,AA', ?::timestamptz) RETURNING id",
            [$evL, $reg, $when . '+03']
        );
    };
    $lateTotal = static function (int $registration, int $session, string $day) use ($signIn, $pay, $LA, $evL, $one): string {
        $att = $signIn($registration, $session, $day);
        $pay($att, $registration, $session);

        return number_format((float) $one('SELECT COALESCE(SUM(points), 0) FROM points_ledger WHERE attendance_id = ?', [$att]), 1);
    };

    $sNine = $sessionAt('3', '09:00');
    $check('44 minutes after the start still pays in full', $lateTotal($registeredAt($LA, "$lateDay1 09:44:00"), $sNine, $lateDay1) === '3.0');
    $check('45 minutes after the start takes one point off', $lateTotal($registeredAt($LA, "$lateDay1 09:45:00"), $sNine, $lateDay1) === '2.0');
    $check('90 minutes after the start takes two points off', $lateTotal($registeredAt($LA, "$lateDay1 10:30:00"), $sNine, $lateDay1) === '1.0');
    $check('135 minutes after the start pays nothing', $lateTotal($registeredAt($LA, "$lateDay1 11:15:00"), $sNine, $lateDay1) === '0.0');
    $check('arriving before the session starts pays in full', $lateTotal($registeredAt($LA, "$lateDay1 08:00:00"), $sNine, $lateDay1) === '3.0');
    $check('a session that starts after the arrival is not reduced', $lateTotal($registeredAt($LA, "$lateDay1 10:50:00"), $sessionAt('3', '11:00'), $lateDay1) === '3.0');
    $check('half points are reduced by whole points and never go below zero', $lateTotal($registeredAt($LA, "$lateDay1 09:45:00"), $sessionAt('1.5', '09:00'), $lateDay1) === '0.5');
    $check('the same arrival costs more on an earlier session', $lateTotal($registeredAt($LA, "$lateDay1 10:50:00"), $sessionAt('3', '09:00'), $lateDay1) === '1.0');
    $check('a session that does not require late sign-in is not reduced', $lateTotal($registeredAt($LA, "$lateDay1 11:15:00"), $sessionAt('3', '09:00', false), $lateDay1) === '3.0');

    $regLate = $registeredAt($LA, "$lateDay1 08:00:00");
    $pdo->prepare("INSERT INTO day_confirmations (registration_id, confirm_date, confirmed_at, method) VALUES (?, ?, ?::timestamptz, 'self')")
        ->execute([$regLate, $lateDay2, "$lateDay2 10:50:00+03"]);
    $check('on the second day the time the day was confirmed is what counts', $lateTotal($regLate, $sNine, $lateDay2) === '1.0');
    $check('the reduction is explained in the ledger',
        str_contains((string) $one("SELECT reason FROM points_ledger WHERE attendance_id = (SELECT MAX(id) FROM attendance WHERE registration_id = ? AND attendance_date = ?)", [$regLate, $lateDay2]), '110 min'));
    $check('registering on the first day does not count against the second day', $lateTotal($registeredAt($LA, "$lateDay1 10:50:00"), $sNine, $lateDay2) === '3.0');

    // ---- Reductions ------------------------------------------------------------------------------
    $RD = 'VTC' . random_int(10000, 99999);
    $person($RD);
    $evR = $event();
    $sR  = $session($evR, 'Reduce me', '3');
    $rR  = $register($evR, $RD);
    $aR  = $signIn($rR, $sR, $day1); $pay($aR, $rR, $sR);
    $moderator = new PointsReduction($pdo);

    $res = $moderator->reduce($evR, $RD, $sR, $day1, '1', 'Left early', null);
    $check('a reduction takes points off the total', $res['ok'] && $total($evR, $RD) === '2.0');
    $check('the reduction is stored as a negative entry with its reason', (float) $one("SELECT points FROM points_ledger WHERE event_id = ? AND reg_no = ? AND kind = 'reduction'", [$evR, $RD]) === -1.0);
    $check('more than is held for that session and day is refused', !$moderator->reduce($evR, $RD, $sR, $day1, '2.5', 'Too much', null)['ok'] && $total($evR, $RD) === '2.0');
    $check('a reduction needs a reason', !$moderator->reduce($evR, $RD, $sR, $day1, '1', 'x', null)['ok']);
    $check('a reduction for a day with no points is refused', !$moderator->reduce($evR, $RD, $sR, $day2, '1', 'Nothing there', null)['ok']);
    $check('the database refuses a reduction entry that adds points',
        $sqlstate(static fn() => $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind, bonus_date, session_id) VALUES (NULL, ?, ?, 1, 'bad', 'reduction', ?, ?)")->execute([$RD, $evR, $day1, $sR])) === '23514');
    $check('nothing is flagged for PMS before anything was sent', $moderator->reduce($evR, $RD, $sR, $day1, '0.5', 'Late', null)['sent_to_pms'] === false && (new PmsSentReview($pdo))->changedAfterSend($evR) === []);

    $pdo->prepare("INSERT INTO pms_points_sends (event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, batch_ref) VALUES (?, ?, 'PMS-R', 'ACT-1', 1.5, 1, 'sent', 'b1')")->execute([$evR, $RD]);
    $check('points still matching what was sent are not flagged', (new PmsSentReview($pdo))->changedAfterSend($evR) === []);
    $after = $moderator->reduce($evR, $RD, $sR, $day1, '0.5', 'Review', null);
    $flagged = (new PmsSentReview($pdo))->changedAfterSend($evR);
    $check('a reduction after sending is flagged for review', $after['ok'] && $after['sent_to_pms'] === true && count($flagged) === 1 && $flagged[0]['reg_no'] === $RD);
    $check('the flag shows what was sent and what is held now', (float) $flagged[0]['sent'] === 1.5 && (float) $flagged[0]['current'] === 1.0);

    // ---- Provider check -------------------------------------------------------------------------
    $PA = 'VTA' . random_int(10000, 99999);   // virtual, short of points
    $PB = 'VTA' . random_int(10000, 99999);   // virtual, too many points
    $PC = 'VTA' . random_int(10000, 99999);   // signed in on-site
    $PD = 'VTA' . random_int(10000, 99999);   // virtual, missing from the sheet
    $PE = 'VTA' . random_int(10000, 99999);   // virtual, matches
    foreach ([$PA, $PB, $PC, $PD, $PE] as $x) { $person($x); }
    $evC = $event();
    $evCRow = ['id' => $evC, 'start_date' => $day1, 'end_date' => $day2, 'event_code' => 'REG/CPD-A/0001/2026'];
    $sC = $session($evC, 'Virtual day', '8');
    $att = static function (string $reg, string $method, string $day, string $points) use ($pdo, $register, $evC, $sC, $one): void {
        $rid = (int) ($one('SELECT id FROM registrations WHERE event_id = ? AND reg_no = ?', [$evC, $reg]) ?: $register($evC, $reg));
        $aid = (int) $one("INSERT INTO attendance (registration_id, session_id, method, attendance_date) VALUES (?, ?, ?::method_t, ?) RETURNING id", [$rid, $sC, $method, $day]);
        $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind) VALUES (?, ?, ?, ?, 'test', 'attendance')")->execute([$aid, $reg, $evC, $points]);
    };
    $att($PA, 'virtual', $day1, '6.5');
    $att($PB, 'virtual', $day1, '8');
    $att($PC, 'onsite', $day1, '8');
    $att($PD, 'virtual', $day1, '8');
    $att($PE, 'virtual', $day1, '8');
    $paddedPE = $PE;
    $parsedC = ['code' => 'REG/CPD-A/0001/2026', 'rejected' => [], 'rows' => [
        ['row' => 2, 'ref' => $PA, 'day' => 1, 'points' => 8.0],
        ['row' => 3, 'ref' => $PB, 'day' => 1, 'points' => 7.0],
        ['row' => 4, 'ref' => $PC, 'day' => 1, 'points' => 5.0],
        ['row' => 5, 'ref' => $PE, 'day' => 1, 'points' => 8.0],
        ['row' => 6, 'ref' => 'VTB' . substr($PA, 3), 'day' => 1, 'points' => 8.0],
        ['row' => 7, 'ref' => 'N/A', 'day' => 1, 'points' => 8.0],
        ['row' => 8, 'ref' => $PA, 'day' => 9, 'points' => 8.0],
    ]];
    $pc = new ProviderCheck($pdo);
    $up = $pc->store($evCRow, null, str_repeat('a', 64), 'sheet.xlsx', $parsedC);
    $cmp = $pc->compare($up, $evCRow);
    $check('a day beyond the event is left out when saving', (int) $one('SELECT row_count FROM provider_uploads WHERE id = ?', [$up]) === 6 && (int) $one('SELECT rejected_count FROM provider_uploads WHERE id = ?', [$up]) === 1);
    $check('Day 1 and Day 2 map to the event dates and no further', ProviderCheck::dayDate($evCRow, 1) === $day1 && ProviderCheck::dayDate($evCRow, 2) === $day2 && ProviderCheck::dayDate($evCRow, 3) === null);
    $check('a short virtual attendee is suggested an addition', in_array(['reg_no' => $PA, 'change' => 1.5], array_map(static fn($r) => ['reg_no' => $r['reg_no'], 'change' => $r['change']], $cmp['rows']), true));
    $check('an over-awarded virtual attendee is suggested a reduction', in_array(['reg_no' => $PB, 'change' => -1.0], array_map(static fn($r) => ['reg_no' => $r['reg_no'], 'change' => $r['change']], $cmp['rows']), true));
    $check('matching points are counted as agreeing', $cmp['agree'] === 1);
    $check('a person who signed in on-site is never compared', $cmp['onsite'] === 1 && !in_array($PC, array_column($cmp['rows'], 'reg_no'), true));
    $check('a virtual attendee missing from the sheet is listed', array_column($cmp['not_in_sheet'], 'reg_no') === [$PD]);
    $un = $pc->unmatched($up, $evC);
    $check('unreadable and unknown numbers are listed once each', count($un) === 2);
    $sugg = array_values(array_filter($un, static fn($u) => $u['ref'] === 'VTB' . substr($PA, 3)))[0] ?? null;
    $check('a mistyped prefix is suggested the one registered person', $sugg !== null && $sugg['suggestion'] === $PA);
    $check('a note that says N/A gets no suggestion', array_values(array_filter($un, static fn($u) => $u['ref'] === 'N/A'))[0]['suggestion'] === null);
    $check('using a suggestion matches its rows', $pc->resolve($up, $evC, 'VTB' . substr($PA, 3), 'use')['ok'] === true);
    $check('skipping leaves the rows out', $pc->resolve($up, $evC, 'N/A', 'skip')['ok'] === true && $pc->unmatched($up, $evC) === []);
    $check('a number cannot be used with nothing suggested', $pc->resolve($up, $evC, 'N/A', 'use')['ok'] === false);
    $check('the same number cannot be resolved twice', $pc->resolve($up, $evC, 'N/A', 'skip')['ok'] === false);
    $twice = $pc->store($evCRow, null, str_repeat('b', 64), 'dup.xlsx', ['code' => 'X', 'rejected' => [], 'rows' => [['row' => 2, 'ref' => $PA, 'day' => 1, 'points' => 8.0], ['row' => 3, 'ref' => $PA, 'day' => 1, 'points' => 7.0]]]);
    $check('two different figures for one person and day are left out', $pc->compare($twice, $evCRow)['ambiguous'] === 1);
    $check('the sheet code must match the event code', ProviderCheck::sameActivity(' reg/cpd-a/0001/2026 ', 'REG/CPD-A/0001/2026') && !ProviderCheck::sameActivity('REG/OTHER', 'REG/CPD-A/0001/2026') && !ProviderCheck::sameActivity('X', null));
    $check('checking changes no points', (float) $total($evC, $PA) === 6.5 && (float) $total($evC, $PB) === 8.0);

    // ---- Virtual points wait for the provider check ----------------------------------------------
    $cl = new \VetBoard\ProviderClearance($pdo);
    $staffId = (int) $one("INSERT INTO staff (name, email, password_hash, role_id) VALUES ('Clearance Staff', ?, 'x', (SELECT id FROM roles ORDER BY id LIMIT 1)) RETURNING id", [$uid() . '@staff.test']);
    $held = $cl->awaiting($evC);
    $onsiteOnly = (int) $one("SELECT count(*) FROM points_ledger pl WHERE pl.event_id = ? AND NOT EXISTS (SELECT 1 FROM attendance a JOIN registrations r ON r.id = a.registration_id WHERE r.event_id = pl.event_id AND r.reg_no = pl.reg_no AND a.method = 'virtual')", [$evC]);
    $check('before the check, virtual attendees are held and on-site-only people are not', $held !== [] && $onsiteOnly > 0 && count($held) === (int) $one('SELECT count(DISTINCT reg_no) FROM points_ledger WHERE event_id = ?', [$evC]) - $onsiteOnly);
    $evO = $event();
    $ridO = $register($evO, $PC);
    $aidO = (int) $one("INSERT INTO attendance (registration_id, session_id, method, attendance_date) VALUES (?, ?, 'onsite', ?) RETURNING id", [$ridO, $session($evO, 'Day', '3'), $day1]);
    $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind) VALUES (?, ?, ?, 3, 'test', 'attendance')")->execute([$aidO, $PC, $evO]);
    $check('an event with no virtual attendance holds nobody', $cl->awaiting($evO) === []);
    $check('a waiver without a reason is refused', (static function () use ($cl, $evC, $staffId): bool {
        try { $cl->clear($evC, $staffId, 'waived', null, '  '); } catch (\InvalidArgumentException $e) { return true; }
        return false;
    })());
    $check('the check can be completed once', $cl->clear($evC, $staffId, 'checked', $up, '') === true && $cl->clear($evC, $staffId, 'checked', $up, '') === false);
    $check('a cleared event holds nobody who was not suspended', $cl->awaiting($evC) === [] && $cl->find($evC)['kind'] === 'checked');
    $evW = $event();
    $check('a waiver with a reason is recorded', $cl->clear($evW, $staffId, 'waived', null, 'Provider sent no sheet') && $cl->find($evW)['note'] === 'Provider sent no sheet');
    $sender = new PmsPointsSender(null, $pdo);
    $heldItem = [['reg_no' => $PA, 'pms_reg_no' => $PA, 'points' => 6.5, 'hours' => 3.0]];
    $evH = $event();
    $rid = $register($evH, $PA);
    $aidH = (int) $one("INSERT INTO attendance (registration_id, session_id, method, attendance_date) VALUES (?, ?, 'virtual', ?) RETURNING id", [$rid, $session($evH, 'Virtual', '3'), $day1]);
    $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind) VALUES (?, ?, ?, 3, 'test', 'attendance')")->execute([$aidH, $PA, $evH]);
    $outH = $sender->send($evH, 'REG/CPD-A/0001/2026', $day2, 'Test', 'Provider', $heldItem, null);
    $check('the sender refuses a held virtual attendee', $outH['sent'] === 0 && (int) $one('SELECT COUNT(*) FROM pms_points_sends WHERE event_id = ?', [$evH]) === 0);

    $evX = $event();
    $check('the database refuses a waiver without a reason', $sqlstate(static function () use ($pdo, $evX): void {
        $pdo->exec("INSERT INTO provider_clearances (event_id, kind, note) VALUES ($evX, 'waived', '')");
    }) !== null);

    // ---- Applying the provider's figures -------------------------------------------------------------
    $apply = new \VetBoard\ProviderApply($pdo, $pc);
    $dayTotal = static fn(string $reg, string $day): string => number_format((float) $one("SELECT COALESCE(SUM(pl.points), 0) FROM points_ledger pl LEFT JOIN attendance a ON a.id = pl.attendance_id WHERE pl.event_id = ? AND pl.reg_no = ? AND COALESCE(a.attendance_date, pl.bonus_date) = ?", [$evC, $reg, $day]), 1, '.', '');
    $pdo->prepare("INSERT INTO pms_points_sends (event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, batch_ref) VALUES (?, ?, ?, 'REG/CPD-A/0001/2026', 6.5, 3, 'sent', 'test')")->execute([$evC, $PA, $PA]);

    $none = $apply->apply($up, $evCRow, [], $staffId);
    $check('applying nothing changes nothing', $none['added'] === 0 && $none['reduced'] === 0);
    $r1 = $apply->apply($up, $evCRow, [$PA . '|' . $day1, $PB . '|' . $day1, $PD . '|' . $day1, $PC . '|' . $day1, 'ZZZ99999|' . $day1], $staffId);
    $check('one added, two reduced, two refused', $r1['added'] === 1 && $r1['reduced'] === 2 && $r1['refused'] === 2);
    $check('a short day is brought up to the sheet', $dayTotal($PA, $day1) === '8.0');
    $check('a day with too many points is brought down to the sheet', $dayTotal($PB, $day1) === '7.0');
    $check('someone not in the sheet goes to zero when ticked', $dayTotal($PD, $day1) === '0.0');
    $check('an on-site attendee is never changed', $dayTotal($PC, $day1) === '8.0');
    $check('a change to someone already sent to PMS is counted for review', $r1['sent_to_pms'] === 1 && count((new PmsSentReview($pdo))->changedAfterSend($evC, $PA)) === 1);
    $check('the changes are listed with the sheet that made them', count($pc->adjustments($up)) === 3);
    $r2 = $apply->apply($up, $evCRow, [$PA . '|' . $day1, $PB . '|' . $day1, $PD . '|' . $day1], $staffId);
    $check('applying the same rows again changes nothing', $r2['added'] === 0 && $r2['reduced'] === 0 && $dayTotal($PA, $day1) === '8.0' && $dayTotal($PB, $day1) === '7.0');
    $check('an adjustment is stored once per person per day per sheet', $sqlstate(static function () use ($pdo, $evC, $PA, $up, $day1): void {
        $pdo->exec("INSERT INTO points_ledger (reg_no, event_id, points, reason, kind, bonus_date, provider_upload_id) VALUES ('$PA', $evC, 1, 'dup', 'provider_adjustment', '$day1', $up)");
    }) === '23505');
    $check('the virtual total includes the adjustments', (new \VetBoard\PointsByMethod($pdo))->totals($evC, $day1)['virtual'] === 8.0 + 7.0 + 0.0 + 8.0);

    $up2 = $pc->store($evCRow, null, str_repeat('b', 64), 'second.xlsx', ['code' => 'REG/CPD-A/0001/2026', 'rejected' => [], 'rows' => [
        ['row' => 2, 'ref' => $PE, 'day' => 1, 'points' => 8.0],
        ['row' => 3, 'ref' => 'N/A', 'day' => 1, 'points' => 8.0],
        ['row' => 4, 'ref' => '4999', 'day' => 1, 'points' => 8.0],
    ]]);
    $check('nothing is cleared while numbers are unmatched', $apply->apply($up2, $evCRow, [], $staffId)['cleared'] === false && count($pc->unmatched($up2, $evC)) === 2);
    $check('a number not registered for the event cannot be chosen', $pc->resolveTo($up2, $evC, 'N/A', 'ZZZ99999')['ok'] === false);
    $check('a registered person can be chosen for an unmatched number', $pc->resolveTo($up2, $evC, 'N/A', $PE)['ok'] === true);
    $check('skipping all leaves nothing unmatched', $pc->skipAll($up2) === 1 && $pc->unmatched($up2, $evC) === []);
    $check('names are looked up for the people listed', count($pc->names([$PA, $PB])) === 2 && $pc->names([]) === []);
    $check('the check is cleared once nothing is unmatched', $apply->apply($up2, $evCRow, [], $staffId)['cleared'] === true && $cl->find($evC) !== null);

    // ---- People missing from the sheet stay suspended after the check ----------------------------------
    $evZ = $event();
    $evZRow = ['id' => $evZ, 'start_date' => $day1, 'end_date' => $day2, 'event_code' => 'REG/CPD-A/0003/2026'];
    $Z1 = 'VTA' . random_int(10000, 99999);
    $Z2 = 'VTA' . random_int(10000, 99999);
    foreach ([$Z1, $Z2] as $x) { $person($x); }
    $sZ = $session($evZ, 'Virtual', '3');
    foreach ([$Z1, $Z2] as $x) {
        $ridZ = $register($evZ, $x);
        $aidZ = (int) $one("INSERT INTO attendance (registration_id, session_id, method, attendance_date) VALUES (?, ?, 'virtual', ?) RETURNING id", [$ridZ, $sZ, $day1]);
        $pdo->prepare("INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind) VALUES (?, ?, ?, 3, 'test', 'attendance')")->execute([$aidZ, $x, $evZ]);
    }
    $upZ = $pc->store($evZRow, null, str_repeat('e', 64), 'z.xlsx', ['code' => 'REG/CPD-A/0003/2026', 'rejected' => [], 'rows' => [
        ['row' => 2, 'ref' => $Z1, 'day' => 1, 'points' => 3.0],
        ['row' => 3, 'ref' => $Z1, 'day' => 1, 'points' => 2.0],
    ]]);
    $cmpZ = $pc->compare($upZ, $evZRow);
    $check('two different figures for one person and day are reported with both', $cmpZ['ambiguous'] === 1 && $cmpZ['conflicts'][0]['low'] === 2.0 && $cmpZ['conflicts'][0]['high'] === 3.0);
    $check('someone missing from the sheet is listed, someone with no points is not', array_column($cmpZ['not_in_sheet'], 'reg_no') === [$Z2]);
    $check('choosing a figure sets the other aside', $pc->chooseFigure($upZ, $Z1, 1, 3.0) === true && $pc->compare($upZ, $evZRow)['ambiguous'] === 0 && $pc->compare($upZ, $evZRow)['agree'] === 1);
    $check('before the check the virtual attendees are held', array_diff([$Z1, $Z2], $cl->awaiting($evZ)) === []);
    (new \VetBoard\ProviderApply($pdo, $pc))->complete($upZ, $evZRow, $staffId, '');
    $check('after the check only the person missing from the sheet stays suspended', $cl->awaiting($evZ) === [$Z2] && $cl->suspended($evZ) === [$Z2 => 'suspended']);
    $check('a release needs a reason', (static function () use ($cl, $evZ, $Z2, $staffId): bool {
        try { $cl->release($evZ, [$Z2], $staffId, ' '); } catch (\InvalidArgumentException $e) { return true; }
        return false;
    })());
    $check('a released person goes to PMS with their points as they are', $cl->release($evZ, [$Z2], $staffId, 'Provider confirmed the attendance') === 1 && $cl->awaiting($evZ) === [] && $cl->suspended($evZ) === [$Z2 => 'released']);
    $upR1 = $pc->store($evZRow, null, str_repeat('f', 64), 'spare.xlsx', ['code' => 'REG/CPD-A/0003/2026', 'rejected' => [], 'rows' => [['row' => 2, 'ref' => $Z1, 'day' => 1, 'points' => 3.0]]]);
    $check('an upload nothing was applied from can be removed with its rows', $pc->remove($upR1, (int) $evZRow['id'])['ok'] === true && $pc->find($upR1, (int) $evZRow['id']) === null && (int) $one('SELECT count(*) FROM provider_upload_rows WHERE upload_id = ?', [$upR1]) === 0);
    $check('an upload from another event cannot be removed', $pc->remove($upZ, (int) $evC)['ok'] === false && $pc->find($upZ, (int) $evZRow['id']) !== null);
    $check('the upload that completed the check is kept', $pc->remove($upZ, (int) $evZRow['id'])['ok'] === false && $pc->find($upZ, (int) $evZRow['id']) !== null);
    $check('recent marks the upload in use', array_column(array_filter($pc->recent((int) $evZRow['id']), static fn($r) => (int) $r['id'] === $upZ), 'in_use') === [true]);
    $check('releasing twice changes nothing', $cl->release($evZ, [$Z2], $staffId, 'Again') === 0);

    // ---- Registration: one per person per event ---------------------------------------------
    $check('registering twice for the same event is refused by the database',
        $sqlstate(static fn() => $register($ev, $A)) === '23505');
    $ev2 = $event();
    $check('the same person can register for a different event', $sqlstate(static fn() => $register($ev2, $A)) === null);
    $check('a signature that is not an image is refused', (static function () use ($reg, $ev2, $B): bool {
        try { $reg->create($ev2, $B, 'not-an-image'); return false; } catch (InvalidArgumentException) { return true; }
    })());

    // ---- PMS: one live send per person per event --------------------------------------------
    $send = static fn(string $status, string $pmsReg = 'PMS-X') => $pdo->prepare(
        "INSERT INTO pms_points_sends (event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, batch_ref) VALUES (?, ?, ?, 'ACT-1', 5, 5, ?, 'b1')"
    )->execute([$ev, $B, $pmsReg . $status, $status]);
    $check('a first send is recorded', $sqlstate(static fn() => $send('sent')) === null);
    $check('a second live send for the same person and event is refused', $sqlstate(static fn() => $send('pending')) === '23505');
    $check('a failed send does not block, so it can be retried', $sqlstate(static fn() => $send('failed')) === null);
    $check('an unknown status is refused', $sqlstate(static fn() => $send('maybe')) === '23514');

    // ---- Staff register a person on their behalf ----------------------------------------------------
    $port = random_int(18000, 18900);
    $mock = proc_open(['php', '-S', '127.0.0.1:' . $port, __DIR__ . '/support/mock_pms.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 30; $i++) { if (@fsockopen('127.0.0.1', $port)) { break; } usleep(100000); }
    $pdo->exec("INSERT INTO integration_settings (setting_key, setting_value) VALUES ('pms_registration_autofill', 'on') ON CONFLICT (setting_key) DO UPDATE SET setting_value = 'on'");

    $roleId  = (int) $one('SELECT id FROM roles ORDER BY id LIMIT 1');
    $staffId = (int) $one("INSERT INTO staff (name, email, password_hash, role_id) VALUES ('Test Staff', ?, 'x', ?) RETURNING id", [$uid() . '@staff.test', $roleId]);
    $evS     = $event();
    $svc     = new \VetBoard\StaffRegistration($pdo, null, null, new \VetBoard\PmsAutofill(new \VetBoard\PmsClient('http://127.0.0.1:' . $port, 'test', 3, 2), $pdo));
    $reg1    = static fn(array $over = []): array => array_merge(['reg_no' => 'VTC90001', 'name' => 'Walk In', 'id_number' => '31 234-567', 'email' => $uid() . '@w.test', 'phone' => '0711000000', 'note' => 'No ID on the KVB register, checked ID card'], $over);

    $r = $svc->register($evS, $reg1(), $staffId, '10.0.0.5');
    $check('staff can register a new person', $r['ok'] === true);
    $row = $pdo->query("SELECT registered_by_staff_id, staff_note, signature_image FROM registrations WHERE event_id = $evS AND reg_no = 'VTC90001'")->fetch();
    $check('the record keeps who registered them and why', (int) $row['registered_by_staff_id'] === $staffId && str_contains((string) $row['staff_note'], 'checked ID card'));
    $check('the person now exists with the ID typed', (string) $one("SELECT id_number FROM participants WHERE reg_no = 'VTC90001'") === '31 234-567');
    $check('registering the same person again is refused', $svc->register($evS, $reg1(), $staffId, '10.0.0.5')['ok'] === false);

    $r = $svc->register($evS, $reg1(['reg_no' => 'VTC90002', 'id_number' => '12345678', 'email' => $uid() . '@w.test', 'note' => 'ok']), $staffId, '10.0.0.5');
    $check('a missing or very short reason is refused', $r['ok'] === false && str_contains($r['message'], 'why'));
    $check('a bad registration number is refused', $svc->register($evS, $reg1(['reg_no' => 'XYZ12']), $staffId, '10.0.0.5')['ok'] === false);
    $check('a bad email is refused', $svc->register($evS, $reg1(['reg_no' => 'VTC90003', 'email' => 'nope']), $staffId, '10.0.0.5')['ok'] === false);
    $check('a legacy 4-digit VT number is allowed for staff', $svc->register($evS, $reg1(['reg_no' => 'VTC0857', 'id_number' => '22222222', 'email' => $uid() . '@w.test']), $staffId, '10.0.0.5')['ok'] === true);

    // Someone already in the system: the ID must match, and the details on file are kept.
    $E = 'VTC' . random_int(10000, 99999);
    $person($E, 'On File Name');
    $fileId = (string) $one('SELECT id_number FROM participants WHERE reg_no = ?', [$E]);
    $bad = $svc->register($evS, $reg1(['reg_no' => $E, 'id_number' => '00000000', 'name' => 'Someone Else']), $staffId, '10.0.0.5');
    $check('an existing person with a different ID is refused and not registered', $bad['ok'] === false && (int) $one('SELECT COUNT(*) FROM registrations WHERE event_id = ? AND reg_no = ?', [$evS, $E]) === 0);
    $good = $svc->register($evS, $reg1(['reg_no' => strtolower($E), 'id_number' => substr($fileId, 0, 4) . '-' . substr($fileId, 4), 'name' => 'Typed Differently']), $staffId, '10.0.0.5');
    $check('an existing person with the same ID is registered', $good['ok'] === true);
    $check('the name on file is kept, not the one typed', (string) $one('SELECT name FROM participants WHERE reg_no = ?', [$E]) === 'On File Name');

    // The KVB register takes precedence: a number it holds for a different ID is refused.
    $held = $svc->register($evS, $reg1(['reg_no' => 'VTC91111', 'id_number' => '11111111', 'email' => $uid() . '@w.test']), $staffId, '10.0.0.5');
    $check('a number the KVB register holds for another ID is refused', $held['ok'] === false && str_contains($held['message'], 'KVB register'));
    $same = $svc->register($evS, $reg1(['reg_no' => 'VTC91111', 'id_number' => '99999999', 'email' => $uid() . '@w.test']), $staffId, '10.0.0.5');
    $check('the same number with the matching ID is allowed', $same['ok'] === true);
    $check('a refused attempt leaves no half-made person', (int) $one("SELECT COUNT(*) FROM participants WHERE reg_no = 'VTC90003'") === 0);

    $recent = $svc->recentForEvent($evS, 10);
    $check('the side-panel list shows staff registrations, newest first, with who and why', count($recent) === 4 && $recent[0]['reg_no'] === 'VTC91111' && $recent[0]['staff_name'] === 'Test Staff' && str_contains((string) $recent[0]['staff_note'], 'checked ID card'));
    $check('the count matches', $svc->countForEvent($evS) === 4 && $svc->countForEvent($evS + 99999) === 0);
    $check('the list respects its limit', count($svc->recentForEvent($evS, 2)) === 2);
    $selfEv = $event();
    $register($selfEv, $A);
    $check('people who registered themselves are not in the staff list', $svc->recentForEvent($selfEv) === [] && $svc->countForEvent($selfEv) === 0);

    // ---- Provider sheet numbers checked against PMS --------------------------------------------------
    $ppc  = new \VetBoard\ProviderPmsCheck($pdo, new \VetBoard\PmsClient('http://127.0.0.1:' . $port, 'test', 3, 2), $svc);
    $evM  = $event();
    $evMRow = ['id' => $evM, 'start_date' => $day1, 'end_date' => $day2, 'event_code' => 'REG/CPD-A/0002/2026'];
    if (!$one("SELECT 1 FROM participants WHERE reg_no = 'VTC91111'")) { $person('VTC91111'); }
    $register($evM, 'VTC91111');
    $sheetRows = [];
    foreach (['91111', 'VTC92222', 'VTC94444', '9333', 'VTC90909', 'N/A'] as $i => $ref) {
        $sheetRows[] = ['row' => $i + 2, 'ref' => $ref, 'day' => 1, 'points' => 8.0];
    }
    $upM = $pc->store($evMRow, null, str_repeat('d', 64), 'pms.xlsx', ['code' => 'REG/CPD-A/0002/2026', 'rejected' => [], 'rows' => $sheetRows]);
    $check('six numbers wait for PMS', $ppc->pending($upM) === 6);
    $stepM = $ppc->check($upM, $evM);
    $check('every number is asked about', $stepM['left'] === 0 && $stepM['unavailable'] === false);
    $byRef = array_column($pc->unmatched($upM, $evM), null, 'ref');
    $check('a number PMS holds under a person already registered is matched to them', !isset($byRef['91111']) && (string) $one("SELECT reg_no FROM provider_upload_rows WHERE upload_id = ? AND member_ref = '91111'", [$upM]) === 'VTC91111');
    $check('a number PMS holds is shown with the name PMS holds', ($byRef['VTC92222']['pms_status'] ?? '') === 'found' && ($byRef['VTC92222']['pms_name'] ?? '') === 'Full Record');
    $check('the same digits held under two prefixes are not guessed', ($byRef['9333']['pms_status'] ?? '') === 'ambiguous');
    $check('a number PMS does not hold is reported so', ($byRef['VTC90909']['pms_status'] ?? '') === 'not_found' && ($byRef['N/A']['pms_status'] ?? '') === 'not_found');
    $check('a complete PMS record is registered and matched', $ppc->registerFound($upM, $evMRow, 'VTC92222', $staffId, '127.0.0.1')['ok'] === true
        && (int) $one("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND reg_no = 'VTC92222'", [$evM]) === 1
        && (string) $one("SELECT name FROM participants WHERE reg_no = 'VTC92222'") === 'Full Record'
        && (string) $one("SELECT reg_no FROM provider_upload_rows WHERE upload_id = ? AND member_ref = 'VTC92222'", [$upM]) === 'VTC92222');
    $check('the registration says it came from the provider sheet', str_contains((string) $one("SELECT staff_note FROM registrations WHERE event_id = ? AND reg_no = 'VTC92222'", [$evM]), 'REG/CPD-A/0002/2026'));
    $check('a PMS record with no email or phone is flagged straight away with the reason', ($byRef['VTC94444']['pms_status'] ?? '') === 'review' && str_contains((string) ($byRef['VTC94444']['pms_note'] ?? ''), 'email, phone'));
    $thin = $ppc->registerFound($upM, $evMRow, 'VTC94444', $staffId, '127.0.0.1');
    $check('such a person is not registered from PMS', $thin['ok'] === false && (int) $one("SELECT COUNT(*) FROM registrations WHERE event_id = ? AND reg_no = 'VTC94444'", [$evM]) === 0);
    $svc->register($evM, ['reg_no' => 'VTC94444', 'name' => 'Thin Record', 'id_number' => '66666666', 'email' => $uid() . '@thin.test', 'phone' => '0733000000', 'note' => 'Details collected from the attendee'], $staffId, '127.0.0.1');
    $check('once staff register them the number is matched to them', $pc->rematch($upM, $evM) === 1 && (string) $one("SELECT reg_no FROM provider_upload_rows WHERE upload_id = ? AND member_ref = 'VTC94444'", [$upM]) === 'VTC94444');
    $check('nothing is left waiting to be registered', $ppc->registerBatch($upM, $evMRow, $staffId, '127.0.0.1')['left'] === 0);
    $check('numbers PMS does not hold can be left out together', $ppc->skipNotInPms($upM) === 2);
    $cmpM = $pc->compare($upM, $evMRow);
    $check('the registered person is offered the sheet points', count(array_filter($cmpM['rows'], static fn($r) => $r['reg_no'] === 'VTC92222' && $r['system'] === 0.0 && $r['file'] === 8.0)) === 1);
    $applyM = (new \VetBoard\ProviderApply($pdo, $pc))->apply($upM, $evMRow, ['VTC92222|' . $day1], $staffId);
    $check('applying credits a person who never signed in', $applyM['added'] === 1 && (string) $one("SELECT SUM(points) FROM points_ledger WHERE event_id = ? AND reg_no = 'VTC92222'", [$evM]) === '8.0');

    // ---- Taking points back from PMS ------------------------------------------------------------------
    @unlink(sys_get_temp_dir() . '/mock_pms_uploads.jsonl');
    $rt   = new \VetBoard\PmsRetraction(new \VetBoard\PmsClient('http://127.0.0.1:' . $port, 'test', 3, 2), $pdo);
    $evR  = $event();
    $mkSend = static function (string $reg, string $pmsReg, string $status = 'sent', float $pts = 3.0, float $hrs = 9.0) use ($pdo, $evR, $one): int {
        return (int) $one("INSERT INTO pms_points_sends (event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, batch_ref) VALUES (?, ?, ?, 'REG/CPD-A/0001/2026', ?, ?, ?, 'rt') RETURNING id", [$evR, $reg, $pmsReg, $pts, $hrs, $status]);
    };
    $sA = $mkSend('VTC90101', 'VTC90101');
    $sB = $mkSend('VTC90102', 'VTC90102', 'sent', 2.5, 4.0);
    $sC = $mkSend('VTC90103', 'VTC90103', 'uncertain');
    $sD = $mkSend('VTC90104', 'VTX00001');
    $sE = $mkSend('VTC90105', 'VTX00002');
    $check('only sends PMS holds can be retracted', (static function () use ($rt, $evR, $sA, $sB, $sD, $sE): bool { $ids = array_map('intval', array_column($rt->retractable($evR), 'id')); sort($ids); $want = [$sA, $sB, $sD, $sE]; sort($want); return $ids === $want; })());
    $check('a reason is required', (static function () use ($rt, $evR, $sA, $day2): bool {
        try { $rt->retract($evR, [$sA], ' no', null, $day2, 'T', 'P'); } catch (\InvalidArgumentException $e) { return true; }
        return false;
    })());
    $res = $rt->retract($evR, [$sA, $sB], 'Points were uploaded by hand', $staffId, $day2, 'Test activity', 'Provider');
    $check('the reversals are accepted and counted', $res['retracted'] === 2 && $res['failed'] === 0 && $res['uncertain'] === 0);
    $logged = array_map(static fn($l) => json_decode($l, true), array_filter(explode("\n", (string) @file_get_contents(sys_get_temp_dir() . '/mock_pms_uploads.jsonl'))));
    $check('PMS received the same hours and points as negatives', count($logged) === 2 && $logged[0]['cpd_points'] === -3 && $logged[0]['cpd_hours'] === -9 && $logged[1]['cpd_points'] === -2.5);
    $check('the serial number fits PMS and differs from the original upload', strlen($logged[0]['record_sn']) <= 10 && str_starts_with($logged[0]['record_sn'], 'R'));
    $check('retracted sends are marked and no longer retractable', (string) $one('SELECT status FROM pms_points_sends WHERE id = ?', [$sA]) === 'retracted' && !in_array((string) $sA, array_column($rt->retractable($evR), 'id'), true));
    $again = $rt->retract($evR, [$sA], 'Second attempt', $staffId, $day2, 'T', 'P');
    $check('a send is never reversed twice', $again['retracted'] === 0 && $again['skipped'] === 1 && count($logged) === 2);
    $check('the history keeps who and why', count($rt->history($evR)) === 2 && $rt->history($evR)[0]['reason'] === 'Points were uploaded by hand');
    $check('an uncertain send is left alone', $rt->retract($evR, [$sC], 'Should not happen', $staffId, $day2, 'T', 'P')['skipped'] === 1);
    $rej = $rt->retract($evR, [$sD], 'Rejected case', $staffId, $day2, 'T', 'P');
    $check('a rejected reversal leaves the send as sent', $rej['failed'] === 1 && (string) $one('SELECT status FROM pms_points_sends WHERE id = ?', [$sD]) === 'sent');
    $check('a rejected reversal can be tried again', $rt->retract($evR, [$sD], 'Try again', $staffId, $day2, 'T', 'P')['failed'] === 1);
    $unc = $rt->retract($evR, [$sE], 'No answer case', $staffId, $day2, 'T', 'P');
    $check('no answer from PMS is held as unclear', $unc['uncertain'] === 1 && $rt->unclear($evR) === 1);
    $check('an unclear reversal is not sent again until released', $rt->retract($evR, [$sE], 'Again', $staffId, $day2, 'T', 'P')['retracted'] === 0 && $rt->releaseUncertain($evR) === 1 && $rt->unclear($evR) === 0);
    $check('a retracted send no longer counts as sent to PMS', array_key_exists('VTC90101', $pc->sentToPms($evR)) === false && array_key_exists('VTC90104', $pc->sentToPms($evR)) === true);
    $check('a retracted person is held back from a resend until allowed', (int) $one("SELECT COUNT(*) FROM pms_points_sends WHERE event_id = ? AND reg_no = 'VTC90101' AND status <> 'failed'", [$evR]) === 1);
    $check('sending again can be allowed for a retracted person', $rt->allowResend($evR, [$sA, $sC]) === 1 && (string) $one('SELECT status FROM pms_points_sends WHERE id = ?', [$sA]) === 'failed');
    $sA2 = $mkSend('VTC90101', 'VTC90101', 'sent', 1.0, 2.0);
    $check('a person sent again can be reversed again', $rt->retract($evR, [$sA2], 'Corrected figure sent in error', $staffId, $day2, 'T', 'P')['retracted'] === 1);

    proc_terminate($mock);
    proc_close($mock);

    // ---- A number cannot be changed once points went to PMS ----------------------------------------
    $pt = new \VetBoard\Participant();
    $C  = 'VTC' . random_int(10000, 99999);
    $person($C);
    $sendFor = static fn(string $status) => $pdo->prepare(
        "INSERT INTO pms_points_sends (event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, batch_ref) VALUES (?, ?, ?, 'ACT-2', 5, 5, ?, 'b2')"
    )->execute([$ev, $C, 'PMS-' . $status, $status]);
    $check('a number with no PMS send can be changed', !$pt->pmsHoldsPoints($C));
    $sendFor('failed');
    $check('a failed send does not lock the number', !$pt->pmsHoldsPoints($C));
    $sendFor('sent');
    $check('a sent record locks the number', $pt->pmsHoldsPoints($C) && $pt->pmsHoldsPoints(strtolower(' ' . $C)));

    // ---- The PHP rule for a registration number must equal the database rule -----------------
    $def = (string) $one("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'chk_reg_no_format'");
    $check('RegNo::ANY is the same rule as the database constraint', str_contains($def, \VetBoard\RegNo::ANY));

    // ---- PMS conflict guard ------------------------------------------------------------------
    $conf = new ReflectionMethod(PmsPointsSender::class, 'conflicts');
    $conf->setAccessible(true);
    $c = static fn(string $name, string $id, array $pmsRec): bool => $conf->invoke(null, $name, $id, $pmsRec);
    $check('same ID on both sides is no conflict', !$c('Jane Wanjiru', '12 345-678', ['id_passport_number' => '12345678', 'first_name' => 'Someone']));
    $check('different ID on both sides is a conflict even if the name matches', $c('Jane Wanjiru', '12345678', ['id_passport_number' => '99999999', 'first_name' => 'Jane', 'last_name' => 'Wanjiru']));
    $check('no ID at PMS and a matching name is no conflict', !$c('Jane Wanjiru', '12345678', ['first_name' => 'Jane', 'last_name' => 'Wanjiru']));
    $check('no ID at PMS and a different name is a conflict', $c('Jane Wanjiru', '12345678', ['first_name' => 'Peter', 'last_name' => 'Otieno']));
    $check('no ID at PMS and no name is a conflict', $c('Jane Wanjiru', '12345678', []));
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo $fail === 0 ? "All database checks passed.\n" : "$fail database check(s) failed.\n";
exit($fail === 0 ? 0 : 1);
