<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Encryption;
use RuntimeException;

final class TelegramPool
{
    private static function cipher(): Encryption
    {
        $config = require dirname(__DIR__, 2) . '/config/config.php';
        return new Encryption($config['security']['encryption_key']);
    }

    public static function nodes(): array
    {
        $raw = SettingsService::get('telegram_pool');
        $nodes = $raw ? json_decode(self::cipher()->decrypt($raw), true, 20, JSON_THROW_ON_ERROR) : [];
        return array_map([self::class, 'upgradeNode'], $nodes);
    }

    /** Adapt single-user VLESS entries saved by PR 41 without changing route IDs. */
    public static function upgradeNode(array $node): array
    {
        $out = $node['outbound'];
        if ($out['protocol'] !== 'vless' || !isset($out['settings']['vnext'])) {
            return $node;
        }
        $servers = $out['settings']['vnext'];
        if (count($servers) !== 1 || count($servers[0]['users'] ?? []) !== 1) {
            throw new RuntimeException('Expected one VLESS endpoint and user');
        }
        $server = $servers[0];
        $user = $server['users'][0];
        $node['outbound']['settings'] = [
            'address' => $server['address'],
            'port' => $server['port'],
            'id' => $user['id'],
            'encryption' => $user['encryption'] ?? 'none',
            'flow' => $user['flow'] ?? '',
        ];
        return $node;
    }

    public static function save(array $nodes): void
    {
        $data = self::cipher()->encrypt(json_encode($nodes, JSON_THROW_ON_ERROR));
        if (count($nodes) > 10 || strlen($data) > 60000) throw new RuntimeException();
        SettingsService::set('telegram_pool', $data);
        SettingsService::set('telegram_pool_cursor', '0');
        if (!in_array(SettingsService::get('telegram_last_route'), array_column($nodes,'id'), true)) {
            SettingsService::set('telegram_last_route', null);
        }
    }

    public static function normalize(array $node): array
    {
        $type = $node['protocol'] ?? '';
        if (!in_array($type, ['vless','vmess','trojan','shadowsocks'], true)) throw new RuntimeException();
        $s = $node['settings'] ?? [];
        $server = match ($type) {
            'vless' => $s,
            'vmess' => $s['vnext'][0] ?? [],
            default => $s['servers'][0] ?? [],
        };
        $address = $server['address'] ?? '';
        $port = $server['port'] ?? 0;
        if (!is_string($address) || !(filter_var($address, FILTER_VALIDATE_IP) ||
            filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) ||
            !is_int($port) || $port < 1 || $port > 65535) throw new RuntimeException();
        $endpoint = compact('address','port');
        if ($type === 'vless' || $type === 'vmess') {
            $user = $type === 'vless' ? $server : $server['users'][0];
            $user = array_intersect_key($user, array_flip(['id','flow','encryption','alterId','security']));
            if (empty($user['id'])) throw new RuntimeException();
            $settings = ['vnext'=>[$endpoint + ['users'=>[$user]]]];
        } else {
            if (empty($server['password'])) throw new RuntimeException();
            $settings = ['servers'=>[$endpoint + array_intersect_key($server, ['password'=>1,'method'=>1])]];
        }
        $stream = $node['streamSettings'] ?? [];
        $net = $stream['network'] ?? '';
        $sec = $stream['security'] ?? '';
        if (!in_array($net, ['tcp','ws','grpc','xhttp','httpupgrade'], true) ||
            !in_array($sec, ['none','tls','reality'], true)) throw new RuntimeException();
        $out = ['network'=>$net,'security'=>$sec];
        $keys = match ($net) {
            'tcp'=>['header'], 'ws'=>['path','headers'], 'grpc'=>['serviceName','multiMode','authority'],
            default=>['path','host'],
        };
        $out[$net.'Settings'] = (object) array_intersect_key($stream[$net.'Settings'] ?? [], array_flip($keys));
        if ($sec !== 'none') {
            $keys = $sec === 'tls' ? ['serverName','fingerprint','alpn'] :
                ['serverName','fingerprint','publicKey','shortId','spiderX'];
            $out[$sec.'Settings'] = (object) array_intersect_key($stream[$sec.'Settings'], array_flip($keys));
        }
        // Keep the original fingerprint format for duplicate detection across upgrades.
        $id = substr(hash('sha256', json_encode([$type,$settings,$out], JSON_THROW_ON_ERROR)), 0, 20);
        $name = trim((string)($node['tag'] ?? '')) ?: $address;
        if (strlen($name) > 180) throw new RuntimeException();
        return self::upgradeNode(['id'=>$id,'name'=>$name,'outbound'=>['protocol'=>$type,'settings'=>$settings,'streamSettings'=>$out]]);
    }

