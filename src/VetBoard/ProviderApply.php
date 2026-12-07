<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;
use Throwable;

/**
 * Brings people's days in line with a checked provider sheet, one signed ledger entry per person per day.
 * The figures always come from the sheet and the database, never from the request, and are worked out again at apply time.
 */
final class ProviderApply
{
    private PDO $pdo;
    private ProviderCheck $check;

    public function __construct(?PDO $pdo = null, ?ProviderCheck $check = null)
    {
        $this->pdo   = $pdo ?? Database::getInstance()->getPdo();
        $this->check = $check ?? new ProviderCheck($this->pdo);
    }

    /**
     * @param list<string> $keys "REG_NO|YYYY-MM-DD" of the rows chosen
     * @return array{added: int, reduced: int, unchanged: int, refused: int, sent_to_pms: int, cleared: bool}
     */
    public function apply(int $uploadId, array $event, array $keys, int $staffId): array
    {
        $eventId = (int) $event['id'];
        $upload  = $this->check->find($uploadId, $eventId);
        $result  = ['added' => 0, 'reduced' => 0, 'unchanged' => 0, 'refused' => 0, 'sent_to_pms' => 0, 'cleared' => false];

        if ($upload === null) {
            return $result;
        }

        $comparison = $this->check->compare($uploadId, $event);
        $targets    = [];
        foreach ($comparison['rows'] as $row) {
            $targets[$row['reg_no'] . '|' . $row['date']] = ['tenths' => Points::tenths($row['file']), 'day_no' => $row['day_no']];
        }
        foreach ($comparison['not_in_sheet'] as $row) {
            $targets[$row['reg_no'] . '|' . $row['date']] = ['tenths' => 0, 'day_no' => null];
        }

        $sent = $this->check->sentToPms($eventId);

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            foreach (array_unique($keys) as $key) {
                $target = $targets[$key] ?? null;
                if ($target === null) {
                    $result['refused']++;
                    continue;
                }

                [$regNo, $day] = explode('|', $key, 2);
                $outcome = $this->adjust($eventId, $uploadId, $regNo, $day, $target['tenths'], $target['day_no'], $staffId);
                if ($outcome === null) {
                    $result['refused']++;
                } elseif ($outcome === 0) {
                    $result['unchanged']++;
                } else {
                    $result[$outcome > 0 ? 'added' : 'reduced']++;
                    $result['sent_to_pms'] += isset($sent[$regNo]) ? 1 : 0;
                }
            }

            if ($this->check->unmatched($uploadId, $eventId) === []) {
                $this->complete($uploadId, $event, $staffId, '');
                $result['cleared'] = true;
            }

            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('Provider apply failed: ' . $e->getMessage());
            throw $e;
        }

        error_log(sprintf(
            'Provider apply: staff %d, event %d, upload %d, added %d, reduced %d, refused %d',
            $staffId, $eventId, $uploadId, $result['added'], $result['reduced'], $result['refused']
        ));

        return $result;
    }

    /**
     * Completes the check: virtual points can go to PMS, except for virtual attendees the sheet does not list,
     * who stay suspended until staff decide what to do with them.
     */
    public function complete(int $uploadId, array $event, int $staffId, string $note): void
    {
        $eventId   = (int) $event['id'];
        $clearance = new ProviderClearance($this->pdo);
        $absent    = array_column($this->check->compare($uploadId, $event)['not_in_sheet'], 'reg_no');

        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            if ($clearance->clear($eventId, $staffId, ProviderClearance::CHECKED, $uploadId, $note)) {
                $clearance->suspend($eventId, $uploadId, $absent);
            }
            if ($ownsTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return int|null the change in tenths (0 when nothing needed changing), or null when the row cannot be applied */
    private function adjust(int $eventId, int $uploadId, string $regNo, string $day, int $targetTenths, ?int $dayNo, int $staffId): ?int
    {
        $registration = $this->pdo->prepare('SELECT id FROM registrations WHERE event_id = :event AND reg_no = :reg FOR UPDATE');
        $registration->execute([':event' => $eventId, ':reg' => $regNo]);
        if ($registration->fetchColumn() === false) {
            return null;
        }

        $onsite = $this->pdo->prepare(
            "SELECT 1 FROM attendance a JOIN registrations r ON r.id = a.registration_id
             WHERE r.event_id = :event AND r.reg_no = :reg AND a.attendance_date = :day AND a.method = 'onsite' LIMIT 1"
        );
        $onsite->execute([':event' => $eventId, ':reg' => $regNo, ':day' => $day]);
        if ($onsite->fetchColumn() !== false) {
            return null;
        }

        $held = $this->pdo->prepare(
            "SELECT COALESCE(SUM(pl.points), 0)
             FROM points_ledger pl LEFT JOIN attendance a ON a.id = pl.attendance_id
             WHERE pl.event_id = :event AND pl.reg_no = :reg
               AND pl.kind IN ('attendance', 'manual_award', 'reduction', 'provider_adjustment')
               AND COALESCE(a.attendance_date, pl.bonus_date) = :day"
        );
        $held->execute([':event' => $eventId, ':reg' => $regNo, ':day' => $day]);
        $delta = $targetTenths - Points::tenths($held->fetchColumn());

        if ($delta === 0) {
            return 0;
        }

        $reason = $dayNo !== null
            ? 'Provider report, Day ' . $dayNo . ' (' . date('d M', strtotime($day)) . ')'
            : 'Provider report: not on the sheet for ' . date('d M', strtotime($day));

        $insert = $this->pdo->prepare(
            "INSERT INTO points_ledger (attendance_id, reg_no, event_id, points, reason, kind, bonus_date, awarded_by, provider_upload_id)
             VALUES (NULL, :reg, :event, :points, :reason, 'provider_adjustment', :day, :staff, :upload)
             ON CONFLICT DO NOTHING"
        );
        $insert->execute([
            ':reg'    => $regNo,
            ':event'  => $eventId,
            ':points' => number_format($delta / 10, 1, '.', ''),
            ':reason' => $reason,
            ':day'    => $day,
            ':staff'  => $staffId,
            ':upload' => $uploadId,
        ]);

        return $insert->rowCount() === 1 ? $delta : null;
    }
}
