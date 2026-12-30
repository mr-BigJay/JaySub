<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use InvalidArgumentException;

final class TelegramAnnouncement
{
    public static function recipients(int $id = 0): array
    {
        $sql = "SELECT c.id,c.name,c.username,c.telegram_chat_id FROM customers c
            WHERE c.is_active=1 AND TRIM(c.telegram_chat_id) REGEXP '^-?[1-9][0-9]*
            AND EXISTS (SELECT 1 FROM vpn_panels p WHERE p.customer_id=c.id)
            AND NOT EXISTS (SELECT 1 FROM system_settings s
                WHERE s.setting_key=CONCAT('tg_user_',c.id) AND s.setting_value='0')";
        $stmt = Database::pdo()->prepare($sql . ($id ? ' AND c.id=?' : '') . ' ORDER BY c.name,c.id');
        $stmt->execute($id ? [$id] : []);
        return $stmt->fetchAll();
    }

    public static function targets(array $rows, string $target): array
    {
        $unique = [];
        foreach ($rows as $row) {
            if ($target !== 'all' && $target !== (string)$row['id']) continue;
            $chat = trim((string)$row['telegram_chat_id']);
            if ($chat === '' || $chat === '0') continue;
            $unique[$chat] ??= [(int)$row['id'],$chat];
        }
        return array_values($unique);
    }

