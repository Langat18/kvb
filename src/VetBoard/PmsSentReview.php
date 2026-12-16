<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

final class PmsSentReview
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getPdo();
    }

    /** People whose points here no longer match what was sent to PMS for the event. */
    public function changedAfterSend(int $eventId, ?string $regNo = null): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.reg_no, p.name, s.cpd_points AS sent, COALESCE(l.total, 0) AS current
             FROM (
                 SELECT DISTINCT ON (reg_no) reg_no, cpd_points
                 FROM pms_points_sends
                 WHERE event_id = :event AND status NOT IN ('failed', 'retracted')
                 ORDER BY reg_no, id DESC
             ) s
             JOIN participants p ON p.reg_no = s.reg_no
             LEFT JOIN (
                 SELECT reg_no, SUM(points) AS total FROM points_ledger WHERE event_id = :event2 GROUP BY reg_no
             ) l ON l.reg_no = s.reg_no
             WHERE ROUND(COALESCE(l.total, 0), 1) <> ROUND(s.cpd_points, 1)
               AND (:reg::text IS NULL OR s.reg_no = :reg2)
             ORDER BY p.name, s.reg_no"
        );
        $stmt->execute([':event' => $eventId, ':event2' => $eventId, ':reg' => $regNo, ':reg2' => $regNo]);

        return $stmt->fetchAll();
    }
}
