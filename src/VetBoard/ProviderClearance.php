<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

/**
 * Whether an event's virtual points may go to PMS. They are held until the provider's sheet
 * has been checked, or the check has been waived with a reason.
 */
final class ProviderClearance
{
    public const CHECKED = 'checked';
    public const WAIVED  = 'waived';

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getPdo();
    }

    /** @return array{kind: string, note: string, cleared_at: string, staff_name: ?string, upload_id: ?int}|null */
    public function find(int $eventId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.kind, c.note, c.cleared_at, c.upload_id, s.name AS staff_name
             FROM provider_clearances c LEFT JOIN staff s ON s.id = c.cleared_by
             WHERE c.event_id = :event'
        );
        $stmt->execute([':event' => $eventId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * Who PMS must not hear about yet. Before the check, anyone who attended virtually, or was credited from the sheet, waits; on-site attendees go straight to PMS.
     * Once the check is done, only people it left suspended wait, until staff release them. @return list<string>
     */
    public function awaiting(int $eventId): array
    {
        if ($this->find($eventId) !== null) {
            return array_keys($this->suspended($eventId, false));
        }

        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT pl.reg_no FROM points_ledger pl
             WHERE pl.event_id = :event
               AND (pl.kind = 'provider_adjustment'
                    OR EXISTS (SELECT 1 FROM attendance a JOIN registrations r ON r.id = a.registration_id
                               WHERE r.event_id = :event2 AND r.reg_no = pl.reg_no AND a.method = 'virtual'))
             ORDER BY pl.reg_no"
        );
        $stmt->execute([':event' => $eventId, ':event2' => $eventId]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Suspends the people the check found missing from the sheet. Someone already suspended or released is left as they are. @param list<string> $regNos */
    public function suspend(int $eventId, ?int $uploadId, array $regNos): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO provider_suspensions (event_id, reg_no, upload_id) VALUES (:event, :reg, :upload) ON CONFLICT (event_id, reg_no) DO NOTHING'
        );
        foreach (array_unique($regNos) as $reg) {
            $stmt->execute([':event' => $eventId, ':reg' => $reg, ':upload' => $uploadId]);
        }
    }

    /**
     * Releases suspended people to PMS with their points as they are. Returns how many were released.
     * @param list<string> $regNos
     */
    public function release(int $eventId, array $regNos, int $staffId, string $note): int
    {
        $note = trim(mb_substr($note, 0, 300));
        if ($note === '') {
            throw new \InvalidArgumentException('Say why they are being released.');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE provider_suspensions SET released_by = :staff, released_at = now(), release_note = :note
             WHERE event_id = :event AND reg_no = :reg AND released_at IS NULL'
        );
        $released = 0;
        foreach (array_unique($regNos) as $reg) {
            $stmt->execute([':staff' => $staffId, ':note' => $note, ':event' => $eventId, ':reg' => $reg]);
            $released += $stmt->rowCount();
        }

        return $released;
    }

    /** @return array<string, string> "suspended" or "released" by registration number; only suspended ones when $withReleased is false */
    public function suspended(int $eventId, bool $withReleased = true): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT reg_no, CASE WHEN released_at IS NULL THEN 'suspended' ELSE 'released' END AS state
             FROM provider_suspensions WHERE event_id = :event" . ($withReleased ? '' : ' AND released_at IS NULL')
        );
        $stmt->execute([':event' => $eventId]);

        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Records the clearance once; a second call changes nothing. Returns false when the event was already cleared. */
    public function clear(int $eventId, int $staffId, string $kind, ?int $uploadId, string $note): bool
    {
        $note = trim(mb_substr($note, 0, 300));
        if (!in_array($kind, [self::CHECKED, self::WAIVED], true) || ($kind === self::WAIVED && $note === '')) {
            throw new \InvalidArgumentException('A waiver needs a reason.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO provider_clearances (event_id, kind, upload_id, cleared_by, note)
             VALUES (:event, :kind, :upload, :staff, :note) ON CONFLICT (event_id) DO NOTHING'
        );
        $stmt->execute([':event' => $eventId, ':kind' => $kind, ':upload' => $uploadId, ':staff' => $staffId, ':note' => $note]);

        return $stmt->rowCount() === 1;
    }
}