    public static function format(string $title, string $body): string
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '' || !preg_match('/^.{1,100}$/uD',$title)
            || !preg_match('/^.{1,3500}$/usD',$body)) {
            throw new InvalidArgumentException('عنوان و متن را وارد کنید. حداکثر ۱۰۰ و ۳۵۰۰ نویسه مجاز است.');
        }
        return "📢 <b>".htmlspecialchars($title, ENT_NOQUOTES,'UTF-8')."</b>\n\n".
            htmlspecialchars($body, ENT_NOQUOTES,'UTF-8');
    }

    public static function dispatch(TelegramService $bot): array
    {
        if (SettingsService::get('telegram_notifications_enabled','1') !== '1' ||
            !trim((string)SettingsService::get('telegram_bot_token'))) {
            throw new InvalidArgumentException('توکن و فعال بودن اعلان‌ها را در ستاپ ربات بررسی کنید.');
        }
        $key = 'tg_announcement';
        $nonce = (string)($_POST['batch'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) throw new InvalidArgumentException('صفحه را تازه کنید.');
        if (isset($_POST['target'])) {
            $text = self::format((string)($_POST['title'] ?? ''),(string)($_POST['body'] ?? ''));
            $targets = self::targets(self::recipients(), (string)$_POST['target']);
            if (!$targets) throw new InvalidArgumentException('گیرنده فعالی انتخاب نشده است.');
            if (isset($_SESSION[$key]) && ($_SESSION[$key]['nonce'] === $nonce ||
                ($_SESSION[$key]['remaining'] && $_SESSION[$key]['expires'] > time()))) {
                throw new InvalidArgumentException('ارسال قبلی هنوز در جریان است. کمی بعد دوباره تلاش کنید.');
            }
            $_SESSION[$key] = ['nonce'=>$nonce,'remaining'=>array_reverse($targets),'text'=>$text,
                'expires'=>time()+90,'index'=>0];
        }
        $job = $_SESSION[$key] ?? [];
        if (empty($job['remaining']) || $job['nonce'] !== $nonce || $job['expires'] < time() ||
            $job['index'] !== (int)($_POST['index'] ?? -1)) {
            throw new InvalidArgumentException('ارسال متوقف شد. وضعیت را در فعالیت ربات بررسی کنید.');
        }
        [$id,$chat] = array_pop($job['remaining']);
        $job['index']++;
        $job['expires'] = time()+90;
        $text = $job['text'];
        if (!$job['remaining']) unset($job['text']);
        $_SESSION[$key] = $job;
        // Reserve this recipient before calling Telegram. Never replay an ambiguous POST.
        session_write_close();
        $row = self::recipients($id)[0] ?? null;
        $ok = false;
        if ($row && trim((string)$row['telegram_chat_id']) === $chat) {
            $ok = $bot->sendMessage($chat, $text);
        }
        TelegramPool::log('اطلاع‌رسانی', $ok, ($row['name'] ?? 'گیرنده').' #'.$id);
        return ['sent'=>$ok,'remaining'=>count($job['remaining'])];
    }
}

            AND EXISTS (SELECT 1 FROM vpn_panels p WHERE p.customer_id=c.id)
            AND NOT EXISTS (SELECT 1 FROM system_settings s
                WHERE s.setting_key=CONCAT('tg_user_',c.id) AND s.setting_value='0')";
        $stmt = Database::pdo()->prepare($sql . ($id ? ' AND c.id=?' : '') . ' ORDER BY c.name,c.id');
        $stmt->execute($id ? [$id] : []);
        return $stmt->fetchAll();
    }

    public static function targets(array $rows, string $target): array
    {
        $unique = [];
        foreach ($rows as $row) {
            if ($target !== 'all' && $target !== (string)$row['id']) continue;
            $chat = trim((string)$row['telegram_chat_id']);
            if ($chat === '' || $chat === '0') continue;
            $unique[$chat] ??= [(int)$row['id'],$chat];
        }
        return array_values($unique);
    }

    public static function format(string $title, string $body): string
    {
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '' || !preg_match('/^.{1,100}$/uD',$title)
            || !preg_match('/^.{1,3500}$/usD',$body)) {
            throw new InvalidArgumentException('عنوان و متن را وارد کنید. حداکثر ۱۰۰ و ۳۵۰۰ نویسه مجاز است.');
        }
        return "📢 <b>".htmlspecialchars($title, ENT_NOQUOTES,'UTF-8')."</b>\n\n".
            htmlspecialchars($body, ENT_NOQUOTES,'UTF-8');
    }

    public static function dispatch(TelegramService $bot): array
    {
        if (SettingsService::get('telegram_notifications_enabled','1') !== '1' ||
            !trim((string)SettingsService::get('telegram_bot_token'))) {
            throw new InvalidArgumentException('توکن و فعال بودن اعلان‌ها را در ستاپ ربات بررسی کنید.');
        }
        $key = 'tg_announcement';
        $nonce = (string)($_POST['batch'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D',$nonce)) throw new InvalidArgumentException('صفحه را تازه کنید.');
        if (isset($_POST['target'])) {
            $text = self::format((string)($_POST['title'] ?? ''),(string)($_POST['body'] ?? ''));
            $targets = self::targets(self::recipients(), (string)$_POST['target']);
            if (!$targets) throw new InvalidArgumentException('گیرنده فعالی انتخاب نشده است.');
            if (isset($_SESSION[$key]) && ($_SESSION[$key]['nonce'] === $nonce ||
                ($_SESSION[$key]['remaining'] && $_SESSION[$key]['expires'] > time()))) {
                throw new InvalidArgumentException('ارسال قبلی هنوز در جریان است. کمی بعد دوباره تلاش کنید.');
            }
            $_SESSION[$key] = ['nonce'=>$nonce,'remaining'=>array_reverse($targets),'text'=>$text,
                'expires'=>time()+90,'index'=>0];
        }
        $job = $_SESSION[$key] ?? [];
        if (empty($job['remaining']) || $job['nonce'] !== $nonce || $job['expires'] < time() ||
            $job['index'] !== (int)($_POST['index'] ?? -1)) {
            throw new InvalidArgumentException('ارسال متوقف شد. وضعیت را در فعالیت ربات بررسی کنید.');
        }
        [$id,$chat] = array_pop($job['remaining']);
        $job['index']++;
        $job['expires'] = time()+90;
        $text = $job['text'];
        if (!$job['remaining']) unset($job['text']);
        $_SESSION[$key] = $job;
        // Reserve this recipient before calling Telegram. Never replay an ambiguous POST.
        session_write_close();
        $row = self::recipients($id)[0] ?? null;
        $ok = false;
        if ($row && trim((string)$row['telegram_chat_id']) === $chat) {
            $ok = $bot->sendMessage($chat, $text);
        }
        TelegramPool::log('اطلاع‌رسانی', $ok, ($row['name'] ?? 'گیرنده').' #'.$id);
        return ['sent'=>$ok,'remaining'=>count($job['remaining'])];
    }
}
