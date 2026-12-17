<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Format;

final class DashboardService
{
    /** @return array{customers:int,active:int,services:int,panels_connected:int,total_traffic:int} */
    public static function adminSummary(): array
    {
        $pdo = Database::pdo();
        $customerCounts = $pdo->query(
            "SELECT COUNT(*) AS customers, COALESCE(SUM(is_active = 1 AND service_status = 'active'),0) AS active FROM customers"
        )->fetch();
        $customers = (int) $customerCounts['customers'];
        $active = (int) $customerCounts['active'];
        $services = (int) $pdo->query(
            "SELECT COUNT(*) FROM subscriptions WHERE status IN ('active', 'exhausted')"
        )->fetchColumn();
        $panelCounts = $pdo->query(
            "SELECT COALESCE(SUM(connection_status = 'connected'),0) AS connected,
             COALESCE(SUM(CASE WHEN is_active=1 THEN CAST(xui_inbound_up AS UNSIGNED) + CAST(xui_inbound_down AS UNSIGNED) ELSE 0 END),0) AS traffic
             FROM vpn_panels"
        )->fetch();
        $panelsConnected = (int) $panelCounts['connected'];
        $totalTraffic = (int) $panelCounts['traffic'];

        return [
            'customers' => $customers,
            'active' => $active,
            'services' => $services,
            'panels_connected' => $panelsConnected,
            'total_traffic' => $totalTraffic,
        ];
    }

    /** @return array{today:int,week:int,month:int,total:int} */
    public static function trafficPeriods(?int $total = null): array
    {
        $total ??= self::adminSummary()['total_traffic'];

        $dayStart = Format::tehranNow()->setTime(0, 0, 0);

        return [
            'today' => self::trafficSinceDatetime($dayStart->format('Y-m-d H:i:s')),
            'week' => self::trafficSinceDatetime($dayStart->modify('-7 days')->format('Y-m-d H:i:s')),
            'month' => self::trafficSinceDatetime($dayStart->modify('-30 days')->format('Y-m-d H:i:s')),
            'total' => $total,
        ];
    }

