<?php
// Dependency-free checks. Run: php tests/run.php   (exit code 1 on any failure)
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use VetBoard\PmsMessage;
use VetBoard\PmsPointsSender;

ini_set('error_log', '/dev/null');
$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . "\n";
    if (!$ok) { $fail++; }
};

$sql = "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'record_sn' at row 1 The SQL being executed was: INSERT INTO `cpd_activity_points` (`record_sn`) VALUES ('CPD-1-VTA00617')";
$m = PmsMessage::explain($sql, 200);
$check('SQL error text is not shown', stripos($m, 'SQLSTATE') === false && stripos($m, 'INSERT') === false && stripos($m, 'record_sn') === false && stripos($m, 'cpd_activity_points') === false);
$check('SQL error gets a plain message and a reference', str_contains($m, 'problem on its side') && preg_match('/\(ref PMS-[0-9A-F]{6}\)$/', $m) === 1);
$check('same reply gives the same reference', PmsMessage::explain($sql, 200) === $m);
$check('token refusal is plain', str_contains(PmsMessage::explain('Unauthenticated.', 401), 'current access token'));
$check('timeout is plain', str_contains(PmsMessage::explain('No answer from PMS: Operation timed out after 8000 ms', 0), 'outcome is not known'));
$check('duplicate is plain', str_contains(PmsMessage::explain('Duplicate entry for key', 200), 'already holds'));
$check('unknown text still gets a plain message', str_contains(PmsMessage::explain('weird', 200), 'could not process'));
$check('SQL error counts as failed inside the batch', PmsMessage::failedInsideBatch($sql, 200));
$check('server error counts as failed inside the batch', PmsMessage::failedInsideBatch('', 500));
$check('plain validation refusal is not inside the batch', !PmsMessage::failedInsideBatch('The activity number is required', 422));

$check('serial keeps the usual form when short', PmsPointsSender::recordSn(8, '1163') === 'CPD-8-1163');
$check('serial drops the VT prefix when long', PmsPointsSender::recordSn(1, 'VTA00617') === '1-A00617');
$check('serial is never longer than 10', strlen(PmsPointsSender::recordSn(123, 'VTB00357')) <= 10);
$check('serials differ per event and number', PmsPointsSender::recordSn(1, 'VTA00617') !== PmsPointsSender::recordSn(1, 'VTB00617'));

$check('saved raw SQL text is explained on display', stripos(PmsMessage::forDisplay($sql), 'SQLSTATE') === false);
$check('saved plain text passes through', PmsMessage::forDisplay('Sent (ref PMS-ABC123)') === 'Sent (ref PMS-ABC123)');

// The sender's reading of PMS replies, without a database.
$s  = (new ReflectionClass(PmsPointsSender::class))->newInstanceWithoutConstructor();
$im = new ReflectionMethod($s, 'interpret'); $im->setAccessible(true);
$rows = ['3145' => 1, 'VTA00617' => 2];
[, $failed, $unsure, $note] = $im->invoke($s, ['status' => 'found', 'http' => 200, 'message' => $sql, 'json' => ['success' => false, 'message' => $sql]], $rows, 2);
$check('internal PMS error holds every record as unclear', count($unsure) === 2 && count($failed) === 0);
$check('internal PMS error shows no technical text', stripos($note . implode('', $unsure), 'SQLSTATE') === false);
[, $failed, $unsure, $note] = $im->invoke($s, ['status' => 'found', 'http' => 422, 'message' => 'The activity number is required', 'json' => ['success' => false, 'message' => 'The activity number is required']], $rows, 2);
$check('a plain refusal marks records not accepted', count($failed) === 2 && count($unsure) === 0);
[, $failed, $unsure] = $im->invoke($s, ['status' => 'unavailable', 'http' => 0, 'message' => 'No answer from PMS: Operation timed out', 'json' => null], $rows, 2);
$check('no answer holds records as unclear', count($unsure) === 2);
[, $failed] = $im->invoke($s, ['status' => 'found', 'http' => 401, 'message' => 'Unauthenticated.', 'json' => null], $rows, 2);
$check('a refused token marks records not accepted, in plain words', count($failed) === 2 && str_contains(reset($failed), 'access token'));

