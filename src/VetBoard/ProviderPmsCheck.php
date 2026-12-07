<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

/**
 * Asks PMS about the numbers in a provider sheet that nobody registered for the event holds,
 * and registers the people PMS knows so their points can be credited. What PMS holds wins over the sheet.
 */
final class ProviderPmsCheck
{
    public const STEP     = 6;
    public const REG_STEP = 4;
    private const MAX_SPELLINGS = 9;

    private PDO $pdo;
    private PmsClient $client;
    private StaffRegistration $registration;
    private Participant $participants;

    public function __construct(?PDO $pdo = null, ?PmsClient $client = null, ?StaffRegistration $registration = null, ?Participant $participants = null)
    {
        $this->pdo          = $pdo ?? Database::getInstance()->getPdo();
        $this->client       = $client ?? new PmsClient(null, null, 8, 3);
        $this->registration = $registration ?? new StaffRegistration($this->pdo);
        $this->participants = $participants ?? new Participant();
    }

    /** Numbers still to ask PMS about. */
    public function pending(int $uploadId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT member_ref) FROM provider_upload_rows
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto' AND pms_status IS NULL"
        );
        $stmt->execute([':u' => $uploadId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Asks PMS about the next few numbers. A number PMS holds under another spelling of a person already
     * registered for the event is matched to that person straight away.
     *
     * @return array{left: int, unavailable: bool}
     */
    public function check(int $uploadId, int $eventId, int $limit = self::STEP): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT member_ref FROM provider_upload_rows
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto' AND pms_status IS NULL
             ORDER BY member_ref LIMIT " . max(1, $limit)
        );
        $stmt->execute([':u' => $uploadId]);
        $refs = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $spellings = [];
        foreach ($refs as $ref) {
            $spellings[$ref] = self::spellings((string) $ref);
        }

        $asked = [];
        foreach ($spellings as $list) {
            $asked = array_merge($asked, $list);
        }

        $asked   = array_values(array_unique($asked));
        $replies = $asked === [] ? [] : $this->client->registrations($asked);
        $failed  = array_values(array_filter($asked, static fn(string $r): bool => ($replies[$r]['status'] ?? PmsClient::UNAVAILABLE) === PmsClient::UNAVAILABLE));
        if ($failed !== [] && count($failed) < count($asked)) {
            usleep(800000);
            $replies = array_merge($replies, $this->client->registrations($failed, 3));
        }
        $registered  = $this->registeredNumbers($eventId);
        $unavailable = false;

        foreach ($spellings as $ref => $asked) {
            $found = [];
            $down  = false;
            foreach ($asked as $spelling) {
                $reply = $replies[$spelling] ?? null;
                if ($reply === null || $reply['status'] === PmsClient::UNAVAILABLE) {
                    $down = true;
                } elseif ($reply['status'] === PmsClient::FOUND && is_array($reply['data'])) {
                    $canon         = strtoupper(trim((string) ($reply['data']['reg_number'] ?? ''))) ?: $spelling;
                    $found[$canon] = $reply['data'];
                }
            }

            if ($found === [] && $down) {
                $unavailable = true;
                continue;
            }

            if (count($found) === 1) {
                $canon = (string) array_key_first($found);
                if (isset($registered[$canon])) {
                    $this->matchTo($uploadId, (string) $ref, $canon);
                    continue;
                }
                $missing = $this->participants->findByRegNo($canon) ? [] : self::missingDetails($found[$canon]);
                $this->record(
                    $uploadId, (string) $ref, $missing === [] ? 'found' : 'review', $canon,
                    mb_substr(PmsAutofill::fullName($found[$canon]), 0, 120),
                    $missing === [] ? null : 'PMS holds no ' . implode(', ', $missing) . ' for this person.'
                );
            } else {
                $this->record($uploadId, (string) $ref, $found === [] ? 'not_found' : 'ambiguous', null, null);
            }
        }

        return ['left' => $this->pending($uploadId), 'unavailable' => $unavailable];
    }

    /**
     * Registers one person PMS found, using what PMS holds, and matches their sheet number to them.
     *
     * @return array{ok: bool, message: string}
     */
    public function registerFound(int $uploadId, array $event, string $ref, int $staffId, string $ip): array
    {
        $row = $this->pdo->prepare(
            "SELECT pms_reg_no FROM provider_upload_rows
             WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto' AND pms_status = 'found' LIMIT 1"
        );
        $row->execute([':u' => $uploadId, ':ref' => $ref]);
        $regNo = $row->fetchColumn();

        if ($regNo === false) {
            return ['ok' => false, 'message' => 'That number was not found in PMS or was already dealt with.'];
        }

        $regNo = (string) $regNo;
        $reply = $this->client->registration($regNo);

        if ($reply['status'] !== PmsClient::FOUND || !is_array($reply['data'])) {
            return ['ok' => false, 'message' => $reply['status'] === PmsClient::UNAVAILABLE ? 'PMS did not answer. Try again in a moment.' : $regNo . ' is no longer found in PMS.'];
        }

        $pms   = $reply['data'];
        $local = $this->participants->findByRegNo($regNo);

        $details = $local
            ? ['name' => (string) $local['name'], 'id_number' => (string) $local['id_number'], 'email' => (string) $local['email'], 'phone' => (string) ($local['phone'] ?? '')]
            : ['name' => PmsAutofill::fullName($pms), 'id_number' => PmsAutofill::idFrom($pms), 'email' => strtolower(trim((string) ($pms['email'] ?? ''))), 'phone' => trim((string) ($pms['phone_number'] ?? ''))];

        $theirId = PmsAutofill::idFrom($pms);
        if ($local && $theirId !== '' && !PmsAutofill::sameId($theirId, (string) $local['id_number'])) {
            return ['ok' => false, 'message' => $regNo . ' is held in PMS for a different ID number than ours. Review the attendee details first.'];
        }

        if (in_array('', $details, true)) {
            return ['ok' => false, 'message' => 'PMS does not hold the ID, email or phone for ' . $regNo . '. Register them from Register a Person.'];
        }

        $sheet = $this->pdo->prepare('SELECT sheet_code FROM provider_uploads WHERE id = :u');
        $sheet->execute([':u' => $uploadId]);
        $code   = (string) $sheet->fetchColumn();
        $result = $this->registration->register((int) $event['id'], $details + ['reg_no' => $regNo, 'note' => 'Provider sheet ' . $code], $staffId, $ip);

        if (!$result['ok']) {
            $this->markTried($uploadId, $ref, $result['message']);

            return ['ok' => false, 'message' => $result['message']];
        }

        $this->matchTo($uploadId, $ref, $regNo);

        return ['ok' => true, 'message' => $regNo . ' registered and matched.'];
    }

    /**
     * Registers the next few people PMS found.
     *
     * @return array{done: int, failed: int, left: int, note: string}
     */
    public function registerBatch(int $uploadId, array $event, int $staffId, string $ip, int $limit = self::REG_STEP): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT member_ref FROM provider_upload_rows
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto' AND pms_status = 'found'
             ORDER BY member_ref LIMIT " . max(1, $limit)
        );
        $stmt->execute([':u' => $uploadId]);

        $out = ['done' => 0, 'failed' => 0, 'left' => 0, 'note' => ''];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ref) {
            $one = $this->registerFound($uploadId, $event, (string) $ref, $staffId, $ip);
            if ($one['ok']) {
                $out['done']++;
            } else {
                $out['failed']++;
                $out['note'] = $one['message'];
                $this->markTried($uploadId, (string) $ref, $one['message']);
            }
        }

        $out['left'] = $this->foundLeft($uploadId);

        return $out;
    }

    /** Leaves out every number PMS does not hold. Returns how many numbers were left out. */
    public function skipNotInPms(int $uploadId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE provider_upload_rows SET resolution = 'skipped'
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto' AND pms_status = 'not_found'
             RETURNING member_ref"
        );
        $stmt->execute([':u' => $uploadId]);

        return count(array_unique($stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<string> the spellings PMS may hold the number under */
    private static function spellings(string $ref): array
    {
        $out = MemberRef::candidates($ref);
        foreach ($out as $candidate) {
            $out = array_merge($out, PmsAutofill::variants($candidate, true));
        }

        return array_slice(array_values(array_unique($out)), 0, self::MAX_SPELLINGS);
    }

    private function matchTo(int $uploadId, string $ref, string $regNo): void
    {
        $this->pdo->prepare(
            "UPDATE provider_upload_rows SET reg_no = :reg, resolution = 'chosen'
             WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto'"
        )->execute([':reg' => $regNo, ':u' => $uploadId, ':ref' => $ref]);
    }

    private function record(int $uploadId, string $ref, string $status, ?string $pmsReg, ?string $pmsName, ?string $note = null): void
    {
        $this->pdo->prepare(
            "UPDATE provider_upload_rows SET pms_status = :s, pms_reg_no = :p, pms_name = :n, pms_note = :note
             WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto'"
        )->execute([':s' => $status, ':p' => $pmsReg, ':n' => $pmsName, ':note' => $note, ':u' => $uploadId, ':ref' => $ref]);
    }

    /** @return list<string> what PMS does not hold that a registration needs */
    private static function missingDetails(array $pms): array
    {
        $missing = [];
        if (PmsAutofill::idFrom($pms) === '') {
            $missing[] = 'ID';
        }
        if (filter_var(strtolower(trim((string) ($pms['email'] ?? ''))), FILTER_VALIDATE_EMAIL) === false) {
            $missing[] = 'email';
        }
        if (trim((string) ($pms['phone_number'] ?? '')) === '') {
            $missing[] = 'phone';
        }

        return $missing;
    }

    /** A number PMS knows but that could not be registered is left for staff to look at, and is not tried again. */
    private function markTried(int $uploadId, string $ref, string $note): void
    {
        $this->pdo->prepare(
            "UPDATE provider_upload_rows SET pms_status = 'review', pms_note = :note
             WHERE upload_id = :u AND member_ref = :ref AND reg_no IS NULL AND resolution = 'auto' AND pms_status = 'found'"
        )->execute([':note' => mb_substr($note, 0, 160), ':u' => $uploadId, ':ref' => $ref]);
    }

    private function foundLeft(int $uploadId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT member_ref) FROM provider_upload_rows
             WHERE upload_id = :u AND reg_no IS NULL AND resolution = 'auto' AND pms_status = 'found'"
        );
        $stmt->execute([':u' => $uploadId]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, true> */
    private function registeredNumbers(int $eventId): array
    {
        $stmt = $this->pdo->prepare('SELECT reg_no FROM registrations WHERE event_id = :event');
        $stmt->execute([':event' => $eventId]);

        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }
}
