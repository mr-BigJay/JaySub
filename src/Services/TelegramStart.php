<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use InvalidArgumentException;

final class TelegramStart
{
    public static function issue(int $id, TelegramService $bot): string
    {
        $row = self::customer($id);
        if (!$row || self::bound($row['telegram_chat_id'])) {
            throw new InvalidArgumentException('کاربر غیرفعال است، پنل ندارد یا قبلاً متصل شده است.');
        }
        $info = $bot->getBotInfo();
        $name = ltrim($info['username'] ?? '', '@');
        if (!$info['ok'] || !preg_match('/^[a-zA-Z0-9_]+$/D',$name)) {
            throw new InvalidArgumentException('ارتباط با ربات برقرار نشد. توکن و پروکسی را بررسی کنید.');
        }
        $code = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $payload = $id.'_'.$code;
        SettingsService::set('tg_invite_'.$id, (time()+86400).':'.hash('sha256',$payload));
        return 'https://t.me/'.$name.'?start='.$payload;
    }

    public static function bound(?string $chat): bool
    {
        return (bool)preg_match('/^-?[1-9][0-9]*$/D',trim((string)$chat));
    }

    private static function customer(int $id, bool $lock=false): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT c.id,c.name,c.telegram_chat_id FROM customers c
            WHERE c.id=? AND c.is_active=1 AND EXISTS (SELECT 1 FROM vpn_panels p WHERE p.customer_id=c.id)'
            .($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    public static function parse(array $update): ?array
    {
        $m = $update['message'] ?? [];
        $chat = (string)($m['chat']['id'] ?? '');
        if (($m['chat']['type'] ?? '') !== 'private' || !empty($m['from']['is_bot'])
            || !preg_match('/^[1-9][0-9]{0,18}$/D',$chat)
            || $chat !== (string)($m['from']['id'] ?? '')) return null;
        if (!preg_match('~^/start ([1-9][0-9]{0,17})_[A-Za-z0-9_-]{32}$~D',$m['text'] ?? '',$parts)) return null;
        return [(int)$parts[1],$chat,substr($m['text'],7)];
    }

    public static function valid(string $saved, string $payload, int $now): bool
    {
        [$expires,$digest] = array_pad(explode(':',$saved,2),2,'');
        return (int)$expires > $now && hash_equals($digest,hash('sha256',$payload));
    }

    private static function claim(int $id, string $chat, string $payload): ?array
    {
        $db = Database::pdo();
        $db->beginTransaction();
        try {
            $row = self::customer($id,true);
            $key = 'tg_invite_'.$id;
            $stmt = $db->prepare('SELECT setting_value FROM system_settings WHERE setting_key=? FOR UPDATE');
            $stmt->execute([$key]);
            if (!$row || self::bound($row['telegram_chat_id']) || !self::valid((string)$stmt->fetchColumn(),$payload,time())) {
                $db->rollBack();
                return null;
            }
            $db->prepare('UPDATE customers SET telegram_chat_id=? WHERE id=?')->execute([$chat,$id]);
            SettingsService::set('tg_user_'.$id,'1');
            $db->prepare('DELETE FROM system_settings WHERE setting_key=?')->execute([$key]);
            $db->commit();
            return $row;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function poll(): void
    {
        $db = Database::pdo();
        $pending = $db->query("SELECT 1 FROM system_settings WHERE setting_key LIKE 'tg_invite_%'
            AND CAST(SUBSTRING_INDEX(setting_value,':',1) AS UNSIGNED)>UNIX_TIMESTAMP() LIMIT 1");
        if (!$pending->fetchColumn()) return;
        $token = trim((string)SettingsService::get('telegram_bot_token'));
        if (!$token) return;
        $bot = new TelegramService($token);
        $key = 'tg_offset_'.substr(hash('sha256',$token),0,16);
        $offset = (int)SettingsService::get($key,'0');
        $response = $bot->apiRequest('getUpdates',[
            'offset'=>$offset,'timeout'=>0,'limit'=>100,'allowed_updates'=>'["message"]',
        ]);
        if (!$response['ok']) {
            throw new \RuntimeException('Polling failed', (int)($response['http_code'] ?? 0));
        }
        foreach ($response['data'] as $update) {
            $start = self::parse($update);
            $row = $start ? self::claim(...$start) : null;
            $offset = (int)$update['update_id']+1;
            SettingsService::set($key,(string)$offset);
            if (!$row) continue;
            $label = $row['name'].' #'.$row['id'];
            TelegramPool::log('اتصال حساب تلگرام',true,$label);
            $name = htmlspecialchars($row['name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $text = "✅ <b>اتصال با موفقیت انجام شد</b>\n\n$name عزیز، به سامانه اطلاع‌رسانی JayForce خوش آمدید.";
            if (SettingsService::get('telegram_notifications_enabled','1') === '1') {
                $text .= "\nهشدارهای مصرف و شارژ مجدد را در همین گفت‌وگو دریافت می‌کنید.";
            }
            try {
                $text = UsageLink::message($text,(int)$row['id']);
            } catch (\Throwable) {
                error_log('Telegram welcome link unavailable');
            }
            $ok = $bot->sendMessage($start[1],$text,true);
            TelegramPool::log('خوش‌آمدگویی',$ok,$label);
        }
    }
}
