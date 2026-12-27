<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Encryption;
use RuntimeException;

final class ServerMonitor
{
    private static function path(int $id): string
    {
        return dirname(__DIR__, 2).'/storage/server-health/'.$id.'.json';
    }

    public static function read(int $id): array
    {
        return json_decode((string)@file_get_contents(self::path($id)), true) ?: [];
    }

    public static function replaceState(int $id, array $data): void
    {
        $path = self::path($id);
        $tmp = tempnam(dirname($path), 'check');
        if (!$tmp || !file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))
            || !rename($tmp, $path)) throw new RuntimeException('ثبت وضعیت ناموفق بود');
    }

    public static function domain(string $url): string
    {
        $host = strtolower(trim((string)parse_url($url, PHP_URL_HOST), '[]'));
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && !filter_var($host, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('دامنه پنل نامعتبر است');
        }
        return $host;
    }

    public static function resolve(string $domain): string
    {
        if (filter_var($domain, FILTER_VALIDATE_IP)) return $domain;
        $ips = @gethostbynamel($domain) ?: [];
        $ip = $ips[0] ?? (@dns_get_record($domain, DNS_AAAA)[0]['ipv6'] ?? '');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) throw new RuntimeException('خطای DNS');
        return $ip;
    }

    public static function migrationLock(int $id)
    {
        $path = self::path($id);
        if (!is_dir(dirname($path))) @mkdir(dirname($path),0700,true);
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('بررسی سرور در حال اجراست؛ مجدد تلاش کنید');
        return $lock;
    }

    public static function connectionIp(int $id,string $domain): string
    {
        $pending = self::read($id)['pending_ip'] ?? '';
        return filter_var($pending,FILTER_VALIDATE_IP) ? $pending : self::resolve($domain);
    }

    public static function endpoint(array $server, ?string $ip = null): array
    {
        if (empty($server['panel_base_url'])) return $server;
        $domain = self::domain($server['panel_base_url']);
        $ip ??= self::connectionIp((int)($server['vpn_panel_id'] ?? 0),$domain);
        $anchor = trim($server['host']);
        if (!preg_match('/^[a-zA-Z0-9._:-]+$/D', $anchor) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D',$server['ssh_username'])) {
            throw new RuntimeException('شناسه SSH نامعتبر است');
        }
        $port = (int)$server['ssh_port'];
        $server['host_alias'] = $port === 22 ? $anchor : "[$anchor]:$port";
        $server['require_known'] = $anchor !== $ip && $anchor !== $domain;
        $server['host'] = $ip;
        return $server;
    }

    public static function latest(array $files): array
    {
        $out = [];
        foreach ($files as $file) {
            $id = $file['server_id'];
            if (!isset($out[$id]) || $file['mtime'] > $out[$id]['mtime']) $out[$id] = $file;
        }
        usort($out, fn($a,$b)=>$b['mtime'] <=> $a['mtime']);
        return $out;
    }

    public static function issues(): int
    {
        try {
            $n = 0;
            foreach (SslServerService::listAll() as $s) {
                if (!$s['is_active'] || !$s['vpn_panel_id']) continue;
                $state = self::read((int)$s['vpn_panel_id']);
                if (empty($state['ok']) || time()-$state['time'] > 36*3600) ++$n;
            }
            return $n;
        } catch (\Throwable) { return 0; }
    }

    public static function save(int $id, array $input, Encryption $enc): void
    {
        $panel = PanelService::findById($id);
        if (!$panel) throw new RuntimeException('پنل پیدا نشد');
        $s = SslServerService::findByPanelId($id);
        $user = trim((string)($input['user'] ?? '')) ?: 'root';
        $port = filter_var($input['port'] ?? 22, FILTER_VALIDATE_INT);
        $password = (string)($input['password'] ?? '');
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D',$user) || $port<1 || $port>65535 || (!$s && $password==='')) {
            throw new RuntimeException('نام کاربری، پورت یا رمز نامعتبر است');
        }
        $host = $s['host'] ?? self::domain($panel['base_url']);
        if ($s) {
            SslServerService::update((int)$s['id'],$id,$host,$port,$user,$password === '' ? $s['auth_type'] : 'password',$password,$s['cert_path'],$enc);
        } else {
            SslServerService::create($id,$host,$port,$user,'password',$password,'/root/cert',$enc);
        }
    }

    public static function delta(array $old, array $new): ?int
    {
        if (empty($old['boot']) || $old['boot'] !== $new['boot'] || $new['bytes'] < $old['bytes']) return null;
        return $new['bytes'] - $old['bytes'];
    }

    public static function check(int $id, array $config, Encryption $enc, bool $daily=false): void
    {
        $dir = dirname(self::path($id));
        if (!is_dir($dir) && !@mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('دسترسی storage را بررسی کنید');
        $lock = fopen(self::path($id).'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('بررسی در حال اجراست');
        try {
            $p = PanelService::findById($id);
            if (!$p) throw new RuntimeException('پنل موجود نیست');
            $old = self::read($id);
            $today = date('Y-m-d');
            if ($daily && ($old['day'] ?? '') === $today) return;
            $state = ['time'=>time(),'ok'=>false,'history'=>$old['history'] ?? [],'sample'=>$old['sample'] ?? null,
                'day'=>$daily ? $today : ($old['day'] ?? ''),'renewed'=>$old['renewed'] ?? 0,'renew'=>$old['renew'] ?? ''];
            try {
                $domain = self::domain($p['base_url']);
                $ip = $state['ip'] = self::connectionIp($id,$domain);
                if (!empty($old['pending_ip'])) {
                    try { $dns = self::resolve($domain); } catch (RuntimeException) { $dns = ''; }
                    if ($dns !== $ip) $state['pending_ip'] = $ip;
                }
                $state['ping'] = 'نامشخص';
                if (is_executable('/usr/bin/ping') && function_exists('exec')) {
                    exec('/usr/bin/ping -n -c1 -W2 '.escapeshellarg($ip).' 2>&1',$lines,$rc);
                    $state['ping'] = $rc===0 ? 'پاسخ داد' : 'بدون پاسخ';
                }
                $server = SslServerService::findByPanelId($id);
                if (!$server || !$server['is_active']) throw new RuntimeException($server ? 'غیرفعال' : 'SSH تنظیم نشده');
                $server['panel_base_url'] = $p['base_url'];
                $server = self::endpoint($server,$ip);
                $probe = <<<'SH'
set -eu
cpu_sample() { awk '/^cpu /{print $2+$3+$4+$5+$6+$7+$8+$9,$5+$6;exit}' /proc/stat; }
first=$(cpu_sample)
cat /proc/sys/kernel/random/boot_id
awk '/^btime /{print $2}' /proc/stat
awk '{print $1}' /proc/loadavg
awk '/MemTotal:/{t=$2}/MemAvailable:/{a=$2}END{if(t)printf "%.0f\n",100*(t-a)/t;else print "-"}' /proc/meminfo
awk -F'[: ]+' 'NR>2 && $0 !~ /lo:/ {sub(/^ +/,"");n+=$2+$10} END{printf "%.0f\n",n}' /proc/net/dev
if a=$(ip -o addr show scope global 2>/dev/null); then
  printf '%s\n' "$a" | awk '{print $4}' | paste -sd, -
else
  hostname -I 2>/dev/null || echo '-'
fi
sleep 1
awk -v a="$first" -v b="$(cpu_sample)" 'BEGIN{split(a,x);split(b,y);t=y[1]-x[1];if(t>0)printf "CPU=%.0f\n",100*(1-(y[2]-x[2])/t)}'
df -Pk / | awk 'NR==2 {print "DISK=" $3 "," $2}'
awk '/^MemTotal:/{t=$2}/^MemAvailable:/{a=$2}END{if(t) print "MEM=" t-a "," t}' /proc/meminfo
SH;
                $r = SshRemoteZip::runRemoteShell($server,$enc,'sh -c '.escapeshellarg($probe),20,$config['paths']['storage'] ?? null);
                if (!$r['ok']) throw new RuntimeException(mb_substr($r['error'] ?? 'خطای SSH',0,240));
                $v = explode("\n",trim($r['stdout']));
                if (!isset($v[4]) || !ctype_digit($v[1]) || !ctype_digit($v[4])) throw new RuntimeException('پاسخ آمار لینوکس نامعتبر است');
                $state += ['boot'=>$v[0],'started'=>(int)$v[1],'load'=>$v[2],'ram'=>$v[3],'bytes'=>(int)$v[4],'addresses'=>$v[5] ?? ''];
                foreach (array_slice($v,6) as $line) {
                    if (preg_match('/^CPU=(\d+)$/', $line, $match)) $state['cpu'] = min(100,(int)$match[1]);
                    if (preg_match('/^(MEM|DISK)=(\d+),(\d+)$/', $line, $match) && (int)$match[3]>0) {
                        $state[strtolower($match[1])] = [(int)$match[2]*1024,(int)$match[3]*1024];
                    }
                }
                $state['ok'] = true;
                if ($daily || !$state['sample'] || $state['sample']['boot'] !== $state['boot']) {
                    $prev = $state['sample'] ?? [];
                    $state['history'][] = ['time'=>time(),'delta'=>self::delta($prev,$state),'since'=>$prev['time'] ?? null,
                        'reboot'=>isset($prev['boot']) && $prev['boot']!==$state['boot'],'started'=>$state['started'],'ip'=>$ip];
                    $state['history'] = array_slice($state['history'],-31);
                    $state['sample'] = array_intersect_key($state,array_flip(['boot','bytes','time']));
                }
            } catch (\Throwable $e) { $state['error'] = $e->getMessage(); }
            try {
                if (!isset($ip)) throw new RuntimeException('DNS در دسترس نیست');
                $port = (int)(parse_url($p['base_url'],PHP_URL_PORT) ?: 443);
                $state['expires'] = self::certificate($ip,$domain,$port);
                if (!empty($old['expires']) && $state['renewed'] && $state['expires'] > $old['expires']) {
                    $state['renew'] = 'گواهی جدید روی پنل تایید شد';
                }
                if ($daily && empty($state['pending_ip']) && $state['ok'] && self::due($state['expires'],$state['renewed'],time()) && !filter_var($domain,FILTER_VALIDATE_IP)) {
                    $state['renewed'] = time();
                    $state['renew'] = 'در انتظار تایید';
                    self::replaceState($id,$state);
                    $state['renew'] = self::renew($server,$domain,$config,$enc);
                    $before = $state['expires'];
                    sleep(5);
                    $state['expires'] = self::certificate($ip,$domain,$port);
                    if ($state['expires'] > $before) $state['renew'] = 'تمدید و نصب تایید شد';
                }
            } catch (\Throwable $e) { $state['tlsError'] = $e->getMessage(); }
            self::replaceState($id,$state);
        } finally { fclose($lock); }
    }

    public static function due(int $expiry,int $last,int $now): bool
    {
        return $expiry <= $now+21*86400 && $last <= $now-3*86400;
    }

    private static function certificate(string $ip,string $domain,int $port): int
    {
        $context = stream_context_create(['ssl'=>['peer_name'=>$domain,'capture_peer_cert'=>true,
            'verify_peer'=>true,'verify_peer_name'=>true,'SNI_enabled'=>true]]);
        $addr = str_contains($ip,':') ? "[$ip]" : $ip;
        $socket = @stream_socket_client("tls://$addr:$port",$errno,$error,6,STREAM_CLIENT_CONNECT,$context);
        if (!$socket) {
            // Diagnostics only. An untrusted leaf must never trigger renewal or confirm success.
            $context = stream_context_create(['ssl'=>['peer_name'=>$domain,'capture_peer_cert'=>true,
                'verify_peer'=>false,'verify_peer_name'=>false,'SNI_enabled'=>true]]);
            $socket = @stream_socket_client("tls://$addr:$port",$errno,$error,6,STREAM_CLIENT_CONNECT,$context);
            if (!$socket) throw new RuntimeException('دریافت گواهی TLS پنل ناموفق بود');
            $leaf = stream_context_get_params($socket)['options']['ssl']['peer_certificate'];
            fclose($socket);
            $until = openssl_x509_parse($leaf)['validTo_time_t'] ?? 0;
            throw new RuntimeException('گواهی معتبر نیست یا دامنه مطابقت ندارد · انقضا '.date('Y/m/d H:i',$until));
        }
        $cert = stream_context_get_params($socket)['options']['ssl']['peer_certificate'];
        fclose($socket);
        $meta = openssl_x509_parse($cert);
        return (int)$meta['validTo_time_t'];
    }

    private static function renew(array $server,string $domain,array $config,Encryption $enc): string
    {
        $cmd = <<<'SH'
set -eu
d=$1
a="$HOME/.acme.sh/acme.sh"
test -x "$a" && command -v x-ui >/dev/null || exit 10
set -- --renew -d "$d" --force
if test -f "$HOME/.acme.sh/${d}_ecc/$d.conf"; then
  set -- "$@" --ecc
else
  test -f "$HOME/.acme.sh/$d/$d.conf" || exit 11
fi
"$a" "$@" >/dev/null 2>&1
SH;
        $r = SshRemoteZip::runRemoteShell($server,$enc,'sh -c '.escapeshellarg($cmd).' sh '.escapeshellarg($domain),300,$config['paths']['storage'] ?? null);
        return $r['ok'] ? 'تمدید اجرا شد، نصب روی پنل تایید نشده' : 'تمدید ناموفق؛ تنظیمات x-ui و acme.sh را بررسی کنید';
    }
}
