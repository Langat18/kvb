<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

/**
 * Sends an event's CPD points to KVB PMS.
 * Each practitioner is first matched against PMS, and the number PMS holds is the one sent.
 * Every attempt is recorded, and a practitioner already sent (or of unknown outcome) is never sent again.
 */
final class PmsPointsSender
{
    public const CHUNK          = 25;

    private PDO $pdo;
    private PmsClient $client;

    public function __construct(?PmsClient $client = null, ?PDO $pdo = null)
    {
        $this->pdo    = $pdo ?? Database::getInstance()->getPdo();
        $this->client = $client ?? new PmsClient(null, null, 8, 3);
    }

    public function enabled(): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT setting_value FROM integration_settings WHERE setting_key = :k');
            $stmt->execute([':k' => 'pms_points_send']);

            return $stmt->fetchColumn() === 'on';
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, array{pms_reg_no: ?string, status: string}> keyed by local reg_no */
    public function resolutions(array $regNos): array
    {
        if (!$regNos) {
            return [];
        }

        $in   = implode(',', array_fill(0, count($regNos), '?'));
        $stmt = $this->pdo->prepare("SELECT reg_no, pms_reg_no, status, detail FROM pms_resolutions WHERE reg_no IN ($in) AND checked_at > now() - CASE WHEN status = 'found' THEN interval '7 days' ELSE interval '1 day' END");
        $stmt->execute(array_values($regNos));

        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[$r['reg_no']] = $r;
        }

