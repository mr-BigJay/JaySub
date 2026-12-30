<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class TelegramAlerts
{
    private const GB = 1073741824;

    public static function level(int $remaining): ?int
    {
        foreach ([0, 50, 100, 200] as $limit) {
            if ($remaining <= $limit * self::GB) return $limit;
        }
        return null;
    }

    public static function warningText(int $level): string
    {
        $gb = match ($level) { 200=>'۲۰۰', 100=>'۱۰۰', 50=>'۵۰', 0=>'۰' };
        return $level === 0 ? '🔴 حجم سرویس شما تمام شد.' :
            "⚠️ <b>هشدار مصرف</b>\n$gb گیگابایت از حجم سرویس شما باقی مانده است.";
    }

    public static function enabled(int $id): bool
    {
        return SettingsService::get('tg_user_'.$id, '1') === '1';
    }

    public static function update(int $id, string $action, string $chat): void
    {
        $db = Database::pdo();
        $check = $db->prepare('SELECT c.telegram_chat_id FROM customers c WHERE c.id=? AND EXISTS
            (SELECT 1 FROM vpn_panels p WHERE p.customer_id=c.id)');
        $check->execute([$id]);
        $row = $check->fetch();
        if (!$row) throw new \InvalidArgumentException('کاربر دارای پنل پیدا نشد.');
        if ($action === 'chat') {
            if (!preg_match('/^-?[1-9][0-9]{0,18}$/D', $chat)) {
                throw new \InvalidArgumentException('شناسه عددی تلگرام را وارد کنید.');
            }
            if ($chat !== (string)$row['telegram_chat_id']) {
                SettingsService::set('tg_invite_'.$id, null);
                SettingsService::set('tg_user_'.$id, '0');
                $db->prepare('UPDATE customers SET telegram_chat_id=? WHERE id=?')->execute([$chat,$id]);
            }
            return;
        }
        if ($action === 'on' && !TelegramStart::bound($row['telegram_chat_id'])) {
            throw new \InvalidArgumentException('اول شناسه تلگرام را ثبت کنید.');
        }
        if ($action === 'off') SettingsService::set('tg_invite_'.$id, null);
        SettingsService::set('tg_user_'.$id, $action === 'on' ? '1' : '0');
    }

    public static function notify(TelegramService $bot, array $customer, string $title, string $message): bool
    {
        $id = (int)$customer['id'];
        $chat = trim((string)$customer['telegram_chat_id']);
        if (!TelegramStart::bound($chat) || !$customer['is_active'] || !self::enabled($id)
            || SettingsService::get('telegram_notifications_enabled','1') !== '1') return false;
        $ok = false;
        try {
            try {
                $message = UsageLink::message($message, $id);
            } catch (\Throwable) {
                error_log('Usage link unavailable for customer '.$id);
            }
            $ok = $bot->sendMessage($chat, $message);
            return $ok;
        } finally {
            TelegramPool::log($title, $ok, $customer['name'].' · '.$customer['username'].' #'.$id);
        }
    }

    public static function check(TelegramService $bot, array $customer, int $sub, int $quota, int $total): void
    {
        if ($quota <= 0) return;
        $id = (int)$customer['id'];
        $remaining = max(0, $quota - $total);
        $level = self::level($remaining);
        $key = 'tg_threshold_'.$sub;
        $db = Database::pdo();
        $lock = $db->prepare('SELECT GET_LOCK(?,0)');
        $lock->execute([$key]);
        if ((int)$lock->fetchColumn() !== 1) return;
        try {
            $state = json_decode(SettingsService::get($key) ?? '{}', true) ?: [];
            // Recharge above a boundary re-arms only those boundaries crossed upwards.
            $sent = $state['sent'] ?? [];
            if ($quota > ($state['quota'] ?? 0)) {
                $sent = array_values(array_filter($sent, fn($n)=>$remaining <= $n*self::GB));
            }
            $next = ['quota'=>$quota,'sent'=>$sent];
            if ($state !== $next) SettingsService::set($key,json_encode($next));
            if ($level === null || in_array($level,$sent,true) || empty($customer['telegram_chat_id'])) return;
            $panel = $db->prepare('SELECT 1 FROM vpn_panels WHERE customer_id=? LIMIT 1');
            $panel->execute([$id]);
            if (!$panel->fetchColumn()) return;
            $title = $level === 0 ? 'اتمام حجم' : "هشدار $level گیگابایت";
            $text = self::warningText($level);
            if (self::notify($bot,$customer,$title,$text)) {
                // A jump over several levels should produce one actionable warning.
                $next['sent'] = array_values(array_filter([200,100,50,0], fn($n)=>$n >= $level));
                SettingsService::set($key,json_encode($next));
            }
        } finally {
            $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }
}