$mig = (string) file_get_contents(__DIR__ . '/../migrations/048_duplicate_protection.sql');
$check('migration 048 guards against existing duplicates', str_contains($mig, 'RAISE EXCEPTION') && str_contains($mig, 'IF NOT EXISTS'));
$award = (string) file_get_contents(__DIR__ . '/../src/VetBoard/Registration.php');
$check('award runs under a per-practitioner lock', str_contains($award, 'pg_advisory_xact_lock'));
$send = (string) file_get_contents(__DIR__ . '/../src/VetBoard/PmsPointsSender.php');
$check('send takes and releases a per-event lock', str_contains($send, 'pg_try_advisory_lock(7301') && str_contains($send, 'pg_advisory_unlock(7301'));

// ---- Paginator ----
use VetBoard\Paginator;
$pg = new Paginator(133, ['page' => '3', 'per_page' => '20', 'search' => 'x y', 'event_mode' => '']);
$check('pages are counted', $pg->pages === 7 && $pg->page === 3 && $pg->offset === 40 && $pg->from === 41 && $pg->to === 60);
$check('a page past the end goes to the last page', (new Paginator(133, ['page' => '99']))->page === 7);
$check('page zero or junk goes to page 1', (new Paginator(133, ['page' => '0']))->page === 1 && (new Paginator(133, ['page' => 'abc']))->page === 1);
$check('an unlisted page size falls back to 20', (new Paginator(133, ['per_page' => '5000']))->perPage === 20);
$check('a listed page size is kept', (new Paginator(133, ['per_page' => '50']))->perPage === 50);
$check('no rows: one empty page, nothing shown', ($z = new Paginator(0, []))->pages === 1 && $z->from === 0 && $z->to === 0 && !$z->needed());
$check('a short list needs no pager', !(new Paginator(10, []))->needed() && (new Paginator(11, []))->needed());
$check('last page shows the remainder', (new Paginator(133, ['page' => '7']))->to === 133 && count((new Paginator(133, ['page' => '7']))->slice(range(1, 133))) === 13);
$check('slice returns the right rows', (new Paginator(133, ['page' => '2']))->slice(range(1, 133))[0] === 21);
$check('window shows ends and neighbours', (new Paginator(2000, ['page' => '50', 'per_page' => '10']))->window() === [1, null, 49, 50, 51, null, 200]);
$check('window on page 1 shows the first, the next and the last', (new Paginator(133, []))->window() === [1, 2, null, 7]);
$check('window does not hide a single page behind a gap', (new Paginator(133, ['page' => '4']))->window() === [1, 2, 3, 4, 5, 6, 7]);
$check('links keep filters and drop empty page 1', $pg->url(1) === '?search=x+y&event_mode=' && str_contains($pg->url(5), 'page=5') && str_contains($pg->url(5), 'search=x+y'));
$check('links drop the default page size', !str_contains($pg->url(2), 'per_page'));
$check('page size form carries filters but not page or size', $pg->carried() === ['search' => 'x y']);
$ps = new Paginator(900, ['pg' => '2', 'ps' => '50'], 'pg', 'ps');
$check('custom parameter names work (several lists on one page)', $ps->page === 2 && $ps->perPage === 50 && str_contains($ps->url(3), 'pg=3'));


// The pause on PMS calls (so a failing PMS cannot hold every web worker).
$bf = sys_get_temp_dir() . '/cpd_pms_breaker_test_' . getmypid();
$b  = new \VetBoard\PmsBreaker($bf);
$b->reset();
$check('breaker starts closed', !$b->isOpen());
$b->trip(30, 1000);
$check('breaker is open after a trip', $b->isOpen(1010));
$check('breaker closes when the time is up', !$b->isOpen(1031));
$b->reset();
$check('breaker reset closes it', !$b->isOpen(1010));

$settle = new ReflectionMethod(\VetBoard\PmsClient::class, 'settle'); $settle->setAccessible(true);
$mk = static fn(string $st, int $http): array => ['status' => $st, 'data' => null, 'message' => null, 'http' => $http, 'ms' => 1];
$c  = new \VetBoard\PmsClient('https://pms.invalid', 'x', 5, 3, $b);
$settle->invoke($c, ['A' => $mk('unavailable', 401), 'B' => $mk('unavailable', 401)]);
$check('a refused token pauses PMS for about two minutes', $b->isOpen(time() + 100) && !$b->isOpen(time() + 130));
$settle->invoke($c, ['A' => $mk('found', 200)]);
$check('a real answer lifts the pause', !$b->isOpen());
$settle->invoke($c, ['A' => $mk('unavailable', 0)]);
$check('no answer pauses PMS briefly', $b->isOpen(time() + 10) && !$b->isOpen(time() + 20));
$settle->invoke($c, ['A' => $mk('not_found', 404)]);
$check('not found is a real answer and lifts the pause', !$b->isOpen());