        return $out;
    }

    /**
     * Looks up the next few practitioners not yet checked. Returns how many still remain.
     * Called repeatedly by the page so no single request runs long.
     * A number PMS does not know is tried again in the other ways PMS may spell it (for example 0908 as 908 or VTA00908),
     * and a different spelling is accepted only when the name PMS holds matches ours.
     */
    public function resolve(array $regNos, int $limit = 30): int
    {
        $known   = $this->resolutions($regNos);
        $pending = array_values(array_diff($regNos, array_keys($known)));
        $batch   = array_slice($pending, 0, $limit);
        $replies = $this->client->registrations($batch);
        $save    = $this->pdo->prepare(
            'INSERT INTO pms_resolutions (reg_no, pms_reg_no, status, detail, checked_at) VALUES (:r, :p, :s, :d, now())
             ON CONFLICT (reg_no) DO UPDATE SET pms_reg_no = EXCLUDED.pms_reg_no, status = EXCLUDED.status, detail = EXCLUDED.detail, checked_at = now()'
        );

        $missing = [];
        foreach ($replies as $reg => $r) {
            if ($r['status'] === PmsClient::NOT_FOUND) {
                $missing[] = (string) $reg;
            }
        }

        // Who we hold under each number, so a number PMS knows for a different person is not trusted blindly.
        $mine = [];
        if ($batch) {
            $inB = implode(',', array_fill(0, count($batch), '?'));
            $stB = $this->pdo->prepare("SELECT reg_no, name, id_number FROM participants WHERE reg_no IN ($inB)");
            $stB->execute(array_values($batch));
            foreach ($stB->fetchAll() as $p) {
                $mine[$p['reg_no']] = $p;
            }
        }

        $alt   = [];
        $local = [];
        if ($missing) {
            $in = implode(',', array_fill(0, count($missing), '?'));
            $st = $this->pdo->prepare("SELECT reg_no, name, id_number FROM participants WHERE reg_no IN ($in)");
            $st->execute($missing);
            foreach ($st->fetchAll() as $p) {
                $local[$p['reg_no']] = $p;
            }

            $want = [];
            foreach ($missing as $reg) {
                foreach (self::spellings($reg) as $c) {
                    $want[$c] = true;
                }
            }
            $alt = $want ? $this->client->registrations(array_map('strval', array_keys($want))) : [];
        }

        $ready   = $this->suggestionsReady();
        $suggest = $ready ? $this->pdo->prepare(
            'INSERT INTO pms_suggestions (reg_no, candidate, pms_name, name_match, id_state) VALUES (:r, :c, :n, :m, :i)
             ON CONFLICT (reg_no, candidate) DO UPDATE SET pms_name = EXCLUDED.pms_name, name_match = EXCLUDED.name_match, id_state = EXCLUDED.id_state'
        ) : null;
        $approved = $ready ? $this->pdo->prepare("SELECT candidate FROM pms_suggestions WHERE reg_no = :r AND status = 'approved' LIMIT 1") : null;

        $saved = 0;
        foreach ($replies as $reg => $r) {
            $reg = (string) $reg;
            if ($r['status'] === PmsClient::UNAVAILABLE) {
                continue;
            }

            $pmsReg = null;
            $detail = null;

            if ($r['status'] === PmsClient::FOUND) {
                // PMS answered for this number; if it does not echo one back, the number we asked for is the one to send.
                $pmsReg = strtoupper(trim((string) ($r['data']['reg_number'] ?? ''))) ?: strtoupper(trim($reg));

                // PMS knows this number, but for a person whose ID (or name, when PMS holds no ID) is not ours.
                // Nothing is sent until staff review it: the points may belong to someone who typed a wrong number.
                $me = $mine[$reg] ?? null;
                if ($me && self::conflicts((string) $me['name'], (string) $me['id_number'], (array) $r['data'])) {
                    if ($approved) {
                        $approved->execute([':r' => $reg]);
                    }
                    if ($approved && ($c = $approved->fetchColumn()) !== false) {
                        $pmsReg = (string) $c;
                        $detail = 'Approved by staff';
                    } else {
                        if ($suggest) {
                            $suggest->execute([
                                ':r' => $reg,
                                ':c' => $pmsReg,
                                ':n' => substr(PmsAutofill::fullName((array) $r['data']), 0, 255),
                                ':m' => self::sameName((string) $me['name'], (array) $r['data']) ? 'true' : 'false',
                                ':i' => self::idState((string) $me['id_number'], PmsAutofill::idFrom((array) $r['data'])),
                            ]);
                        }
                        $pmsReg = null;
                        $detail = 'PMS holds this number for a different person (ID does not match). Review before sending';
                    }
                }
            } else {
                if ($approved) {
                    $approved->execute([':r' => $reg]);
                }
                if ($approved && ($c = $approved->fetchColumn()) !== false) {
                    $pmsReg = (string) $c;
                    $detail = 'Approved by staff';
                } else {
                    $n = 0;
                    foreach (self::spellings($reg) as $c) {
                        $a = $alt[$c] ?? null;
                        if ($suggest && $a && $a['status'] === PmsClient::FOUND) {
                            $d = (array) $a['data'];
                            $suggest->execute([
                                ':r' => $reg,
                                ':c' => strtoupper(trim((string) ($d['reg_number'] ?? ''))) ?: $c,
                                ':n' => substr(PmsAutofill::fullName($d), 0, 255),
                                ':m' => self::sameName((string) ($local[$reg]['name'] ?? ''), $d) ? 'true' : 'false',
                                ':i' => self::idState((string) ($local[$reg]['id_number'] ?? ''), PmsAutofill::idFrom($d)),
                            ]);
                            $n++;
                        }
                    }
                    $detail = substr((string) ($r['message'] ?? 'Not found') . ($n ? '. ' . $n . ' possible match(es) to review' : ''), 0, 200);
                }
            }

            $save->execute([':r' => $reg, ':p' => $pmsReg, ':s' => $pmsReg !== null ? 'found' : 'not_found', ':d' => $detail]);
            $saved++;
        }

        return count($pending) - $saved;
    }

    /** False until the suggestions table (migration 044) exists, so the page still works without it. */
    private function suggestionsReady(): bool
    {
        static $ready = null;

        return $ready ??= (bool) $this->pdo->query("SELECT to_regclass('public.pms_suggestions') IS NOT NULL")->fetchColumn();
    }

    /** True when PMS's record for this number is not the person we hold: both IDs known and different, or no PMS ID and a different name. */
    private static function conflicts(string $localName, string $localId, array $pms): bool
    {
        $theirs = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', PmsAutofill::idFrom($pms)));
        $ours   = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $localId));

        if ($theirs !== '' && $ours !== '') {
            return $theirs !== $ours;
        }

        return !self::sameName($localName, $pms);
    }

    private static function idState(string $local, string $pms): string
    {
        $local = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $local));

        if ($pms === '' || $local === '') {
            return 'none';
        }

        return $local === $pms ? 'match' : (substr($local, 0, 4) === substr($pms, 0, 4) ? 'partial' : 'differs');
    }

    /** @return array<string, list<array{candidate: string, pms_name: string, name_match: bool, id_state: string}>> pending suggestions by local reg_no */
    public function suggestions(array $regNos): array
    {
        if (!$regNos || !$this->suggestionsReady()) {
            return [];
        }

        $in = implode(',', array_fill(0, count($regNos), '?'));
        $st = $this->pdo->prepare("SELECT reg_no, candidate, pms_name, name_match, id_state FROM pms_suggestions WHERE status = 'pending' AND reg_no IN ($in) ORDER BY reg_no, candidate");
        $st->execute(array_values($regNos));

        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[$r['reg_no']][] = ['candidate' => $r['candidate'], 'pms_name' => (string) $r['pms_name'], 'name_match' => (bool) $r['name_match'], 'id_state' => $r['id_state']];
        }

        return $out;
    }

    /**
     * Accepts the chosen suggestions ("local>candidate"). Only suggestions that exist and are still pending are applied.
     * @return array{approved: int, skipped: int} skipped = the PMS number already stands for another practitioner
     */
    public function approve(array $pairs, ?int $staffId): array
    {
        if (!$this->suggestionsReady()) {
            return ['approved' => 0, 'skipped' => 0];
        }

        $n   = 0;
        $skip = 0;
        $taken = $this->pdo->prepare("SELECT 1 FROM pms_resolutions WHERE pms_reg_no = :c AND reg_no <> :r AND status = 'found' LIMIT 1");
        $get = $this->pdo->prepare("SELECT 1 FROM pms_suggestions WHERE reg_no = :r AND candidate = :c AND status = 'pending'");
        $set = $this->pdo->prepare("UPDATE pms_suggestions SET status = 'approved', decided_by = :s, decided_at = now() WHERE reg_no = :r AND candidate = :c");
        $res = $this->pdo->prepare(
            "INSERT INTO pms_resolutions (reg_no, pms_reg_no, status, detail, checked_at) VALUES (:r, :c, 'found', 'Approved by staff', now())
             ON CONFLICT (reg_no) DO UPDATE SET pms_reg_no = EXCLUDED.pms_reg_no, status = 'found', detail = 'Approved by staff', checked_at = now()"
        );

        $this->pdo->beginTransaction();
        try {
            foreach ($pairs as $pair) {
                [$r, $c] = array_pad(explode('>', (string) $pair, 2), 2, '');
                $get->execute([':r' => $r, ':c' => $c]);
                if ($get->fetchColumn() === false) {
                    continue;
                }
                $taken->execute([':c' => $c, ':r' => $r]);
                if ($taken->fetchColumn() !== false) {
                    $skip++;
                    continue;
                }
                // Only one candidate can stand for a person.
                $this->pdo->prepare("UPDATE pms_suggestions SET status = 'pending', decided_by = NULL, decided_at = NULL WHERE reg_no = :r AND status = 'approved'")->execute([':r' => $r]);
                $set->execute([':s' => $staffId, ':r' => $r, ':c' => $c]);
                $res->execute([':r' => $r, ':c' => $c]);
                $n++;
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['approved' => $n, 'skipped' => $skip];
    }

    /**
     * Staff type a PMS number for someone not found. If PMS has it, it is listed as a possible match with the evidence.
     * @return array{ok: bool, message: string}
     */
    public function suggestOne(string $reg, string $candidate): array
    {
        $candidate = strtoupper(trim($candidate));

        if (!$this->suggestionsReady()) {
            return ['ok' => false, 'message' => 'The database update for this feature has not been applied yet.'];
        }

        if (!preg_match('/^[A-Z0-9\-]{3,12}$/', $candidate)) {
            return ['ok' => false, 'message' => 'That does not look like a registration number.'];
        }

        $st = $this->pdo->prepare("SELECT p.name, p.id_number FROM pms_resolutions r JOIN participants p ON p.reg_no = r.reg_no WHERE r.reg_no = :r AND r.status = 'not_found'");
        $st->execute([':r' => $reg]);
        $me = $st->fetch();

        if (!$me) {
            return ['ok' => false, 'message' => 'This practitioner is not on the not-in-PMS list.'];
        }

        $reply = $this->client->registration($candidate);

        if ($reply['status'] === PmsClient::UNAVAILABLE) {
            return ['ok' => false, 'message' => 'PMS did not answer. Try again in a moment.'];
        }

        if ($reply['status'] === PmsClient::NOT_FOUND) {
            return ['ok' => false, 'message' => 'PMS has no registration ' . $candidate . '.'];
        }

        $d = (array) $reply['data'];
        $this->pdo->prepare(
            'INSERT INTO pms_suggestions (reg_no, candidate, pms_name, name_match, id_state) VALUES (:r, :c, :n, :m, :i)
             ON CONFLICT (reg_no, candidate) DO UPDATE SET pms_name = EXCLUDED.pms_name, name_match = EXCLUDED.name_match, id_state = EXCLUDED.id_state'
        )->execute([
            ':r' => $reg,
            ':c' => strtoupper(trim((string) ($d['reg_number'] ?? ''))) ?: $candidate,
            ':n' => substr(PmsAutofill::fullName($d), 0, 255),
            ':m' => self::sameName((string) $me['name'], $d) ? 'true' : 'false',
            ':i' => self::idState((string) $me['id_number'], PmsAutofill::idFrom($d)),
        ]);

        return ['ok' => true, 'message' => 'Found. Review it below.'];
    }

    /** Other ways PMS may hold the same number. */
    private static function spellings(string $reg): array
    {
        return PmsAutofill::variants($reg, true);
    }

    private static function sameName(string $local, array $pms): bool
    {
        $tok = static fn(string $v): array => array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($v)) ?: [], static fn($t) => strlen($t) > 1));
        $a   = $tok($local);
        $b   = $tok(trim(($pms['first_name'] ?? '') . ' ' . ($pms['last_name'] ?? '') . ' ' . ($pms['surname'] ?? '')));

        if (!$a || !$b) {
            return false;
        }

        $common = count(array_intersect($a, $b));

        return $common >= min(2, count($a), count($b));
    }

    /** Forgets "not found" answers for these people so they are looked up again. */
    public function recheck(array $regNos): void
    {
        if ($regNos) {
            $in = implode(',', array_fill(0, count($regNos), '?'));
            $this->pdo->prepare("DELETE FROM pms_resolutions WHERE status = 'not_found' AND reg_no IN ($in)")->execute(array_values($regNos));
            if ($this->suggestionsReady()) {
                $this->pdo->prepare("DELETE FROM pms_suggestions WHERE status = 'pending' AND reg_no IN ($in)")->execute(array_values($regNos));
            }
        }
    }

    /**
     * Serial PMS stores for each upload line. Its column is short (10 characters is known to work), so the usual
     * CPD-<event>-<number> is kept only when it fits; otherwise the VT prefix is dropped (VTA00617 becomes A00617).
     */
    public static function recordSn(int $eventId, string $reg): string
    {
        $long = 'CPD-' . $eventId . '-' . $reg;
        if (strlen($long) <= 10) {
            return $long;
        }

        return $eventId . '-' . (str_starts_with($reg, 'VT') ? substr($reg, 2) : $reg);
    }

    /** @return array<string, array{status: string, response: ?string, created_at: string}> latest live row per reg_no */
    public function sentFor(int $eventId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT ON (reg_no) reg_no, status, response, created_at
             FROM pms_points_sends WHERE event_id = :e ORDER BY reg_no, (status <> 'failed') DESC, id DESC"
        );
        $stmt->execute([':e' => $eventId]);

        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[$r['reg_no']] = $r;
        }

        return $out;
    }

    /**
     * @param list<array{reg_no: string, pms_reg_no: string, points: float, hours: float}> $items
     * @return array{sent: int, failed: int, uncertain: int, message: string}
     */
    public function send(int $eventId, string $activityNumber, string $date, string $title, string $provider, array $items, ?int $staffId): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'uncertain' => 0, 'message' => ''];

        // One send per event at a time, so two staff pressing Send together cannot both pass the duplicate checks.
        $lock = $this->pdo->prepare('SELECT pg_try_advisory_lock(7301, :e)');
        $lock->execute([':e' => $eventId]);
        if (!(bool) $lock->fetchColumn()) {
            $result['message'] = 'Another send for this event is already running. Wait for it to finish, then check the list again.';

            return $result;
        }

        try {
            return $this->sendLocked($eventId, $activityNumber, $date, $title, $provider, $items, $staffId, $result);
        } finally {
            $this->pdo->prepare('SELECT pg_advisory_unlock(7301, :e)')->execute([':e' => $eventId]);
        }
    }

    /** @return array{sent: int, failed: int, uncertain: int, message: string} */
    private function sendLocked(int $eventId, string $activityNumber, string $date, string $title, string $provider, array $items, ?int $staffId, array $result): array
    {
        // Virtual points are never sent before the provider check, whatever list the caller built.
        $awaiting = array_flip((new ProviderClearance($this->pdo))->awaiting($eventId));
        $items    = array_values(array_filter($items, static fn($it) => !isset($awaiting[$it['reg_no']])));

        $batch  = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $num    = static fn(float $v) => fmod($v, 1.0) === 0.0 ? (int) $v : round($v, 2);

        // Two practitioners must never end up on the same PMS number: PMS does not de-duplicate and would credit it twice.
        $live = $this->pdo->prepare("SELECT pms_reg_no FROM pms_points_sends WHERE event_id = :e AND status <> 'failed'");
        $live->execute([':e' => $eventId]);
        $used  = array_flip($live->fetchAll(\PDO::FETCH_COLUMN));
        $items = array_values(array_filter($items, static function ($it) use (&$used) {
            if (isset($used[$it['pms_reg_no']])) {
                return false;
            }
            $used[$it['pms_reg_no']] = true;

            return true;
        }));

        foreach (array_chunk($items, self::CHUNK) as $chunk) {
            // Reserve the rows first. The unique index refuses anyone already sent or of unknown outcome.
            $ids    = [];
            $insert = $this->pdo->prepare(
                "INSERT INTO pms_points_sends (event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, batch_ref, sent_by)
                 VALUES (:e, :r, :p, :a, :pt, :h, 'pending', :b, :s)
                 ON CONFLICT DO NOTHING RETURNING id"
            );
            $records = [];
            $rowOf   = [];

            foreach ($chunk as $it) {
                $insert->execute([
                    ':e' => $eventId, ':r' => $it['reg_no'], ':p' => $it['pms_reg_no'], ':a' => $activityNumber,
                    ':pt' => $it['points'], ':h' => $it['hours'], ':b' => $batch, ':s' => $staffId,
                ]);
                $id = $insert->fetchColumn();
                if ($id === false) {
                    continue;
                }

                $ids[]                    = (int) $id;
                $rowOf[$it['pms_reg_no']] = (int) $id;
                $records[]                = [
                    'record_sn'        => self::recordSn($eventId, (string) $it['reg_no']),
                    'kvb_reg_number'   => $it['pms_reg_no'],
                    'activity_number'  => $activityNumber,
                    'activity_title'   => $title,
                    'date_of_activity' => $date,
                    'cpd_hours'        => $num($it['hours']),
                    'cpd_points'       => $num($it['points']),
                ];
            }

            if (!$records) {
                continue;
            }

            $reply = $this->client->uploadPoints($records, $provider);
            [$sent, $failed, $unsure, $note] = $this->interpret($reply, $rowOf, count($records));

            $upd = $this->pdo->prepare('UPDATE pms_points_sends SET status = :s, response = :r, updated_at = now() WHERE id = :id');
            foreach ($rowOf as $pmsReg => $id) {
                $state = isset($failed[$pmsReg]) ? 'failed' : (isset($unsure[$pmsReg]) ? 'uncertain' : 'sent');
                $upd->execute([':s' => $state, ':r' => $failed[$pmsReg] ?? ($unsure[$pmsReg] ?? $note), ':id' => $id]);
                $result[$state === 'sent' ? 'sent' : $state]++;
            }

            $result['message'] = $note;
        }

        return $result;
    }

    /**
     * Reads PMS's reply for one batch.
     * @return array{0: array, 1: array<string,string>, 2: array<string,string>, 3: string} [sent, failed by pms reg, uncertain by pms reg, note]
     */
    public static function interpret(array $reply, array $rowOf, int $count): array
    {
        $failed = [];
        $unsure = [];

        if (in_array($reply['http'], [401, 403], true)) {
            // The token was refused, so nothing was credited and a retry is safe once the token is fixed.
            foreach (array_keys($rowOf) as $reg) {
                $failed[(string) $reg] = PmsMessage::explain((string) ($reply['message'] ?? ''), (int) $reply['http']);
            }

            return [[], $failed, $unsure, PmsMessage::explain((string) ($reply['message'] ?? ''), (int) $reply['http'])];
        }

        if ($reply['status'] !== PmsClient::FOUND) {
            // No clear answer: PMS may or may not have credited these, so they are held, never retried blindly.
            $why = PmsMessage::explain((string) ($reply['message'] ?? ''), (int) ($reply['http'] ?? 0));
            foreach (array_keys($rowOf) as $reg) {
                $unsure[(string) $reg] = $why;
            }

            return [[], $failed, $unsure, $why];
        }

        $json = $reply['json'];
        $d    = is_array($json['data'] ?? null) ? $json['data'] : [];
        $errs = $json['errors'] ?? $d['errors'] ?? [];
        $proc = $json['processed'] ?? $d['processed'] ?? null;
        $rawNote = (string) ($reply['message'] ?? '');
        $note    = '';

        foreach (is_array($errs) ? $errs : [] as $e) {
            $reg = strtoupper(trim((string) ($e['registration_number'] ?? $e['kvb_reg_number'] ?? '')));
            if ($reg !== '' && isset($rowOf[$reg])) {
                $failed[$reg] = PmsMessage::explain((string) ($e['message'] ?? 'Rejected by PMS'), (int) $reply['http']);
            }
        }

        if (($json['success'] ?? false) !== true && $proc === null && !$failed) {
            // The whole batch was refused. How sure we are that nothing was credited depends on the reason.
            $note = PmsMessage::explain($rawNote !== '' ? $rawNote : 'Batch refused by PMS', (int) $reply['http']);
            // If PMS stopped on an internal error part way, some records may already be stored: hold them, never retry blindly.
            $inside = PmsMessage::failedInsideBatch($rawNote, (int) $reply['http']);
            foreach (array_keys($rowOf) as $reg) {
                if ($inside) {
                    $unsure[(string) $reg] = $note;
                } else {
                    $failed[(string) $reg] = $note;
                }
            }

            return [[], $failed, $unsure, $note];
        }

        if ($proc !== null && (int) $proc + count($failed) !== $count) {
            // The counts do not add up, so the outcome of the unlisted rows is not certain.
            foreach (array_keys($rowOf) as $reg) {
                if (!isset($failed[(string) $reg])) {
                    $unsure[(string) $reg] = 'PMS did not confirm every record in this batch, so the outcome is not known. Check PMS before sending these again.';
                }
            }
        }

        if ($note === '') {
            $note = (string) (reset($failed) ?: (reset($unsure) ?: ''));
        }

        return [[], $failed, $unsure, $note];
    }

    /** Lets staff retry rows held as uncertain after they have checked PMS. */
    public function releaseUncertain(int $eventId): int
    {
        $stmt = $this->pdo->prepare("UPDATE pms_points_sends SET status = 'failed', response = 'Released by staff for retry', updated_at = now() WHERE event_id = :e AND status = 'uncertain'");
        $stmt->execute([':e' => $eventId]);

        return $stmt->rowCount();
    }
}
