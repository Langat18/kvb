<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

/**
 * Takes points back from PMS by sending a reversal record (the same hours and points, negative) for a send.
 * Every attempt is recorded with who made it and why. A send is reversed once; one of unknown outcome is held, never retried.
 */
final class PmsRetraction
{
    public const CHUNK = 25;

    private PDO $pdo;
    private PmsClient $client;

    public function __construct(?PmsClient $client = null, ?PDO $pdo = null)
    {
        $this->pdo    = $pdo ?? Database::getInstance()->getPdo();
        $this->client = $client ?? new PmsClient(null, null, 8, 3);
    }

    /** Sends that PMS holds and that can still be taken back. @return list<array<string, mixed>> */
    public function retractable(int $eventId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.reg_no, p.name, s.cpd_points, s.cpd_hours, s.created_at
             FROM pms_points_sends s
             LEFT JOIN participants p ON p.reg_no = s.reg_no
             WHERE s.event_id = :e AND s.status = 'sent'
               AND NOT EXISTS (SELECT 1 FROM pms_points_retractions r WHERE r.send_id = s.id AND r.status <> 'failed')
             ORDER BY p.name, s.reg_no"
        );
        $stmt->execute([':e' => $eventId]);

        return $stmt->fetchAll();
    }

    /** Reversals that were accepted, newest first. @return list<array<string, mixed>> */
    public function history(int $eventId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.id, r.send_id, r.reg_no, p.name, r.cpd_points, r.cpd_hours, r.reason, r.updated_at, st.name AS staff_name,
                    (s.status = 'retracted') AS can_resend
             FROM pms_points_retractions r
             JOIN pms_points_sends s ON s.id = r.send_id
             LEFT JOIN participants p ON p.reg_no = r.reg_no
             LEFT JOIN staff st ON st.id = r.retracted_by
             WHERE r.event_id = :e AND r.status = 'sent'
             ORDER BY r.id DESC"
        );
        $stmt->execute([':e' => $eventId]);

        return $stmt->fetchAll();
    }

    /** Reversals whose outcome PMS never confirmed. */
    public function unclear(int $eventId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM pms_points_retractions WHERE event_id = :e AND status IN ('pending', 'uncertain')");
        $stmt->execute([':e' => $eventId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Reverses the chosen sends of an event, one batch at a time. Only sends that are still "sent" are touched.
     *
     * @param list<int> $sendIds
     * @return array{retracted: int, failed: int, uncertain: int, skipped: int, message: string}
     */
    public function retract(int $eventId, array $sendIds, string $reason, ?int $staffId, string $endDate, string $title, string $provider): array
    {
        $reason = trim(mb_substr($reason, 0, 300));
        $out    = ['retracted' => 0, 'failed' => 0, 'uncertain' => 0, 'skipped' => 0, 'message' => ''];
        if (mb_strlen($reason) < 5) {
            throw new \InvalidArgumentException('Say why the points are being taken back.');
        }

        $sendIds = array_values(array_unique(array_map('intval', $sendIds)));
        $sendIds = array_slice($sendIds, 0, self::CHUNK);
        if ($sendIds === []) {
            return $out;
        }

        $batch   = date('YmdHis') . '-' . bin2hex(random_bytes(3));
        $records = [];
        $rowOf   = [];
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        }

        try {
            $pick   = $this->pdo->prepare("SELECT * FROM pms_points_sends WHERE id = :id AND event_id = :e AND status = 'sent' FOR UPDATE");
            $insert = $this->pdo->prepare(
                "INSERT INTO pms_points_retractions (send_id, event_id, reg_no, pms_reg_no, activity_number, cpd_points, cpd_hours, status, reason, batch_ref, retracted_by)
                 VALUES (:s, :e, :r, :p, :a, :pt, :h, 'pending', :why, :b, :by)
                 ON CONFLICT DO NOTHING RETURNING id"
            );

            foreach ($sendIds as $sid) {
                $pick->execute([':id' => $sid, ':e' => $eventId]);
                $send = $pick->fetch();
                if ($send === false) {
                    $out['skipped']++;
                    continue;
                }

                if (isset($rowOf[(string) $send['pms_reg_no']])) {
                    $out['skipped']++;
                    continue;
                }

                $insert->execute([
                    ':s' => $sid, ':e' => $eventId, ':r' => $send['reg_no'], ':p' => $send['pms_reg_no'], ':a' => $send['activity_number'],
                    ':pt' => $send['cpd_points'], ':h' => $send['cpd_hours'], ':why' => $reason, ':b' => $batch, ':by' => $staffId,
                ]);
                $rid = $insert->fetchColumn();
                if ($rid === false) {
                    $out['skipped']++;
                    continue;
                }

                $rowOf[(string) $send['pms_reg_no']] = ['retraction' => (int) $rid, 'send' => $sid];
                $records[] = [
                    'record_sn'        => 'R' . $rid,
                    'kvb_reg_number'   => $send['pms_reg_no'],
                    'activity_number'  => $send['activity_number'],
                    'activity_title'   => $title,
                    'date_of_activity' => $endDate,
                    'cpd_hours'        => -abs((float) $send['cpd_hours']),
                    'cpd_points'       => -abs((float) $send['cpd_points']),
                ];
            }

            if ($owns) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        if ($records === []) {
            return $out;
        }

        $reply = $this->client->uploadPoints($records, $provider);
        [, $failed, $unsure, $note] = PmsPointsSender::interpret($reply, array_map(static fn(array $r): int => $r['retraction'], $rowOf), count($records));

        $setRetraction = $this->pdo->prepare('UPDATE pms_points_retractions SET status = :s, response = :r, updated_at = now() WHERE id = :id');
        $setSend       = $this->pdo->prepare("UPDATE pms_points_sends SET status = 'retracted', updated_at = now() WHERE id = :id AND status = 'sent'");

        foreach ($rowOf as $pmsReg => $ids) {
            $key = (string) $pmsReg;
            if (isset($failed[$key])) {
                $state = 'failed';
                $text  = $failed[$key];
            } elseif (isset($unsure[$key])) {
                $state = 'uncertain';
                $text  = $unsure[$key];
            } else {
                $state = 'sent';
                $text  = $note;
            }

            $setRetraction->execute([':s' => $state, ':r' => $text, ':id' => $ids['retraction']]);
            if ($state === 'sent') {
                $setSend->execute([':id' => $ids['send']]);
                $out['retracted']++;
            } else {
                $out[$state]++;
            }
        }

        $out['message'] = $note;

        return $out;
    }

    /** Lets staff try again on reversals of unknown outcome, once they have checked PMS. */
    public function releaseUncertain(int $eventId): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE pms_points_retractions SET status = 'failed', response = 'Released by staff for retry', updated_at = now()
             WHERE event_id = :e AND status IN ('pending', 'uncertain')"
        );
        $stmt->execute([':e' => $eventId]);

        return $stmt->rowCount();
    }

    /**
     * Makes retracted people sendable again, for when the points are to be sent once more.
     * @param list<int> $sendIds
     */
    public function allowResend(int $eventId, array $sendIds): int
    {
        $sendIds = array_values(array_unique(array_map('intval', $sendIds)));
        if ($sendIds === []) {
            return 0;
        }

        $in   = implode(',', array_fill(0, count($sendIds), '?'));
        $stmt = $this->pdo->prepare(
            "UPDATE pms_points_sends SET status = 'failed', response = 'Retracted from PMS; sending allowed again', updated_at = now()
             WHERE event_id = ? AND status = 'retracted' AND id IN ($in)"
        );
        $stmt->execute(array_merge([$eventId], $sendIds));

        return $stmt->rowCount();
    }
}
