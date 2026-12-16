<?php

declare(strict_types=1);

namespace VetBoard;

use DateTimeImmutable;
use PDO;
use Throwable;

final class PointsReduction
{
    private PDO $pdo;
    private bool $ownsTransaction = false;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getPdo();
    }

    /** @return array{ok: bool, message: string, sent_to_pms?: bool} */
    public function reduce(int $eventId, string $regNo, int $sessionId, string $date, int|float|string $points, string $reason, ?int $staffId): array
    {
        $reason = trim($reason);
        $tenths = Points::parseTenths($points);

        if ($tenths === null || $tenths < 1 || $tenths > Points::DAILY_CAP_TENTHS) {
            return $this->result(false, 'Points must be between 0.1 and ' . Points::DAILY_CAP . ', with at most one decimal place.');
        }

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 150) {
            return $this->result(false, 'Enter a reason of 3 to 150 characters.');
        }

        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            return $this->result(false, 'Enter a valid date.');
        }

        $this->ownsTransaction = !$this->pdo->inTransaction();
        if ($this->ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $registration = $this->one(
                'SELECT id FROM registrations WHERE event_id = :event AND reg_no = :reg FOR UPDATE',
                [':event' => $eventId, ':reg' => $regNo]
            );
            if ($registration === null) {
                return $this->fail('That attendee is not registered for this event.');
            }

            $session = $this->one(
                'SELECT label, session_date::text AS session_date FROM event_sessions WHERE id = :session AND event_id = :event',
                [':session' => $sessionId, ':event' => $eventId]
            );
            if ($session === null) {
                return $this->fail('Choose a session of this event.');
            }
            if ($session['session_date'] !== null && $session['session_date'] !== $date) {
                return $this->fail('That session takes place on ' . date('d M Y', strtotime($session['session_date'])) . '.');
            }

            $held = Points::tenths($this->scalar(
                "SELECT COALESCE(SUM(pl.points), 0)
                 FROM points_ledger pl
                 LEFT JOIN attendance a ON a.id = pl.attendance_id
                 WHERE pl.event_id = :event AND pl.reg_no = :reg
                   AND ((pl.kind = 'attendance' AND a.session_id = :s1 AND a.attendance_date = :d1)
                     OR (pl.kind IN ('manual_award', 'reduction') AND pl.session_id = :s2 AND pl.bonus_date = :d2)
                     OR (pl.kind = 'provider_adjustment' AND pl.bonus_date = :d3))",
                [':event' => $eventId, ':reg' => $regNo, ':s1' => $sessionId, ':d1' => $date, ':s2' => $sessionId, ':d2' => $date, ':d3' => $date]
            ));

            if ($held <= 0) {
                return $this->fail('This attendee has no points for that session on that day.');
            }
            if ($tenths > $held) {
                return $this->fail('Only ' . Points::format($held / 10) . ' point(s) are held for that session on that day, so no more than that can be taken away.');
            }

            $this->pdo->prepare(
                "INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind, bonus_date, session_id, awarded_by)
                 VALUES (NULL, :reg, :event, :points, :reason, 'reduction', :day, :session, :staff)"
            )->execute([
                ':reg'     => $regNo,
                ':event'   => $eventId,
                ':points'  => number_format(-$tenths / 10, 1, '.', ''),
                ':reason'  => mb_substr('Reduction: ' . $session['label'] . ' (' . date('d M', strtotime($date)) . ') - ' . $reason, 0, 255),
                ':day'     => $date,
                ':session' => $sessionId,
                ':staff'   => $staffId ?: null,
            ]);

            if ($this->ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($this->ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('Points reduction failed: ' . $e->getMessage());

            return $this->result(false, 'A system error occurred. Please try again.');
        }

        error_log(sprintf(
            'Points reduction: staff %d took %s from %s, event %d, session %d, day %s',
            (int) $staffId, Points::format($tenths / 10), $regNo, $eventId, $sessionId, $date
        ));

        $sent = (bool) $this->scalar("SELECT EXISTS (SELECT 1 FROM pms_points_sends WHERE event_id = :event AND reg_no = :reg AND status NOT IN ('failed', 'retracted'))", [':event' => $eventId, ':reg' => $regNo]);
        $text = Points::format($tenths / 10) . ' point(s) taken away.';

        return $this->result(true, $sent ? $text . ' These points were already sent to PMS, so the change is listed for review.' : $text) + ['sent_to_pms' => $sent];
    }

    /** @return list<array<string, mixed>> */
    public function listFor(int $eventId, string $regNo): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pl.points, pl.reason, pl.bonus_date::text AS day, pl.awarded_at, es.label, s.name AS staff
             FROM points_ledger pl
             LEFT JOIN event_sessions es ON es.id = pl.session_id
             LEFT JOIN staff s ON s.id = pl.awarded_by
             WHERE pl.event_id = :event AND pl.reg_no = :reg AND pl.kind = 'reduction'
             ORDER BY pl.id DESC"
        );
        $stmt->execute([':event' => $eventId, ':reg' => $regNo]);

        return $stmt->fetchAll();
    }

    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    private function fail(string $message): array
    {
        if ($this->ownsTransaction) {
            $this->pdo->rollBack();
        }

        return $this->result(false, $message);
    }

    private function result(bool $ok, string $message): array
    {
        return ['ok' => $ok, 'message' => $message];
    }
}
