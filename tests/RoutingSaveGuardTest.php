<?php

declare(strict_types=1);

use App\Services\RoutingSaveGuard;
use PHPUnit\Framework\TestCase;

final class RoutingSaveGuardTest extends TestCase
{
    public function testPersistDisabledByDefault(): void
    {
        self::assertFalse(RoutingSaveGuard::PERSIST_ENABLED);
        $this->expectException(\RuntimeException::class);
        RoutingSaveGuard::assertPersistAllowed();
    }

    public function testFleetSwapRequiresExactlyEightConfirmedPanelIds(): void
    {
        $config = [
            'routing_persistence' => [
                'mode' => 'fleet',
                'production_confirmed' => true,
                'panel_ids' => [8, 7, 6, 5, 4, 3, 2, 1],
            ],
        ];
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], RoutingSaveGuard::fleetPanelIds($config));
        self::assertTrue(RoutingSaveGuard::fleetSwapEnabled($config));
        RoutingSaveGuard::assertFleetSwapAllowed([1, 2, 3, 4, 5, 6, 7, 8], $config);
    }

    public function testFleetSwapRejectsPartialOrUnconfirmedSelection(): void
    {
        $config = [
            'routing_persistence' => [
                'mode' => 'fleet',
                'production_confirmed' => true,
                'panel_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
            ],
        ];
        try {
            RoutingSaveGuard::assertFleetSwapAllowed([1, 2, 3, 4, 5, 6, 7], $config);
            self::fail('Partial fleet must be rejected');
        } catch (\RuntimeException) {
            self::assertTrue(true);
        }
        $config['routing_persistence']['production_confirmed'] = false;
        self::assertSame([], RoutingSaveGuard::fleetPanelIds($config));
    }
}
