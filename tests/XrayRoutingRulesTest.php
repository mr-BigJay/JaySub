<?php

declare(strict_types=1);

use App\Xui\XrayRoutingRules;
use PHPUnit\Framework\TestCase;

final class XrayRoutingRulesTest extends TestCase
{
    public function testDetectsProtectedApiRule(): void
    {
        $rule = ['type' => 'field', 'inboundTag' => ['api'], 'outboundTag' => 'api'];
        self::assertTrue(XrayRoutingRules::isProtectedRoutingRule($rule));
    }

    public function testDedupeRemovesIdenticalRules(): void
    {
        $a = ['type' => 'field', 'domain' => 'example.com', 'outboundTag' => 'direct'];
        $out = XrayRoutingRules::dedupeRules([$a, $a]);
        self::assertCount(1, $out);
    }

    public function testMergeKeepsProtectedFirst(): void
    {
        $protected = [['inboundTag' => ['api'], 'outboundTag' => 'api']];
        $editable = [['domain' => 'test.com', 'outboundTag' => 'direct']];
        $merged = XrayRoutingRules::mergeRulesForSave($protected, $editable);
        self::assertSame('api', $merged[0]['outboundTag']);
        self::assertSame('test.com', $merged[1]['domain']);
    }

    public function testSwapPriorityFiveAndSixLeavesFirstFourRulesUntouched(): void
    {
        $rules = [];
        for ($i = 1; $i <= 6; ++$i) {
            $rules[] = ['domain' => 'rule-' . $i, 'outboundTag' => 'out-' . $i];
        }
        $swapped = XrayRoutingRules::swapPriorities($rules, 5, 6);
        self::assertSame(
            array_map([XrayRoutingRules::class, 'fingerprint'], array_slice($rules, 0, 4)),
            array_map([XrayRoutingRules::class, 'fingerprint'], array_slice($swapped, 0, 4)),
        );
        self::assertSame('rule-6', $swapped[4]['domain']);
        self::assertSame('rule-5', $swapped[5]['domain']);
    }

    public function testImmutablePrefixRejectsAnyContentOrOrderChange(): void
    {
        $before = [
            ['domain' => 'a', 'outboundTag' => 'direct'],
            ['domain' => 'b', 'outboundTag' => 'direct'],
            ['domain' => 'c', 'outboundTag' => 'direct'],
            ['domain' => 'd', 'outboundTag' => 'direct'],
            ['domain' => 'e', 'outboundTag' => 'proxy'],
        ];
        self::assertTrue(XrayRoutingRules::immutablePrefixMatches($before, $before, 4));
        $changed = $before;
        [$changed[0], $changed[1]] = [$changed[1], $changed[0]];
        self::assertFalse(XrayRoutingRules::immutablePrefixMatches($before, $changed, 4));
        $changed = $before;
        $changed[3]['outboundTag'] = 'block';
        self::assertFalse(XrayRoutingRules::immutablePrefixMatches($before, $changed, 4));
    }

    public function testSwapRejectsMissingPriority(): void
    {
        $this->expectException(\\\\InvalidArgumentException::class);
        XrayRoutingRules::swapPriorities([['outboundTag' => 'direct']], 5, 6);
    }

    public function testValidateUnknownOutboundFails(): void
    {
        $config = [
            'outbounds' => [['tag' => 'direct']],
            'routing' => ['balancers' => []],
        ];
        $rules = [['type' => 'field', 'domain' => 'x.com', 'outboundTag' => 'missing']];
        $errors = XrayRoutingRules::validateRulesForConfig($config, $rules);
        self::assertNotEmpty($errors);
    }

    public function testRuleMatchesSelectorByOutbound(): void
    {
        $rule = ['outboundTag' => 'warp', 'domain' => 'google.com'];
        self::assertTrue(XrayRoutingRules::ruleMatchesSelector(['outboundTag' => 'warp'], $rule));
    }

    public function testInboundValidationUsesApiInboundTags(): void
    {
        $config = ['outbounds' => [['tag' => 'direct']], 'routing' => ['balancers' => []], 'inbounds' => []];
        $rules = [
            ['type' => 'field', 'inboundTag' => ['in-443-tcp'], 'outboundTag' => 'direct'],
        ];
        $errors = XrayRoutingRules::validateRulesForConfig($config, $rules, ['in-443-tcp']);
        self::assertSame([], $errors);
    }

    public function testUnchangedPriorRuleSkipsInboundRevalidation(): void
    {
        $prior = ['type' => 'field', 'inboundTag' => ['legacy-inbound'], 'outboundTag' => 'direct'];
        $config = ['outbounds' => [['tag' => 'direct']], 'routing' => ['balancers' => []], 'inbounds' => []];
        $merged = [['inboundTag' => ['api'], 'outboundTag' => 'api'], $prior];
        $errors = XrayRoutingRules::validateRulesForConfig($config, $merged, [], [$prior]);
        self::assertSame([], $errors);
    }

    public function testNewRuleWithUnknownInboundFails(): void
    {
        $config = ['outbounds' => [['tag' => 'direct']], 'routing' => ['balancers' => []], 'inbounds' => []];
        $rules = [['type' => 'field', 'inboundTag' => ['does-not-exist'], 'outboundTag' => 'direct']];
        $errors = XrayRoutingRules::validateRulesForConfig($config, $rules, ['in-443-tcp']);
        self::assertNotEmpty($errors);
    }
}