$b->trip(60);
$t0 = microtime(true);
$r  = $c->registrations(['VTC00001']);
$check('while paused, a lookup answers at once without calling PMS', (microtime(true) - $t0) < 0.2 && $r['VTC00001']['status'] === 'unavailable' && str_contains((string) $r['VTC00001']['message'], 'paused'));
$check('while paused, a single lookup is skipped too', $c->registration('VTC00001')['status'] === 'unavailable' && (microtime(true) - $t0) < 0.4);
$b->reset();

$dead = new \VetBoard\PmsClient('http://127.0.0.1:9', 'x', 2, 1, $b);
$dead->registrations(['VTC00001']);
$check('an unreachable PMS trips the pause', $b->isOpen());
$b->reset();


// Error pages: right status, no raw text, no outside "Go back" links, own-link HTML only when asked.
use VetBoard\ErrorPage;
$check('expired token is 403', ErrorPage::statusFor('Invalid security token.') === 403);
$check('missing event is 404', ErrorPage::statusFor('Event not found.') === 404);
$check('bad link is 400', ErrorPage::statusFor('Invalid link.') === 400);
$check('token message is explained in plain words', str_contains(ErrorPage::render('Invalid security token.', 403, null), 'refresh the page and try again'));
$check('message text is escaped', !str_contains(ErrorPage::render('<script>x</script>', 400, null), '<script>x'));
$check('own link kept when html is asked', str_contains(ErrorPage::render('See <a href="/x">this</a>', 404, null, true), '<a href="/x">this</a>'));
$check('go back stays on this site', ErrorPage::backLink('https://cpd.example/events/view.php?id=3', 'cpd.example') === '/events/view.php?id=3');
$check('go back never points outside', ErrorPage::backLink('https://evil.example/x', 'cpd.example') === null && ErrorPage::backLink(null, 'cpd.example') === null);
$check('asset version is 0 for a missing file and a time for a real one', \VetBoard\Assets::version('/assets/none.css') === 0 && \VetBoard\Assets::version('/assets/css/style.css') > 0);

// Registration numbers: one class, each rule named for its job.
use VetBoard\RegNo;
$check('plain 4 and 5 digit numbers are valid', RegNo::isValid('1234') && RegNo::isValid('12345'));
$check('VT numbers with 4 or 5 digits are valid for a lookup', RegNo::isValid('VTA0908') && RegNo::isValid('VTC05339'));
$check('junk is not valid', !RegNo::isValid('') && !RegNo::isValid('VTD1234') && !RegNo::isValid('vtc05339') && !RegNo::isValid('123') && !RegNo::isValid('123456') && !RegNo::isValid('VTA123'));
$check('a new registration needs 5 digits after VT', RegNo::isValidNew('VTC05339') && !RegNo::isValidNew('VTC0908') && RegNo::isValidNew('1234'));
$check('Participant uses the same rules', \VetBoard\Participant::isValidRegNo('VTA0908') && !\VetBoard\Participant::isValidNewRegNo('VTA0908'));
$check('normalise trims and upper-cases', RegNo::normalise('  vtc05339 ') === 'VTC05339');
$check('split reads prefix and digits', RegNo::split('vtb 908') === null && RegNo::split('vtb0908') === ['prefix' => 'VTB', 'digits' => '0908'] && RegNo::split('908') === ['prefix' => '', 'digits' => '908'] && RegNo::split('x1') === null);
$check('level is A, B, C or none', RegNo::level('VTA00617') === 'A' && RegNo::level('VTC1') === 'C' && RegNo::level('1234') === null);
$check('other spellings keep a typed prefix', \VetBoard\PmsAutofill::variants('VTA908') === ['VTA0908', 'VTA00908']);
$check('a plain number is tried with every prefix when wide', in_array('VTC00908', \VetBoard\PmsAutofill::variants('908'), true) && in_array('0908', \VetBoard\PmsAutofill::variants('908'), true));
$check('a plain number is not tried with prefixes when not wide', \VetBoard\PmsAutofill::variants('908', false) === ['0908', '00908']);
$check('not a number gives no spellings', \VetBoard\PmsAutofill::variants('abc') === []);

