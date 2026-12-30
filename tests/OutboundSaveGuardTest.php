<?php

declare(strict_types=1);

use App\Services\OutboundSaveGuard;
use App\Services\RoutingSaveGuard;
use PHPUnit\Framework\TestCase;

final class OutboundSaveGuardTest extends TestCase
{
    public function testOutboundPersistDisabledByDefault(): void
    {
        self::assertFalse(OutboundSaveGuard::PERSIST_ENABLED);
        $this->expectException(\RuntimeException::class);
        OutboundSaveGuard::assertPersistAllowed();
    }

    public function testCanaryDefaultsToLockedWithoutExplicitApproval(): void
    {
        self::assertNull(OutboundSaveGuard::canaryPanelId([]));
        self::assertNull(OutboundSaveGuard::canaryPanelId([
            'outbound_persistence' => ['mode' => 'canary', 'canary_panel_id' => 7],
        ]));
        self::assertNull(OutboundSaveGuard::canaryPanelId([
            'outbound_persistence' => [
                'mode' => 'fleet', 'canary_panel_id' => 7, 'nonproduction_confirmed' => true,
            ],
        ]));
    }

    public function testOnlyExplicitNonProductionCanaryIsWritable(): void
    {
        $config = [
            'outbound_persistence' => [
                'mode' => 'canary',
                'nonproduction_confirmed' => true,
                'canary_panel_id' => 42,
            ],
        ];
        self::assertSame(42, OutboundSaveGuard::canaryPanelId($config));
        OutboundSaveGuard::assertPersistAllowed(42, $config);
        OutboundSaveGuard::assertTargetsAllowed([42], $config);
        self::assertTrue(true);
    }

    public function testCanaryCannotWriteToOtherPanel(): void
    {
        $config = [
            'outbound_persistence' => [
                'mode' => 'canary',
                'nonproduction_confirmed' => true,
                'canary_panel_id' => 42,
            ],
        ];
        $this->expectException(\RuntimeException::class);
        OutboundSaveGuard::assertPersistAllowed(43, $config);
    }

    public function testCanaryCannotWriteToFleet(): void
    {
        $config = [
            'outbound_persistence' => [
                'mode' => 'canary',
                'nonproduction_confirmed' => true,
                'canary_panel_id' => 42,
            ],
        ];
        $this->expectException(\RuntimeException::class);
        OutboundSaveGuard::assertTargetsAllowed([42, 43], $config);
    }

    public function testCanaryCannotBeActivatedByUnrestrictedFleetFlag(): void
    {
        $config = [
            'outbound_persistence' => [
                'mode' => 'fleet',
                'nonproduction_confirmed' => true,
                'canary_panel_id' => 42,
            ],
        ];
        $this->expectException(\RuntimeException::class);
        OutboundSaveGuard::assertTargetsAllowed([42], $config);
    }

    public function testFleetAllowsOnlyTheExactEightConfirmedPanelIds(): void
    {
        $ids = [8, 7, 6, 5, 4, 3, 2, 1];
        $config = [
            'outbound_persistence' => [
                'mode' => 'fleet',
                'production_confirmed' => true,
                'panel_ids' => $ids,
            ],
        ];
        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], OutboundSaveGuard::fleetPanelIds($config));
        self::assertSame('fleet', OutboundSaveGuard::mode($config));
        OutboundSaveGuard::assertTargetsAllowed($ids, $config);
    }

    public function testFleetRejectsPartialOrUnconfirmedPanelSet(): void
    {
        $config = [
            'outbound_persistence' => [
                'mode' => 'fleet',
                'production_confirmed' => true,
                'panel_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
            ],
        ];
        try {
            OutboundSaveGuard::assertTargetsAllowed([1, 2, 3, 4, 5, 6, 7], $config);
            self::fail('A partial fleet must be rejected');
        } catch (\RuntimeException) {
            self::assertTrue(true);
        }
        $config['outbound_persistence']['production_confirmed'] = false;
        self::assertSame([], OutboundSaveGuard::fleetPanelIds($config));
    }

    public function testFleetMemberCannotUseDirectSinglePanelWrite(): void
    {
        $config = [
            'outbound_persistence' => [
                'mode' => 'fleet',
                'production_confirmed' => true,
                'panel_ids' => [1, 2, 3, 4, 5, 6, 7, 8],
            ],
        ];
        self::assertTrue(OutboundSaveGuard::isPanelAllowed(3, $config));
        $this->expectException(\RuntimeException::class);
        OutboundSaveGuard::assertPersistAllowed(3, $config);
    }

    public function testRoutingPersistStillDisabled(): void
    {
        self::assertFalse(RoutingSaveGuard::PERSIST_ENABLED);
    }

    public function testSelectedModeAllowsOnlyExplicitlyApprovedSubsets(): void
    {
        $config=['outbound_persistence'=>['mode'=>'selected','production_confirmed'=>true,'panel_ids'=>range(1,8)]];
        self::assertSame('selected',OutboundSaveGuard::mode($config));
        self::assertSame(range(1,8),OutboundSaveGuard::allowedPanelIds($config));
        OutboundSaveGuard::assertTargetsAllowed([2,5,8],$config);
        OutboundSaveGuard::assertTargetsAllowed([2],$config);
        OutboundSaveGuard::assertTargetsAllowed(range(1,8),$config);
        foreach ([[],[1,9],[1,1],['bad']] as $ids) {
            try {
                OutboundSaveGuard::assertTargetsAllowed($ids,$config);
                self::fail('Invalid subset accepted');
            } catch (\RuntimeException) {
                self::assertTrue(true);
            }
        }
        $config['outbound_persistence']['production_confirmed']=false;
        self::assertFalse(OutboundSaveGuard::isEnabled($config));
    }
}
