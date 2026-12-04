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

    /** Registration numbers whose points include virtual attendance, or none once the event is cleared. @return list<string> */
    public function awaiting(int $eventId): array
    {
        if ($this->find($eventId) !== null) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT pl.reg_no
             FROM points_ledger pl JOIN attendance a ON a.id = pl.attendance_id
             WHERE pl.event_id = :event AND pl.kind = 'attendance' AND a.method = 'virtual'
             ORDER BY pl.reg_no"
        );
        $stmt->execute([':event' => $eventId]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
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