// Attendee pages go straight to the clean address. A link, redirect or QR URL that ends in .php costs a second
// request (Apache redirects it), and thousands of people use these pages at the same moment.
$root = dirname(__DIR__);
$attendeeFiles = ['public/events/attend.php', 'public/events/choice.php', 'public/events/register.php', 'public/events/quiz.php',
    'public/points/mylookup.php', 'public/account/forgot_password.php', 'public/account/reset_password.php', 'public/logout.php',
    'public/events/view.php', 'public/events/qr_print.php'];
$slow = [];
foreach ($attendeeFiles as $f) {
    foreach (file($root . '/' . $f) as $i => $line) {
        if (preg_match('~(Location: |href="|\$appUrl \. \'|fetch\(\')/(events/(attend|register|quiz|choice|lookup)|points/mylookup|login)\.php~', $line)) {
            $slow[] = $f . ':' . ($i + 1);
        }
    }
}
$check('attendee pages link and redirect to clean addresses (no .php hop)' . ($slow ? ' - ' . implode(', ', array_slice($slow, 0, 4)) : ''), $slow === []);
$check('a favicon exists, so browsers do not ask for it again and again', is_file($root . '/public/favicon.ico') && filesize($root . '/public/favicon.ico') > 100);
$check('the images and icons are cached by browsers for a week', str_contains((string) file_get_contents($root . '/public/.htaccess'), 'max-age=604800'));

// Content-Security-Policy.
use VetBoard\Csp;
$pol = Csp::policy('TESTNONCE');
$check('policy carries the request nonce for scripts and styles', substr_count($pol, "'nonce-TESTNONCE'") === 2);
$check('scripts are not allowed to run inline without the nonce', !preg_match("~script-src[^;]*'unsafe-(inline|eval)'~", $pol));
$check('nothing is allowed to be framed by another site or to submit forms elsewhere', str_contains($pol, "frame-ancestors 'self'") && str_contains($pol, "form-action 'self'") && str_contains($pol, "object-src 'none'"));
$check('violation reports are sent to our own endpoint', str_contains($pol, 'report-uri /csp_report'));
$check('two requests never share a nonce value pattern (16 random bytes, url-safe)', preg_match('~^[A-Za-z0-9_-]{22}$~', Csp::nonce()) === 1);
$check('the mode defaults to report-only and unknown values do not enforce', Csp::mode() === 'report-only');
$_ENV['CSP_MODE'] = 'enforce';  $enforce = Csp::mode();
$_ENV['CSP_MODE'] = 'nonsense'; $junk    = Csp::mode();
$_ENV['CSP_MODE'] = 'off';      $off     = Csp::mode();
unset($_ENV['CSP_MODE']);
$check('enforce and off are only used when asked for exactly', $enforce === 'enforce' && $junk === 'report-only' && $off === 'off');
$line = Csp::describeReport(['csp-report' => ['effective-directive' => 'script-src-elem', 'blocked-uri' => 'https://evil.example/x.js?secret=1', 'document-uri' => 'https://cpd.example/events/attend?token=0123456789abcdef', 'line-number' => 12]]);
$check('a report line names what was blocked and where', $line === '[csp] directive=script-src-elem blocked=https://evil.example/x.js page=/events/attend line=12');
$check('a report line never carries a query string or token', !str_contains((string) $line, 'secret') && !str_contains((string) $line, '0123456789abcdef'));
$check('an inline violation is labelled inline', str_contains((string) Csp::describeReport(['csp-report' => ['violated-directive' => 'script-src', 'blocked-uri' => '', 'document-uri' => 'https://x/y']]), 'blocked=inline'));
$check('an unusable report is ignored', Csp::describeReport(['hello' => 'world']) === null);
$tmp = tempnam(sys_get_temp_dir(), 'csprate'); $allowed = 0;
for ($i = 0; $i < 130; $i++) { if (Csp::allowReport(120, 600, $tmp)) { $allowed++; } }
$check('reports are limited per minute, and the limit resets', $allowed === 120 && Csp::allowReport(120, 660, $tmp));
@unlink($tmp);

