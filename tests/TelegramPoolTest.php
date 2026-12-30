<?php
declare(strict_types=1);

use App\Services\TelegramPool;
use PHPUnit\Framework\TestCase;

final class TelegramPoolTest extends TestCase
{
    public function testShareLinkBecomesSingleOutbound(): void
    {
        $node = ['protocol'=>'vless','tag'=>'Jay',
            'settings'=>['address'=>'example.org','port'=>443,'id'=>'11111111-2222-4333-8444-555555555555','encryption'=>'none'],
            'streamSettings'=>['network'=>'xhttp','security'=>'tls','xhttpSettings'=>['path'=>'/video'],
                'tlsSettings'=>['serverName'=>'example.org','allowInsecure'=>true]],
            'inbounds'=>[['listen'=>'0.0.0.0']]];
        $item = TelegramPool::normalize($node);
        self::assertSame('example.org', $item['outbound']['settings']['vnext'][0]['address']);
        self::assertArrayNotHasKey('inbounds', $item['outbound']);
        self::assertFalse(isset($item['outbound']['streamSettings']['tlsSettings']->allowInsecure));
        $node['tag']='other';
        self::assertSame($item['id'], TelegramPool::normalize($node)['id']);
        $this->expectException(RuntimeException::class);
        TelegramPool::normalize(['protocol'=>'freedom']);
    }
}
