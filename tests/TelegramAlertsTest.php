<?php
declare(strict_types=1);

use App\Services\TelegramAlerts;
use App\View\TelegramPanel;
use PHPUnit\Framework\TestCase;

final class TelegramAlertsTest extends TestCase
{
    public function testUsageAliasesAreStableAndRotateWithToken(): void
    {
        $token = str_repeat('a',64);
        $code = \App\Services\UsageLink::code($token);
        self::assertMatchesRegularExpression('/^[a-z0-9]{16}$/D', $code);
        self::assertSame($code, \App\Services\UsageLink::code($token));
        self::assertNotSame($code, \App\Services\UsageLink::code(str_repeat('b',64)));
        self::assertNull(\App\Services\UsageLink::resolve('invalid'));
    }

    public function testExactRemainingBoundaries(): void
    {
        $gb = 1024 ** 3;
        foreach ([200=>null,100=>200,50=>100,0=>50] as $limit=>$above) {
            self::assertSame($above, TelegramAlerts::level($limit*$gb+1));
            self::assertSame($limit, TelegramAlerts::level($limit*$gb));
        }
        self::assertSame(0, TelegramAlerts::level(-1));
    }

    public function testRecipientStatusAndEscaping(): void
    {
        $row = ['id'=>1,'name'=>'<img>','username'=>'demo','is_active'=>1,
            'telegram_chat_id'=>'123','quota'=>1234,'pref'=>null];
        $html = TelegramPanel::recipient($row,'csrf');
        self::assertStringContainsString('✓', $html);
        self::assertStringContainsString('&lt;img&gt;', $html);
        self::assertStringContainsString('csrf', $html);
        $row['pref']='0';
        self::assertStringContainsString('×', TelegramPanel::recipient($row,''));
        $row['pref']='1';
        $row['telegram_chat_id']=null;
        self::assertStringContainsString('شناسه تلگرام ثبت نشده',TelegramPanel::recipient($row,''));
    }
}