// No inline script or style without the nonce, and no inline event handlers, anywhere in the pages.
$bare = []; $handlers = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/public', FilesystemIterator::SKIP_DOTS)) as $fi) {
    if ($fi->getExtension() !== 'php') { continue; }
    foreach (file($fi->getPathname()) as $i => $line2) {
        if (preg_match('~<script>|<style>~', $line2)) { $bare[] = substr($fi->getPathname(), strlen($root) + 1) . ':' . ($i + 1); }
        if (preg_match('~\son(click|change|submit|input|load|error|keyup|keydown|focus|blur|mouseover)="~', $line2)) { $handlers[] = substr($fi->getPathname(), strlen($root) + 1) . ':' . ($i + 1); }
    }
}
$check('every inline script and style block carries the nonce' . ($bare ? ' - ' . implode(', ', array_slice($bare, 0, 3)) : ''), $bare === []);
$check('no inline onclick/onchange/onsubmit handlers' . ($handlers ? ' - ' . implode(', ', array_slice($handlers, 0, 3)) : ''), $handlers === []);

// Late arrival: points off.
use VetBoard\LateArrival;
$check('no arrival on record means no reduction', LateArrival::deductionTenths(null) === 0);
$check('up to 44 minutes late costs nothing', LateArrival::deductionTenths(0) === 0 && LateArrival::deductionTenths(44) === 0);
$check('45 to 89 minutes late costs one point', LateArrival::deductionTenths(45) === 10 && LateArrival::deductionTenths(89) === 10);
$check('90 minutes late costs two points, 135 costs three', LateArrival::deductionTenths(90) === 20 && LateArrival::deductionTenths(135) === 30);
$check('arriving before the start costs nothing', LateArrival::deductionTenths(-30) === 0);

// Provider sheet: reading, tidying and refusing.
use VetBoard\CsvCell;
use VetBoard\MemberRef;
use VetBoard\ProviderSheet;
use VetBoard\ProviderSheetException;
$check('spreadsheet formulas in a downloaded file are neutralised', CsvCell::safe('=SUM(A1)') === "'=SUM(A1)" && CsvCell::safe('+1') === "'+1" && CsvCell::safe('@x') === "'@x" && CsvCell::safe('Jane') === 'Jane' && CsvCell::safe('') === '' && CsvCell::safe(5) === '5');
$check('plain and padded numbers are tidied', MemberRef::candidates('VTA 00177') === ['VTA00177'] && MemberRef::candidates('Vtc 02734') === ['VTC02734'] && MemberRef::candidates('2033') === ['2033']);
$check('a short prefixed number is padded and also tried as typed', MemberRef::candidates('VTA0413') === ['VTA00413', 'VTA0413']);
$check('text that is not a number gives no candidates', MemberRef::candidates('N/A') === [] && MemberRef::candidates('VB01592') === [] && MemberRef::candidates('') === []);
$check('the digits of a mistyped number are found', MemberRef::digits('VTV09257') === '9257' && MemberRef::digits('N/A') === null);

$tmp = sys_get_temp_dir() . '/cpd_sheet_' . bin2hex(random_bytes(4));
mkdir($tmp);
$makeCsv = static function (string $name, string $body) use ($tmp): string { file_put_contents($tmp . '/' . $name, $body); return $tmp . '/' . $name; };
$head = "Registration Number,CPD Provider,Day,Member Number,Member Name,Points\n";
$good = $makeCsv('good.csv', $head . "REG/CPD-A/0963/2026,KVPA,DAY 1,VTA00177,Someone Made Up,8\nREG/CPD-A/0963/2026,KVPA,DAY 2,2033,Another Person,7.5\n");
$parsed = ProviderSheet::parse($good, 'good.csv');
$check('a good sheet is read, one row per member per day', count($parsed['rows']) === 2 && $parsed['code'] === 'REG/CPD-A/0963/2026' && $parsed['rows'][1]['day'] === 2 && $parsed['rows'][1]['points'] === 7.5);
$check('names are never read into the result', !str_contains(json_encode($parsed), 'Someone'));
$refuse = static function (string $path, string $name): bool { try { ProviderSheet::parse($path, $name); return false; } catch (ProviderSheetException) { return true; } };
$check('a file with another extension is refused', $refuse($good, 'good.exe'));
$check('an empty file is refused', $refuse($makeCsv('empty.csv', ''), 'empty.csv'));
$check('a sheet without the needed columns is refused', $refuse($makeCsv('cols.csv', "A,B\n1,2\n"), 'cols.csv'));
$check('a binary file called .csv is refused', $refuse($makeCsv('bin.csv', "PK\x03\x04\0\0\0"), 'bin.csv'));
$check('a text file called .xlsx is refused', $refuse($makeCsv('fake.xlsx', $head . "x,y,1,2,3,4\n"), 'fake.xlsx'));
$check('two activity numbers in one sheet are refused', $refuse($makeCsv('mixed.csv', $head . "AAA,K,DAY 1,1068,N,8\nBBB,K,DAY 1,1069,N,8\n"), 'mixed.csv'));
$bad = ProviderSheet::parse($makeCsv('bad.csv', $head . "REG/X,K,DAY 1,1068,N,9\nREG/X,K,DAY 1,1069,N,7.25\nREG/X,K,DAY X,1070,N,8\nREG/X,K,DAY 1,,N,8\nREG/X,K,DAY 1,=1+1,N,8\nREG/X,K,DAY 1,1071,N,6.5\n"), 'bad.csv');
$check('bad rows are rejected with a reason and good rows kept', count($bad['rows']) === 2 && count($bad['rejected']) === 4);
$check('a formula in the member column is kept as plain text, never calculated', $bad['rows'][0]['ref'] === '=1+1');
$big = $head; for ($i = 0; $i < ProviderSheet::MAX_ROWS + 30; $i++) { $big .= "REG/X,K,DAY 1,1068,N,8\n"; }
$check('too many rows are refused', $refuse($makeCsv('big.csv', $big), 'big.csv'));

