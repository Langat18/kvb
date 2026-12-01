<?php

declare(strict_types=1);

namespace VetBoard;

use PDO;

final class LateArrival
{
    public const STEP_MINUTES = 45;

    public static function deductionTenths(?int $minutesLate): int
    {
        if ($minutesLate === null || $minutesLate < self::STEP_MINUTES) {
            return 0;
        }

        return intdiv($minutesLate, self::STEP_MINUTES) * 10;
    }

    /**
     * Minutes between the session starting and the person arriving that day: when they registered
     * (first day) or confirmed the day, whichever came first. Null when there is no arrival on record for that day.
     */
    public static function minutesLate(PDO $pdo, int $attendanceId): ?int
    {
        $stmt = $pdo->prepare(
            "SELECT FLOOR(EXTRACT(EPOCH FROM (t.arrived - t.starts)) / 60)::int
             FROM (
                 SELECT (COALESCE(es.session_date, a.attendance_date) + es.start_time) AT TIME ZONE :tz AS starts,
                        (SELECT MIN(x.at) FROM (
                             SELECT dc.confirmed_at AS at FROM day_confirmations dc
                             WHERE dc.registration_id = a.registration_id AND dc.confirm_date = a.attendance_date
                             UNION ALL
                             SELECT r.registered_at FROM registrations r
                             WHERE r.id = a.registration_id AND (r.registered_at AT TIME ZONE :tz2)::date = a.attendance_date
                         ) x) AS arrived
                 FROM attendance a
                 JOIN event_sessions es ON es.id = a.session_id
                 WHERE a.id = :attendance
             ) t
             WHERE t.arrived IS NOT NULL"
        );
        $stmt->execute([':tz' => date_default_timezone_get(), ':tz2' => date_default_timezone_get(), ':attendance' => $attendanceId]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (int) $value;
    }
}
