<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

/**
 * A staff member registers a person for an event on their behalf, for someone who cannot get through the public
 * form (for example the KVB register holds no ID for them). The same safety rules apply as for self-registration:
 * an existing person's ID must match, and a number the KVB register holds for a different ID is refused.
 */
final class StaffRegistration
{
    /** A 1x1 transparent PNG: staff-registered people have no drawn signature. */
    public const PLACEHOLDER_SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public const NOTE_MIN = 5;
    public const NOTE_MAX = 200;

    private PDO $pdo;
    private Participant $participants;
    private Registration $registrations;
    private PmsAutofill $pms;

    public function __construct(?PDO $pdo = null, ?Participant $participants = null, ?Registration $registrations = null, ?PmsAutofill $pms = null)
    {
        $this->pdo           = $pdo ?? Database::getInstance()->getPdo();
        $this->participants  = $participants ?? new Participant();
        $this->registrations = $registrations ?? new Registration();
        $this->pms           = $pms ?? new PmsAutofill();
    }

    /**
     * @param array{reg_no?: string, name?: string, id_number?: string, email?: string, phone?: string, note?: string} $in
     * @return array{ok: bool, message: string, reg_no?: string}
     */
    public function register(int $eventId, array $in, int $staffId, string $ip): array
    {
        $regNo = RegNo::normalise((string) ($in['reg_no'] ?? ''));
        $name  = trim((string) ($in['name'] ?? ''));
        $id    = trim((string) ($in['id_number'] ?? ''));
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $phone = trim((string) ($in['phone'] ?? ''));
        $note  = trim((string) ($in['note'] ?? ''));

        if ($regNo === '' || $name === '' || $id === '' || $email === '' || $phone === '') {
            return $this->fail('Registration number, full name, ID number, email and phone are all required.');
        }

        if (!RegNo::isValid($regNo)) {
            return $this->fail('Check the registration number. Use 4 or 5 digits, or VTA, VTB or VTC followed by 4 or 5 digits.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail('Enter a valid email address.');
        }

        if (mb_strlen($note) < self::NOTE_MIN) {
            return $this->fail('Say why you are registering this person (at least ' . self::NOTE_MIN . ' characters). It is kept on the record.');
        }
        $note = mb_substr($note, 0, self::NOTE_MAX);

        if ($this->registrations->find($eventId, $regNo)) {
            return $this->fail($regNo . ' is already registered for this event.');
        }

        $existing = $this->participants->findByRegNo($regNo);

        if ($existing) {
            if (!PmsAutofill::sameId($id, (string) $existing['id_number'])) {
                return $this->fail('The ID number does not match the one on file for ' . $regNo . '. Correct the attendee details first if the one on file is wrong.');
            }
        } elseif ($this->pms->registerHoldsDifferentId($regNo, $id, $ip)) {
            return $this->fail('The KVB register holds ' . $regNo . ' for a different ID number. Check the number with the KVB before registering.');
        }

        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }

        try {
            if (!$existing) {
                // Staff are trusted with the older 4-digit VT spellings the KVB register still holds.
                $this->participants->create(['reg_no' => $regNo, 'name' => $name, 'id_number' => $id, 'email' => $email, 'phone' => $phone], true);
            }

            $this->registrations->create($eventId, $regNo, self::PLACEHOLDER_SIGNATURE);

            $this->pdo->prepare('UPDATE registrations SET registered_by_staff_id = :s, staff_note = :n WHERE event_id = :e AND reg_no = :r')
                ->execute([':s' => $staffId, ':n' => $note, ':e' => $eventId, ':r' => $regNo]);

            if ($own) {
                $this->pdo->commit();
            }
        } catch (\InvalidArgumentException $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('[register-on-behalf] failed for ' . $regNo . ': ' . $e->getMessage());

            return $this->fail('A database error stopped this. Nothing was saved.');
        }

        error_log(sprintf('[register-on-behalf] event=%d reg_no=%s staff_id=%d new_person=%s', $eventId, $regNo, $staffId, $existing ? 'no' : 'yes'));

        $shown = $existing ? (string) $existing['name'] : $name;
        $this->registrations->pmsObserve($eventId, $regNo, $shown, $existing ? (string) $existing['email'] : $email, $existing ? (string) ($existing['phone'] ?? '') : $phone);

        return ['ok' => true, 'message' => $regNo . ' is now registered for this event.', 'reg_no' => $regNo];
    }

    /**
     * The people staff registered for this event, newest first.
     * @return list<array{reg_no: string, name: string, staff_name: ?string, staff_note: ?string, registered_at: string}>
     */
    public function recentForEvent(int $eventId, int $limit = 10): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.reg_no, p.name, s.name AS staff_name, r.staff_note, r.registered_at
             FROM registrations r
             JOIN participants p ON p.reg_no = r.reg_no
             LEFT JOIN staff s ON s.id = r.registered_by_staff_id
             WHERE r.event_id = :e AND r.staff_note IS NOT NULL
             ORDER BY r.registered_at DESC, r.id DESC
             LIMIT :n'
        );
        $stmt->bindValue(':e', $eventId, PDO::PARAM_INT);
        $stmt->bindValue(':n', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /** Number of people staff registered for this event. */
    public function countForEvent(int $eventId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM registrations WHERE event_id = :e AND staff_note IS NOT NULL');
        $stmt->execute([':e' => $eventId]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array{ok: false, message: string} */
    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