$book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$book->getActiveSheet()->fromArray([['Registration Number', 'Day', 'Member Number', 'Member Name', 'Points'], ['REG/X', 'DAY 1', 'VTA00177', 'Made Up', 8], ['REG/X', 'DAY 2', 1068, 'Made Up', 7.5], ['REG/X', 'DAY 2', 1069, 'Made Up', '=SUM(4,4)']]);
$xlsx = $tmp . '/good.xlsx';
(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($xlsx);
$px = ProviderSheet::parse($xlsx, 'good.xlsx');
$check('an Excel sheet is read, numbers as text', count($px['rows']) === 2 && $px['rows'][1]['ref'] === '1068' && count($px['rejected']) === 1);
$zipWith = static function (string $entry) use ($xlsx, $tmp): string {
    $copy = $tmp . '/with_' . md5($entry) . '.xlsx'; copy($xlsx, $copy);
    $z = new ZipArchive(); $z->open($copy); $z->addFromString($entry, 'x'); $z->close();
    return $copy;
};
$check('a workbook with macros is refused', $refuse($zipWith('xl/vbaProject.bin'), 'macro.xlsx'));
$check('a workbook linking to other files is refused', $refuse($zipWith('xl/externalLinks/externalLink1.xml'), 'links.xlsx'));
$check('an archive with an escaping path is refused', $refuse($zipWith('../evil.xml'), 'path.xlsx'));
$check('a zip that is not a workbook is refused', (function () use ($tmp, $refuse) { $f = $tmp . '/plain.xlsx'; $z = new ZipArchive(); $z->open($f, ZipArchive::CREATE); $z->addFromString('hello.txt', 'hi'); $z->close(); return $refuse($f, 'plain.xlsx'); })());
array_map('unlink', glob($tmp . '/*')); rmdir($tmp);

// Lockout against a real database (set TEST_DB_DSN, TEST_DB_USER, TEST_DB_PASS; skipped otherwise). Rolled back at the end.
$dsn = getenv('TEST_DB_DSN');
if ($dsn) {
    $pdo = new PDO($dsn, getenv('TEST_DB_USER') ?: null, getenv('TEST_DB_PASS') ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->beginTransaction();
    $af  = new \VetBoard\PmsAutofill(new \VetBoard\PmsClient('http://127.0.0.1:9', 'x', 1, 1), $pdo);
    for ($i = 0; $i < 5; $i++) { $af->failedTry('VTC99999', '10.0.0.1'); }
    $check('5 wrong tries lock that connection out for that number', $af->tooManyTries('VTC99999', '10.0.0.1'));
    $check('the real person on another connection is NOT locked out', !$af->tooManyTries('VTC99999', '10.0.0.2'));
    $check('the lock does not spread to another number', !$af->tooManyTries('VTC88888', '10.0.0.1'));
    for ($i = 0; $i < 40; $i++) { $af->failedTry('VTC77777', '10.1.' . intdiv($i, 4) . '.' . ($i % 4 + 1)); }
    $check('guessing one number from many connections still ends in a lock', $af->tooManyTries('VTC77777', '10.9.9.9'));
    $pdo->rollBack();
} else {
    echo "  skip lockout checks (no TEST_DB_DSN)\n";
}

echo $fail === 0 ? "All checks passed.\n" : "$fail check(s) failed.\n";
exit($fail === 0 ? 0 : 1);
