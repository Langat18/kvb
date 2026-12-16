<?php

declare(strict_types=1);

namespace VetBoard;

use DateTimeImmutable;
use PDO;

/**
 * Compares a provider's attendance sheet with the points held for virtual attendees.
 * Reading and comparing never change any points.
 */
final class ProviderCheck
{
    public const UPLOADS_PER_HOUR = 20;
    private const KEEP_DAYS       = 90;

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getPdo();
    }

    /** The calendar date of "Day n" of the event, or null when the event does not last that long. */
    public static function dayDate(array $event, int $dayNo): ?string
    {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $event['start_date'], 0, 10));
        $end   = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $event['end_date'], 0, 10));
        if ($start === false || $end === false || $dayNo < 1) {
            return null;
        }

        $date = $start->modify('+' . ($dayNo - 1) . ' days');

        return $date <= $end ? $date->format('Y-m-d') : null;
    }

    public static function sameActivity(string $sheetCode, ?string $eventCode): bool
    {
        $a = strtoupper(trim($sheetCode));

        return $a !== '' && $a === strtoupper(trim((string) $eventCode));
    }

    public function tooManyRecent(int $staffId): bool
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM provider_uploads WHERE uploaded_by = :s AND created_at > now() - interval '1 hour'");
        $stmt->execute([':s' => $staffId]);

        return (int) $stmt->fetchColumn() >= self::UPLOADS_PER_HOUR;
    }

    /**
     * Saves what the sheet said and matches each member number to a registered person.
     *
     * @param array{code: string, rows: list<array{row: int, ref: string, day: int, points: float}>, rejected: list<array>} $parsed
     */
    public function store(array $event, ?int $staffId, string $sha256, string $fileName, array $parsed): int
    {
        $eventId    = (int) $event['id'];
        $registered = $this->registeredNumbers($eventId);

        $usable   = [];
        $outside  = 0;
        foreach ($parsed['rows'] as $row) {
            if (self::dayDate($event, $row['day']) === null) {
                $outside++;
                continue;
            }
            $usable[] = $row;
        }

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $this->pdo->exec("DELETE FROM provider_uploads WHERE created_at < now() - interval '" . self::KEEP_DAYS . " days'");

            $stmt = $this->pdo->prepare(
                'INSERT INTO provider_uploads (event_id, uploaded_by, file_sha256, file_name, sheet_code, row_count, rejected_count)
                 VALUES (:event, :staff, :sha, :name, :code, :rows, :rejected) RETURNING id'
            );
            $stmt->execute([
                ':event'    => $eventId,
                ':staff'    => $staffId,
                ':sha'      => $sha256,
                ':name'     => mb_substr(preg_replace('/[^A-Za-z0-9._ -]/', '_', basename($fileName)) ?? 'sheet', 0, 120),
                ':code'     => mb_substr($parsed['code'], 0, 60),
                ':rows'     => count($usable),
                ':rejected' => count($parsed['rejected']) + $outside,
            ]);
            $uploadId = (int) $stmt->fetchColumn();

            $insert = $this->pdo->prepare(
                'INSERT INTO provider_upload_rows (upload_id, row_no, member_ref, day_no, file_points, reg_no) VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($usable as $row) {
                $insert->execute([$uploadId, $row['row'], $row['ref'], $row['day'], number_format($row['points'], 1, '.', ''), $this->match($row['ref'], $registered)]);
            }

            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $uploadId;
    }

    public function find(int $uploadId, int $eventId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.*, s.name AS staff_name FROM provider_uploads u LEFT JOIN staff s ON s.id = u.uploaded_by WHERE u.id = :id AND u.event_id = :event'
        );
        $stmt->execute([':id' => $uploadId, ':event' => $eventId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Removes an upload that changed nothing. One that points were applied from, or that completed the check, is kept
     * as the record of why those points exist.
     *
     * @return array{ok: bool, message: string}
     */
    public function remove(int $uploadId, int $eventId): array
    {
        if ($this->find($uploadId, $eventId) === null) {
            return ['ok' => false, 'message' => 'That check no longer exists.'];
        }

        $stmt = $this->pdo->prepare(
            'DELETE FROM provider_uploads u WHERE u.id = :id AND u.event_id = :event
               AND NOT EXISTS (SELECT 1 FROM points_ledger pl WHERE pl.provider_upload_id = u.id)
               AND NOT EXISTS (SELECT 1 FROM provider_clearances c WHERE c.upload_id = u.id)'
        );
        $stmt->execute([':id' => $uploadId, ':event' => $eventId]);

        return $stmt->rowCount() === 1
            ? ['ok' => true, 'message' => 'Check removed.']
            : ['ok' => false, 'message' => 'Points were applied from this check, so it is kept as the record.'];
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $eventId, int $limit = 25): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.file_name, u.row_count, u.created_at, s.name AS staff_name,
                    (EXISTS (SELECT 1 FROM points_ledger pl WHERE pl.provider_upload_id = u.id)
                     OR EXISTS (SELECT 1 FROM provider_clearances c WHERE c.upload_id = u.id)) AS in_use
             FROM provider_uploads u LEFT JOIN staff s ON s.id = u.uploaded_by
             WHERE u.event_id = :event ORDER BY u.id DESC LIMIT ' . (int) $limit
        );
        $stmt->execute([':event' => $eventId]);

        return $stmt->fetchAll();
    }

    /**
     * Numbers in the sheet that matched nobody, one line per number, with the one registered person it most likely means.
     *
     * @return list<array{ref: string, rows: int, suggestion: ?string, suggestion_name: ?string, pms_status: ?string, pms_reg_no: ?string, pms_name: ?string, pms_note: ?string}>
     */
    public function unmatched(int $uploadId, int $eventId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT member_ref, COUNT(*) AS rows, MAX(pms_status) AS pms_status, MAX(pms_reg_no) AS pms_reg_no, MAX(pms_name) AS pms_name, MAX(pms_note) AS pms_note
             FROM provider_upload_rows
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto' GROUP BY member_ref ORDER BY member_ref"
        );
        $stmt->execute([':u' => $uploadId]);

        $registered = $this->registeredNumbers($eventId);
        $name       = $this->pdo->prepare('SELECT name FROM participants WHERE reg_no = :reg');
        $out        = [];
        foreach ($stmt->fetchAll() as $r) {
            $suggestion = $this->suggest((string) $r['member_ref'], $registered);
            $personName = null;
            if ($suggestion !== null) {
                $name->execute([':reg' => $suggestion]);
                $personName = ($found = $name->fetchColumn()) === false ? null : (string) $found;
            }
            $out[] = [
                'ref' => (string) $r['member_ref'], 'rows' => (int) $r['rows'], 'suggestion' => $suggestion, 'suggestion_name' => $personName,
                'pms_status' => $r['pms_status'], 'pms_reg_no' => $r['pms_reg_no'], 'pms_name' => $r['pms_name'], 'pms_note' => $r['pms_note'],
            ];
        }

        return $out;
    }

    /** @return array{ok: bool, message: string} */
    public function resolve(int $uploadId, int $eventId, string $ref, string $action): array
    {
        $registered = $this->registeredNumbers($eventId);

        if ($action === 'skip') {
            $set = "resolution = 'skipped'";
            $reg = null;
        } elseif ($action === 'use') {
            $reg = $this->suggest($ref, $registered);
            if ($reg === null) {
                return ['ok' => false, 'message' => 'There is no registered person to use for that number.'];
            }
            $set = "reg_no = :reg, resolution = 'chosen'";
        } else {
            return ['ok' => false, 'message' => 'Choose Use or Skip.'];
        }

        $stmt = $this->pdo->prepare(
            "UPDATE provider_upload_rows SET $set WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto'"
        );
        $params = [':u' => $uploadId, ':ref' => $ref];
        if ($reg !== null) {
            $params[':reg'] = $reg;
        }
        $stmt->execute($params);

        return $stmt->rowCount() > 0
            ? ['ok' => true, 'message' => $action === 'skip' ? 'Left out.' : 'Matched to ' . $reg . '.']
            : ['ok' => false, 'message' => 'That number was already dealt with.'];
    }

    /** Leaves out every number that is still unmatched. Returns how many numbers were left out. */
    public function skipAll(int $uploadId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE provider_upload_rows SET resolution = 'skipped'
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto'
             RETURNING member_ref"
        );
        $stmt->execute([':u' => $uploadId]);

        return count(array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Matches a number to a person the staff member names, who must be registered for this event. @return array{ok: bool, message: string} */
    public function resolveTo(int $uploadId, int $eventId, string $ref, string $regNo): array
    {
        $regNo = strtoupper(trim($regNo));
        if ($regNo === '' || !isset($this->registeredNumbers($eventId)[$regNo])) {
            return ['ok' => false, 'message' => 'That number is not registered for this event.'];
        }

        $stmt = $this->pdo->prepare(
            "UPDATE provider_upload_rows SET reg_no = :reg, resolution = 'chosen'
             WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto'"
        );
        $stmt->execute([':reg' => $regNo, ':u' => $uploadId, ':ref' => $ref]);

        return $stmt->rowCount() > 0
            ? ['ok' => true, 'message' => 'Matched to ' . $regNo . '.']
            : ['ok' => false, 'message' => 'That number was already dealt with.'];
    }

    /** @param list<string> $regNos @return array<string, string> */
    public function names(array $regNos): array
    {
        if ($regNos === []) {
            return [];
        }

        $regNos = array_values(array_unique($regNos));
        $stmt   = $this->pdo->prepare('SELECT reg_no, name FROM participants WHERE reg_no IN (' . implode(',', array_fill(0, count($regNos), '?')) . ')');
        $stmt->execute($regNos);

        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** People of this event whose points were already sent to PMS. @return array<string, true> */
    public function sentToPms(int $eventId): array
    {
        $stmt = $this->pdo->prepare("SELECT DISTINCT reg_no FROM pms_points_sends WHERE event_id = :event AND status NOT IN ('failed', 'retracted')");
        $stmt->execute([':event' => $eventId]);

        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** Changes this sheet has already made. @return list<array{reg_no: string, name: string, day: string, points: float, reason: string}> */
    public function adjustments(int $uploadId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pl.reg_no, COALESCE(p.name, '') AS name, pl.bonus_date::text AS day, pl.points, pl.reason
             FROM points_ledger pl LEFT JOIN participants p ON p.reg_no = pl.reg_no
             WHERE pl.provider_upload_id = :u AND pl.kind = 'provider_adjustment'
             ORDER BY p.name, pl.reg_no, pl.bonus_date"
        );
        $stmt->execute([':u' => $uploadId]);

        return array_map(static fn(array $r): array => ['reg_no' => $r['reg_no'], 'name' => $r['name'], 'day' => $r['day'], 'points' => (float) $r['points'], 'reason' => $r['reason']], $stmt->fetchAll());
    }

    /** Matches numbers that have become registered since the upload, for example after staff registered the person. Returns how many numbers were matched. */
    public function rematch(int $uploadId, int $eventId): int
    {
        $registered = $this->registeredNumbers($eventId);
        $pending    = $this->pdo->prepare("SELECT DISTINCT member_ref FROM provider_upload_rows WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto'");
        $pending->execute([':u' => $uploadId]);
        $update = $this->pdo->prepare("UPDATE provider_upload_rows SET reg_no = :reg WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto'");

        $matched = 0;
        foreach ($pending->fetchAll(PDO::FETCH_COLUMN) as $ref) {
            $reg = $this->match((string) $ref, $registered);
            if ($reg !== null) {
                $update->execute([':reg' => $reg, ':u' => $uploadId, ':ref' => $ref]);
                $matched++;
            }
        }

        return $matched;
    }

    /** Keeps one of the figures the sheet gives a person for a day and sets the others aside. */
    public function chooseFigure(int $uploadId, string $regNo, int $dayNo, float $points): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE provider_upload_rows SET resolution = 'skipped'
             WHERE upload_id = :u AND reg_no = :reg AND day_no = :day AND file_points <> :points AND resolution <> 'skipped'"
        );
        $stmt->execute([':u' => $uploadId, ':reg' => $regNo, ':day' => $dayNo, ':points' => number_format($points, 1, '.', '')]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Sheet against system, per person per day, for people who attended virtually (or have no sign-in that day).
     * People with an on-site sign-in that day are never compared.
     *
     * @return array{rows: list<array<string, mixed>>, agree: int, add: int, reduce: int, not_in_sheet: list<array<string, mixed>>, onsite: int, ambiguous: int, conflicts: list<array<string, mixed>>}
     */
    public function compare(int $uploadId, array $event): array
    {
        $eventId = (int) $event['id'];

        $stmt = $this->pdo->prepare(
            "SELECT reg_no, day_no, MIN(file_points) AS low, MAX(file_points) AS high
             FROM provider_upload_rows
             WHERE upload_id = :u AND reg_no IS NOT NULL AND resolution <> 'skipped'
             GROUP BY reg_no, day_no ORDER BY reg_no, day_no"
        );
        $stmt->execute([':u' => $uploadId]);
        $fileRows = $stmt->fetchAll();

        $held   = $this->heldByDay($eventId);
        $method = $this->methodByDay($eventId);

        $result = ['rows' => [], 'agree' => 0, 'add' => 0, 'reduce' => 0, 'not_in_sheet' => [], 'onsite' => 0, 'ambiguous' => 0, 'conflicts' => []];
        $seen   = [];
        $days   = [];

        foreach ($fileRows as $r) {
            $date = self::dayDate($event, (int) $r['day_no']);
            if ($date === null) {
                continue;
            }

            $key        = $r['reg_no'] . '|' . $date;
            $seen[$key] = true;
            $days[$date] = true;

            if (Points::tenths($r['low']) !== Points::tenths($r['high'])) {
                $result['ambiguous']++;
                $result['conflicts'][] = ['reg_no' => $r['reg_no'], 'day_no' => (int) $r['day_no'], 'date' => $date, 'low' => Points::tenths($r['low']) / 10.0, 'high' => Points::tenths($r['high']) / 10.0];
                continue;
            }
            if (($method[$key] ?? null) === 'onsite') {
                $result['onsite']++;
                continue;
            }

            $system = $held[$key] ?? 0;
            $file   = Points::tenths($r['high']);
            $diff   = $file - $system;

            if ($diff === 0) {
                $result['agree']++;
                continue;
            }

            $result[$diff > 0 ? 'add' : 'reduce']++;
            $result['rows'][] = ['reg_no' => $r['reg_no'], 'day_no' => (int) $r['day_no'], 'date' => $date, 'system' => $system / 10.0, 'file' => $file / 10.0, 'change' => $diff / 10.0, 'kind' => $diff > 0 ? 'add' : 'reduce'];
        }

        foreach ($method as $key => $m) {
            [$reg, $date] = explode('|', $key);
            if ($m === 'virtual' && isset($days[$date]) && !isset($seen[$key]) && ($held[$key] ?? 0) > 0) {
                $result['not_in_sheet'][] = ['reg_no' => $reg, 'date' => $date, 'system' => ($held[$key] ?? 0) / 10.0];
            }
        }

        return $result;
    }

    /** @return array<string, int> points held in tenths, keyed "reg_no|date"; presenter bonus is not attendance and is left out */
    private function heldByDay(int $eventId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pl.reg_no, COALESCE(a.attendance_date, pl.bonus_date)::text AS day, SUM(pl.points) AS total
             FROM points_ledger pl LEFT JOIN attendance a ON a.id = pl.attendance_id
             WHERE pl.event_id = :event AND pl.kind IN ('attendance', 'manual_award', 'reduction', 'provider_adjustment')
             GROUP BY pl.reg_no, COALESCE(a.attendance_date, pl.bonus_date)"
        );
        $stmt->execute([':event' => $eventId]);

        $held = [];
        foreach ($stmt->fetchAll() as $r) {
            $held[$r['reg_no'] . '|' . $r['day']] = Points::tenths($r['total']);
        }

        return $held;
    }

    /** @return array<string, string> 'onsite' when any sign-in that day was on-site, otherwise 'virtual'; keyed "reg_no|date" */
    private function methodByDay(int $eventId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.reg_no, a.attendance_date::text AS day, bool_or(a.method = 'onsite') AS onsite
             FROM attendance a JOIN registrations r ON r.id = a.registration_id
             WHERE r.event_id = :event GROUP BY r.reg_no, a.attendance_date"
        );
        $stmt->execute([':event' => $eventId]);

        $methods = [];
        foreach ($stmt->fetchAll() as $r) {
            $methods[$r['reg_no'] . '|' . $r['day']] = DailyRegister::truthy($r['onsite']) ? 'onsite' : 'virtual';
        }

        return $methods;
    }

    /** @return array<string, true> */
    private function registeredNumbers(int $eventId): array
    {
        $stmt = $this->pdo->prepare('SELECT reg_no FROM registrations WHERE event_id = :event');
        $stmt->execute([':event' => $eventId]);

        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** @param array<string, true> $registered */
    private function match(string $ref, array $registered): ?string
    {
        foreach (MemberRef::candidates($ref) as $candidate) {
            if (isset($registered[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /** The one registered prefixed number with the same digits, or null when there is none or more than one. @param array<string, true> $registered */
    private function suggest(string $ref, array $registered): ?string
    {
        $digits = MemberRef::digits($ref);
        if ($digits === null) {
            return null;
        }

        $matches = [];
        foreach (array_keys($registered) as $reg) {
            if (str_starts_with((string) $reg, 'VT') && ltrim(substr((string) $reg, 3), '0') === $digits) {
                $matches[] = (string) $reg;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }
}
