<?php
declare(strict_types=1);

use App\Services\TelegramStart;
use PHPUnit\Framework\TestCase;

final class TelegramStartTest extends TestCase
{
    public function testOnlyPrivateSenderCanClaim(): void
    {
        $payload = '4_'.str_repeat('x',32);
        $msg = ['chat'=>['id'=>123,'type'=>'private'],'from'=>['id'=>123],'text'=>'/start '.$payload];
        self::assertSame([4,'123',$payload],TelegramStart::parse(['message'=>$msg]));
        foreach (['/start','/start 4','/start '.$payload.'x'] as $text) {
            self::assertNull(TelegramStart::parse(['message'=>['text'=>$text]+$msg]));
        }
        $msg['chat']['type']='group';
        self::assertNull(TelegramStart::parse(['message'=>$msg]));
        $msg['chat']['type']='private';
        $msg['from']['id']=456;
        self::assertNull(TelegramStart::parse(['message'=>$msg]));
    }

    public function testExpiryAndReplacement(): void
    {
        $saved = '100:'.hash('sha256','invite');
        self::assertTrue(TelegramStart::valid($saved,'invite',99));
        self::assertFalse(TelegramStart::valid($saved,'invite',100));
        self::assertFalse(TelegramStart::valid($saved,'other',99));
        self::assertFalse(TelegramStart::valid('','invite',99));
        self::assertFalse(TelegramStart::bound('@BigJay'));
        self::assertTrue(TelegramStart::bound('123456789'));
    }
}
