<?php
declare(strict_types=1);

use App\Services\TelegramAlerts;
use App\Services\TelegramAnnouncement;
use PHPUnit\Framework\TestCase;

final class TelegramAnnouncementTest extends TestCase
{
    public function testFixedLabels(): void
    {
        foreach ([200=>'۲۰۰',100=>'۱۰۰',50=>'۵۰'] as $limit=>$label) {
            self::assertStringContainsString($label.' گیگابایت',TelegramAlerts::warningText($limit));
        }
        self::assertStringContainsString('تمام شد',TelegramAlerts::warningText(0));
    }

    public function testTargets(): void
    {
        $rows = [['id'=>1,'telegram_chat_id'=>'123'],['id'=>2,'telegram_chat_id'=>'123'],
            ['id'=>3,'telegram_chat_id'=>'456']];
        self::assertSame([[1,'123'],[3,'456']],TelegramAnnouncement::targets($rows,'all'));
        self::assertSame([[2,'123']],TelegramAnnouncement::targets($rows,'2'));
        self::assertSame([],TelegramAnnouncement::targets($rows,''));
    }

    public function testPlainText(): void
    {
        self::assertSame("📢 <b>A &amp; B</b>\n\n&lt;hello&gt;",TelegramAnnouncement::format('A & B','<hello>'));
        $this->expectException(InvalidArgumentException::class);
        TelegramAnnouncement::format('title',' ');
    }
}
