<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Format;

final class UsageWeek
{
    public static function fetch(int $customer, int $subscription): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone(Format::TZ));
        $start = $now->setTime(0, 0)->modify('-6 days');
        $stmt = Database::pdo()->prepare('SELECT subscription_id, total_bytes,
            UNIX_TIMESTAMP(recorded_at) AS recorded_ts
            FROM traffic_snapshots WHERE customer_id = ? AND subscription_id = ?
            AND recorded_at BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)
            ORDER BY recorded_at, id');
        $stmt->execute([$customer, $subscription, $start->getTimestamp(), $now->getTimestamp()]);
        return self::calculate($stmt, $now);
    }

    public static function calculate(iterable $rows, \DateTimeImmutable $now): array
    {
        $today = $now->setTimezone(new \DateTimeZone(Format::TZ))->setTime(0, 0);
        $coverage = [];
        $stream = (static function () use ($rows, &$coverage, $today) {
            foreach ($rows as $row) {
                $ts = (int) $row['recorded_ts'];
                $day = $today->setTimestamp($ts)->format('Y-m-d');
                $value = (int) $row['total_bytes'];
                [$first, $last, $prev, $ok] = $coverage[$day] ?? [$ts, $ts - 1, 0, true];
                $coverage[$day] = [$first, $ts, $value, $ok && $ts > $last && $value >= $prev];
                yield $row;
            }
        })();
        $days = TrafficDailySeries::aggregateOrdered($stream, $today->modify('-6 days'), $today);
        $rates = [];
        foreach (array_slice($days, 0, 6) as $day) {
            if ($day['bytes'] === null) continue;
            [$first, $last, , $ok] = $coverage[$day['date']];
            if ($ok && $last - $first >= 23 * 3600) $rates[] = $day['bytes'];
        }
        return ['days' => $days, 'average' => count($rates) >= 3 ? array_sum($rates) / count($rates) : null,
            'count' => count($rates)];
    }
}
