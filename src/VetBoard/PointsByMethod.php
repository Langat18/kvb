<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

/** Points held for an event, split by how they were earned. */
final class PointsByMethod
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getPdo();
    }

    /**
     * @return array{onsite: float, virtual: float, staff: float, presenter: float, total: float}
     *   staff = points added or taken away by staff; presenter = presenter bonus.
     *   A single day when $date is given, otherwise the whole event.
     */
    public function totals(int $eventId, ?string $date = null): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT
                COALESCE(SUM(pl.points) FILTER (WHERE pl.kind = 'attendance' AND a.method = 'onsite'), 0)  AS onsite,
                COALESCE(SUM(pl.points) FILTER (WHERE (pl.kind = 'attendance' AND a.method = 'virtual') OR pl.kind = 'provider_adjustment'), 0) AS virtual,
                COALESCE(SUM(pl.points) FILTER (WHERE pl.kind IN ('manual_award', 'reduction')), 0)        AS staff,
                COALESCE(SUM(pl.points) FILTER (WHERE pl.kind = 'presenter_bonus'), 0)                     AS presenter
             FROM points_ledger pl
             LEFT JOIN attendance a ON a.id = pl.attendance_id
             WHERE pl.event_id = :event
               AND (:day::date IS NULL OR COALESCE(a.attendance_date, pl.bonus_date) = :day2::date)"
        );
        $stmt->execute([':event' => $eventId, ':day' => $date, ':day2' => $date]);
        $row = $stmt->fetch();

        $totals = [
            'onsite'    => (float) $row['onsite'],
            'virtual'   => (float) $row['virtual'],
            'staff'     => (float) $row['staff'],
            'presenter' => (float) $row['presenter'],
        ];
        $totals['total'] = array_sum($totals);

        return $totals;
    }
}
