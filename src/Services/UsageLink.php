<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

final class UsageLink
{
    /** A rotation of the existing private token invalidates its alias as well. */
    public static function code(string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/iD', $token)) {
            throw new \InvalidArgumentException('Invalid usage token');
        }
        $code = '';
        for ($i = 0; ; ++$i) {
            foreach (unpack('C*', hash('sha256', "usage-url:$i:$token", true)) as $byte) {
                if ($byte >= 252) continue;
                $code .= 'abcdefghijklmnopqrstuvwxyz0123456789'[$byte % 36];
                if (strlen($code) === 16) return $code;
            }
        }
    }

    private static function key(string $code): string
    {
        return 'usage_' . substr(hash('sha256', $code), 0, 40);
    }

    public static function path(int $id): string
    {
        $token = CustomerService::ensureUsageViewToken($id);
        $code = self::code($token);
        $key = self::key($code);
        if (SettingsService::get($key) === null) {
            Database::pdo()->prepare('INSERT INTO system_settings (setting_key,setting_value)
                VALUES (?,?) ON DUPLICATE KEY UPDATE setting_key=setting_key')->execute([$key,(string)$id]);
        }
        return '/u/' . ((int)SettingsService::get($key) === $id ? $code : $token);
    }

    public static function resolve(string $code): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/iD', $code)) return CustomerService::findByUsageViewToken($code);
        if (!preg_match('/^[a-z0-9]{16}$/D', $code)) return null;
        $id = (int) SettingsService::get(self::key($code));
        if (!$id) return null;
        $row = CustomerService::findById($id);
        if (!$row || !$row['is_active'] || empty($row['usage_view_token'])) return null;
        return hash_equals(self::code($row['usage_view_token']), $code) ? $row : null;
    }

    public static function message(string $message, int $id): string
    {
        $config = require dirname(__DIR__,2).'/config/config.php';
        $base = rtrim(trim((string)($config['app']['url'] ?? '')), '/');
        if (!filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https') {
            error_log('Set app.url to HTTPS for Telegram usage links');
            return $message;
        }
        return $message . "\n\n📊 مشاهده مصرف\n" . htmlspecialchars($base.self::path($id), ENT_QUOTES, 'UTF-8');
    }
}
