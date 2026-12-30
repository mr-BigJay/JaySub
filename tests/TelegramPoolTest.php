<?php
declare(strict_types=1);

use App\Services\TelegramPool;
use PHPUnit\Framework\TestCase;

final class TelegramPoolTest extends TestCase
{
    public function testStoredNodeUpgrade(): void
    {
        $user = ['id'=>'11111111-2222-4333-8444-555555555555','flow'=>'xtls-rprx-vision','encryption'=>'none'];
        $endpoint = ['address'=>'example.org','port'=>443];
        $old = ['id'=>'stable','outbound'=>['protocol'=>'vless',
            'settings'=>['vnext'=>[$endpoint + ['users'=>[$user]]]],
            'streamSettings'=>['network'=>'tcp','security'=>'tls']]];
        $new = TelegramPool::upgradeNode($old);
        self::assertSame('stable', $new['id']);
        self::assertEquals($endpoint + $user, $new['outbound']['settings']);
        self::assertSame($old['outbound']['streamSettings'], $new['outbound']['streamSettings']);
        self::assertSame($new, TelegramPool::upgradeNode($new));
        $old['outbound']['protocol'] = 'vmess';
        self::assertSame($old, TelegramPool::upgradeNode($old));
    }

    public function testShareLinkBecomesSingleOutbound(): void
    {
        $node = ['protocol'=>'vless','tag'=>'Jay',
            'settings'=>['address'=>'example.org','port'=>443,'id'=>'11111111-2222-4333-8444-555555555555','encryption'=>'none'],
            'streamSettings'=>['network'=>'xhttp','security'=>'tls','xhttpSettings'=>['path'=>'/video'],
                'tlsSettings'=>['serverName'=>'example.org','allowInsecure'=>true]],
            'inbounds'=>[['listen'=>'0.0.0.0']]];
        $item = TelegramPool::normalize($node);
        self::assertSame('example.org', $item['outbound']['settings']['address']);
        self::assertArrayNotHasKey('vnext', $item['outbound']['settings']);
        self::assertSame($node['settings']['id'], $item['outbound']['settings']['id']);
        self::assertSame('/video', $item['outbound']['streamSettings']['xhttpSettings']->path);
        self::assertArrayNotHasKey('inbounds', $item['outbound']);
        self::assertFalse(isset($item['outbound']['streamSettings']['tlsSettings']->allowInsecure));
        $node['tag']='other';
        self::assertSame($item['id'], TelegramPool::normalize($node)['id']);
        $this->expectException(RuntimeException::class);
        TelegramPool::normalize(['protocol'=>'freedom']);
    }
}