    public static function binary(): ?string
    {
        if (!function_exists('proc_open') || !is_executable('/usr/bin/timeout')) return null;
        foreach (['/usr/local/bin/xray','/usr/bin/xray','/usr/local/x-ui/bin/xray-linux-amd64','/usr/local/x-ui/bin/xray-linux-arm64'] as $file) {
            if (is_executable($file)) return $file;
        }
        return null;
    }

    // One authenticated loopback listener per attempt. No credentials in argv or on disk.
    private static function tunnel(array $node, callable $call): ?array
    {
        $bin = self::binary();
        if (!$bin) return null;
        $port = random_int(20000, 59999);
        $pass = bin2hex(random_bytes(16));
        $config = ['log'=>['loglevel'=>'none'], 'inbounds'=>[[
            'listen'=>'127.0.0.1','port'=>$port,'protocol'=>'socks',
            'settings'=>['auth'=>'password','accounts'=>[['user'=>'bot','pass'=>$pass]]],
        ]], 'outbounds'=>[$node['outbound']]];
        $proc = proc_open(['/usr/bin/timeout','-k','1','30',$bin,'run','-format','json','-config','stdin:'],
            [['pipe','r'],['file','/dev/null','w'],['file','/dev/null','w']], $pipes, '/', ['PATH'=>'/usr/local/bin:/usr/bin:/bin']);
        if (!is_resource($proc)) return null;
        try {
            @fwrite($pipes[0], json_encode($config, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            for ($i=0; $i<40 && proc_get_status($proc)['running']; ++$i) {
                usleep(25000);
                $socket = @fsockopen('127.0.0.1', $port, $errno, $err, 0.1);
                if (!$socket) continue;
                fclose($socket);
                return $call("socks5h://bot:$pass@127.0.0.1:$port");
            }
            return null;
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    public static function route(array $nodes, string $method, callable $request): array
    {
        $last = SettingsService::get('telegram_last_route');
        $cursor = (int) SettingsService::get('telegram_pool_cursor', '0');
        if ($cursor >= count($nodes)) $cursor = 0;
        usort($nodes, fn($a,$b)=>($b['id']===$last) <=> ($a['id']===$last));
        $nodes = array_slice($nodes, $cursor);
        $deadline = microtime(true) + 18;
        foreach ($nodes as $index => $node) {
            if (microtime(true) >= $deadline) {
                SettingsService::set('telegram_pool_cursor', (string)($cursor + $index));
                return ['ok'=>false,'error'=>'بررسی همه مسیرها کامل نشد.'];
            }
            $result = self::tunnel($node, static function ($proxy) use ($request,$method,$node) {
                $probe = $request('getMe', [], $proxy);
                if (!$probe['ok'] && !($probe['telegram'] ?? false)) return null;
                // An API error (e.g. rejected token) still proves connectivity.
                SettingsService::set('telegram_last_route', $node['id']);
                SettingsService::set('telegram_pool_cursor','0');
                // Do not replay a possibly delivered POST after an ambiguous timeout.
                return !$probe['ok'] || $method === 'getMe' ? $probe : $request($method, null, $proxy);
            });
            if ($result !== null) return $result;

        }
        SettingsService::set('telegram_pool_cursor','0');
        if ($last && $nodes) {
            // Only the first failed sweep after a working route can clear it.
            $clear = \App\Core\Database::pdo()->prepare(
                "UPDATE system_settings SET setting_value=NULL WHERE setting_key='telegram_last_route' AND setting_value=?"
            );
            $clear->execute([$last]);
            if ($clear->rowCount() === 1) self::log('قطع ارتباط ربات با تلگرام', false, 'هیچ پروکسی پاسخ نداد');
        }
        return ['ok'=>false,'error'=>self::binary() ? 'هیچ مسیر پاسخ‌گو پیدا نشد.' : 'اجرای Xray در دسترس نیست.'];
    }

    public static function log(string $event, bool $ok, string $name = ''): void
    {
        try {
            self::history([time(),$event,$ok,$name]);
        } catch (\Throwable) {
            error_log('Telegram timeline unavailable');
        }
    }

    public static function history(?array $entry = null): array
    {
        $file = dirname(__DIR__,2).'/storage/telegram-activity.json';
        $fp = @fopen($file, 'c+');
        if (!$fp) throw new RuntimeException('Timeline storage unavailable');
        try {
            if (!flock($fp, $entry ? LOCK_EX : LOCK_SH)) return [];
            $events = json_decode(stream_get_contents($fp), true) ?: [];
            if ($entry) {
                array_unshift($events, $entry);
                $events = array_slice($events, 0, 100);
                rewind($fp);
                ftruncate($fp, 0);
                fwrite($fp, json_encode($events, JSON_UNESCAPED_UNICODE));
            }
            return $events;
        } finally {
            fclose($fp);
        }
    }
}
