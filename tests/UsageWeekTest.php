<?php
declare(strict_types=1);

use App\Services\UsageWeek;
use App\View\UsageCards;
use PHPUnit\Framework\TestCase;

final class UsageWeekTest extends TestCase
{
    public function testEstimateAndGaps(): void
    {
        $now = new DateTimeImmutable('2026-01-03 14:00:00', new DateTimeZone('Asia/Tehran'));
        $rows = [];
        foreach ([6, 5, 3, 2, 0] as $n) {
            $day = $now->modify("-$n days");
            foreach ([0, $n ? 23 : 12] as $h) {
                $rows[] = ['subscription_id'=>1, 'recorded_ts'=>$day->setTime($h, 0)->getTimestamp(),
                    'total_bytes'=>($h ? ($n === 2 ? 0 : 110) : 10)];
            }
        }
        $week = UsageWeek::calculate($rows, $now);
        self::assertSame([100,100,null,100,null,null,100], array_column($week['days'], 'bytes'));
        self::assertEquals(100, $week['average']);
        self::assertStringContainsString('حدود 5 روز', UsageCards::balance(500, 600, $week, 'active'));
        self::assertSame(4, substr_count(UsageCards::chart($week['days']), '<circle'));
        self::assertNull(UsageWeek::calculate([], $now)['average']);
    }
}