    /**
     * Bytes consumed since $cutoff: current subscription totals minus last snapshot before cutoff.
     * Snapshots store cumulative totals; never SUM(snapshot.total_bytes) over a time range.
     */
    public static function trafficSinceDatetime(string $cutoff): int
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(GREATEST(0,
                CAST(s.used_upload_bytes AS SIGNED) + CAST(s.used_download_bytes AS SIGNED)
                - COALESCE((
                    SELECT ts.total_bytes FROM traffic_snapshots ts
                    WHERE ts.subscription_id = s.id AND ts.recorded_at < :cutoff
                    ORDER BY ts.recorded_at DESC LIMIT 1
                ), 0)
            )), 0) AS bytes
             FROM subscriptions s
             WHERE s.status IN (\'active\', \'exhausted\')'
        );
        $stmt->execute(['cutoff' => $cutoff]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array{date:string,label:string,bytes:?int,status:string,detail:string,samples:int}>
     */
    public static function trafficChartLastDays(int $days = 7): array
    {
        $days = max(1, min(31, $days));
        $today = Format::tehranNow()->setTime(0, 0);
        $first = $today->modify('-' . ($days - 1) . ' days');

        return self::trafficSeriesBetween($first, $today);
    }

    /** Null indicates missing or insufficient measurements. */
    public static function trafficOnCalendarDay(string $ymd): ?int
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone(Format::TZ));
        if ($day === false || $day->format('Y-m-d') !== $ymd) {
            return null;
        }
        $rows = self::trafficSeriesBetween($day, $day);

        return $rows[0]['bytes'] ?? null;
    }

    /**
     * traffic_snapshots.recorded_at uses MySQL NOW() in session time.
     * FROM_UNIXTIME / UNIX_TIMESTAMP use that same session timezone, then
     * we assign instants to Tehran dates in TrafficDailySeries.
     * Include historical subscriptions and their pre-window baseline.
     *
     * @return list<array{date:string,label:string,bytes:?int,status:string,detail:string,samples:int}>
     */
    private static function trafficSeriesBetween(\DateTimeImmutable $first, \DateTimeImmutable $last): array
    {
        $sql = <<<'SQL'
SELECT t.subscription_id, t.total_bytes, UNIX_TIMESTAMP(t.recorded_at) AS recorded_ts, t.id
FROM traffic_snapshots t
WHERE t.recorded_at >= FROM_UNIXTIME(:since)
UNION ALL
SELECT b.subscription_id, b.total_bytes, UNIX_TIMESTAMP(b.recorded_at) AS recorded_ts, b.id
FROM subscriptions s
INNER JOIN traffic_snapshots b ON b.id = (
    SELECT t.id FROM traffic_snapshots t
    WHERE t.subscription_id = s.id AND t.recorded_at < FROM_UNIXTIME(:before)
    ORDER BY t.recorded_at DESC, t.id DESC LIMIT 1
)
ORDER BY subscription_id, recorded_ts, id
SQL;
        $stmt = Database::pdo()->prepare($sql);
        $stmt->bindValue(':since', $first->getTimestamp(), \PDO::PARAM_INT);
        $stmt->bindValue(':before', $first->getTimestamp(), \PDO::PARAM_INT);
        $stmt->execute();

        // The database already orders by subscription, time and ID. Avoid a
        // second PHP sort and materializing a second array of all samples.
        $rows = (static function () use ($stmt): \Generator {
            while (($row = $stmt->fetch()) !== false) yield $row;
        })();
        return TrafficDailySeries::aggregateOrdered($rows, $first, $last);
    }

    /** Cache expensive dashboard-only aggregates for one short worker interval.
     * A nonblocking lock avoids a burst of simultaneous scans. No history is deleted.
     * @return array<string,mixed>|null null means another request is computing the first result.
     */
    public static function cachedDashboardTraffic(array $config): ?array
    {
        $storage = (string) ($config['paths']['storage'] ?? dirname(__DIR__,2).'/storage');
        $dir = $storage . '/cache';
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return self::computeDashboardTraffic();
        }
        // Scope by database identity and Tehran day; never share a previous day's counters.
        $key = hash('sha256', json_encode([$config['database']['host'] ?? '',$config['database']['port'] ?? 3306,$config['database']['name'] ?? '',Format::tehranNow()->format('Y-m-d')], JSON_THROW_ON_ERROR));
        // One file per installation, not one persistent file per day.
        $file = $dir . '/dashboard-traffic-v1.json';
        $read = static function () use ($file,$key): ?array {
            $raw = @file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw,true) : null;
            return is_array($data) && ($data['key'] ?? '') === $key && isset($data['generated_at'],$data['periods'],$data['chart'])
                ? $data : null;
        };
        $cached = $read();
        if ($cached !== null && time()-(int)$cached['generated_at'] <= 45) return $cached;
        $lock = @fopen($file.'.lock','c');
        if ($lock === false) return self::computeDashboardTraffic();
        if (!flock($lock,LOCK_EX|LOCK_NB)) {
            fclose($lock);
            return $cached !== null && time()-(int)$cached['generated_at']<=300 ? $cached : null;
        }
        try {
            $cached = $read();
            if ($cached !== null && time()-(int)$cached['generated_at']<=45) return $cached;
            $data = self::computeDashboardTraffic();
            $data['key']=$key;
            $tmp = @tempnam($dir,'dashboard-');
            if ($tmp !== false) {
                try {
                    if (@file_put_contents($tmp,json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)) !== false) {
                        @chmod($tmp,0640);
                        @rename($tmp,$file);
                    }
                } finally { if (is_file($tmp)) @unlink($tmp); }
            }
            return $data;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    private static function computeDashboardTraffic(): array
    {
        return ['periods'=>self::trafficPeriods(0),'chart'=>self::trafficChartLastDays(7),'generated_at'=>time()];
    }

    /** @return list<array<string, mixed>> */
    public static function allPanels(): array
    {
        return Database::pdo()->query(
            'SELECT vp.*, c.name AS customer_name, c.username AS customer_username,
                (CAST(vp.xui_inbound_up AS UNSIGNED) + CAST(vp.xui_inbound_down AS UNSIGNED)) AS traffic_bytes
             FROM vpn_panels vp
             INNER JOIN customers c ON c.id = vp.customer_id
             ORDER BY vp.id DESC'
        )->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public static function notifications(int $limit = 50): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT ta.*, c.username, c.name AS customer_name
             FROM traffic_alerts ta
             INNER JOIN customers c ON c.id = ta.customer_id
             ORDER BY ta.sent_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue('lim', $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** @return list<array{name:string,bytes:int}> */
    public static function trafficByPanel(): array
    {
        $rows = Database::pdo()->query(
            'SELECT vp.name,
                (CAST(vp.xui_inbound_up AS UNSIGNED) + CAST(vp.xui_inbound_down AS UNSIGNED)) AS bytes
             FROM vpn_panels vp
             ORDER BY bytes DESC'
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['name' => (string) $r['name'], 'bytes' => (int) $r['bytes']];
        }
        return $out;
    }

    public static function subscriptionLinkForCustomer(int $customerId): ?string
    {
        $customer = CustomerService::findById($customerId);
        if ($customer === null) {
            return null;
        }
        $link = trim((string) ($customer['subscription_link'] ?? ''));
        return $link !== '' ? $link : null;
    }
}
