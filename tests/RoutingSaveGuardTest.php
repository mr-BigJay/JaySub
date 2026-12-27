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

    public function testSingleEditorIsExplicitAndIndependent(): void
    {
        self::assertFalse(RoutingSaveGuard::singlePanelAllowed(1, []));
        $config=['routing_single_editor'=>['enabled'=>true,'panel_ids'=>[1,2]]];
        self::assertTrue(RoutingSaveGuard::singlePanelAllowed(1,$config));
        self::assertFalse(RoutingSaveGuard::singlePanelAllowed(3,$config));
        self::assertFalse(RoutingSaveGuard::fleetSwapEnabled($config));
        self::assertFalse(RoutingSaveGuard::singlePanelAllowed(1,['routing_single_editor'=>['enabled'=>true,'panel_ids'=>'bad']]));
    }

    private function draftFixture(): string
    {
        return '{"routing":{"rules":[{"type":"field","outboundTag":"api","inboundTag":["api"]},{"type":"field","outboundTag":"blocked"},{"type":"field","outboundTag":"blocked","protocol":["bittorrent"]},{"type":"field","outboundTag":"direct","ip":["geoip:ir"]},{"type":"field","outboundTag":"A","attrs":{}},{"type":"field","outboundTag":"B"}]},"outbounds":[{"tag":"A","settings":{}},{"tag":"B"}]}';
    }

    public function testDraftReorderAndCreatePreserveOriginalNodes(): void
    {
        $raw=$this->draftFixture();
        $draft=array_map(static fn($i)=>['index'=>$i],[0,1,2,3,5,4]);
        $draft[]=['json'=>'{"type":"field","outboundTag":"B","domain":["example.org"]}'];
        $next=\App\Services\PanelRoutingService::buildDraftConfig($raw,$draft);
        $root=json_decode($next);
        self::assertSame('B',$root->routing->rules[4]->outboundTag);
        self::assertSame('A',$root->routing->rules[5]->outboundTag);
        self::assertInstanceOf(\stdClass::class,$root->routing->rules[5]->attrs);
        self::assertSame(['example.org'],$root->routing->rules[6]->domain);
        self::assertNull(\App\Xui\XraySettingJson::assertPreservedOutsideRoutingRules($raw,$next));
    }

    public function testDraftRejectsFixedRuleMovement(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \App\Services\PanelRoutingService::buildDraftConfig($this->draftFixture(),array_map(static fn($i)=>['index'=>$i],[0,1,3,2,4,5]));
    }

    public function testDraftRejectsProtectedNewRule(): void
    {
        $draft=array_map(static fn($i)=>['index'=>$i],range(0,5));
        $draft[]=['json'=>'{"type":"field","outboundTag":"api","inboundTag":["api"]}'];
        $this->expectException(\InvalidArgumentException::class);
        \App\Services\PanelRoutingService::buildDraftConfig($this->draftFixture(),$draft);
    }

    public function testSharedEditorComparesTypedRulesInActualOrder(): void
    {
        $a='{"routing":{"rules":[{"type":"field","outboundTag":"A","attrs":{}},{"type":"field","outboundTag":"B"}]},"outbounds":[]}';
        $b='{"routing":{"rules":[{"attrs":{},"outboundTag":"A","type":"field"},{"outboundTag":"B","type":"field"}]},"outbounds":[{"tag":"B"}]}';
        self::assertTrue(\App\Services\PanelRoutingService::orderedRulesMatch($a,$b));
        self::assertFalse(\App\Services\PanelRoutingService::orderedRulesMatch($a,str_replace('{}','[]',$b)));
        self::assertFalse(\App\Services\PanelRoutingService::orderedRulesMatch($a,str_replace('"A"','"C"',$b)));
        $root=json_decode($b);
        $root->routing->rules=array_reverse($root->routing->rules);
        self::assertFalse(\App\Services\PanelRoutingService::orderedRulesMatch($a,json_encode($root)));
    }

    public function testMixedOrderPreservesEachPanelsOwnRules(): void
    {
        $base = $this->draftFixture();
        $bell = json_decode($base);
        $rules = &$bell->routing->rules;
        [$rules[2], $rules[3]] = [$rules[3], $rules[2]];
        $rules[] = (object)['type'=>'field', 'outboundTag'=>'DEIR'];
        $order = [0,1,2,3,5,4,6];
        foreach ([$base, json_encode($bell)] as $raw) {
            $result = \App\Services\PanelRoutingService::buildSharedOrder($base, $raw, $order);
            $expected = json_decode($raw);
            $list = &$expected->routing->rules;
            [$list[4], $list[5]] = [$list[5], $list[4]];
            self::assertEquals($expected, json_decode($result));
        }
    }

    public function testMixedOrderRejectsJumpAcrossPrivateRow(): void
    {
        $root = json_decode($this->draftFixture());
        $root->routing->rules[] = (object)['type'=>'field', 'outboundTag'=>'C'];
        $base = json_encode($root);
        $root->routing->rules[5]->outboundTag = 'DEIR';
        $this->expectException(\InvalidArgumentException::class);
        \App\Services\PanelRoutingService::buildSharedOrder($base, json_encode($root), [0,1,2,3,6,5,4]);
    }
}
