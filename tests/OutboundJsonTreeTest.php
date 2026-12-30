<?php

declare(strict_types=1);

use App\Services\PanelOutboundService;
use App\Xui\OutboundJsonTree;
use PHPUnit\Framework\TestCase;

final class OutboundJsonTreeTest extends TestCase
{
    public function testParseOutboundJsonInputRejectsPhpArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PanelOutboundService::parseOutboundJsonInput(['tag' => 'x', 'settings' => []]);
    }

    public function testDecodePreservesEmptyObject(): void
    {
        $node = OutboundJsonTree::decodeOutboundString('{"tag":"a","protocol":"vless","settings":{}}');
        $json = json_encode($node, JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('"settings":{}', $json);
    }

    public function testJaySubTagPrefixIsAppliedOnceAndCaseNormalized(): void
    {
        $node = OutboundJsonTree::decodeOutboundString('{"tag":"proxy-eu","protocol":"vless","settings":{}}');
        $tagged = OutboundJsonTree::withJaySubTag($node);
        self::assertSame('JaySub-proxy-eu', OutboundJsonTree::tag($tagged));
        self::assertSame('proxy-eu', OutboundJsonTree::tag($node));

        $again = OutboundJsonTree::withJaySubTag(
            OutboundJsonTree::decodeOutboundString('{"tag":"jaysub-proxy-eu","protocol":"vless","settings":{}}'),
        );
        self::assertSame('JaySub-proxy-eu', OutboundJsonTree::tag($again));
    }

    public function testJaySubTagRejectsEmptySuffixAndSystemTags(): void
    {
        foreach (['JaySub-', 'direct'] as $tag) {
            try {
                OutboundJsonTree::withJaySubTag(
                    OutboundJsonTree::decodeOutboundString(json_encode(['tag' => $tag, 'protocol' => 'freedom'])),
                );
                self::fail('Expected invalid tag: ' . $tag);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
