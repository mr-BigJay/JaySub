<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Encryption;
use RuntimeException;

final class PanelHostKey
{
    public static function pin(string $dir, int $id): string
    {
        return $dir.'/panel-'.$id.'.known_hosts';
    }

    public static function fingerprint(string $key): string
    {
        $raw = base64_decode($key,true);
        if ($raw === false || strlen($raw)!==51 || !str_starts_with($raw,pack('N',11).'ssh-ed25519'.pack('N',32))) {
            throw new RuntimeException('ساختار کلید میزبان نامعتبر است');
        }
        return 'SHA256:'.rtrim(base64_encode(hash('sha256',$raw,true)),'=');
    }

    public static function token(int $id,string $domain,string $ip,int $port,string $fingerprint,string $prior): string
    {
        return hash('sha256',json_encode([$id,$domain,$ip,$port,$fingerprint,$prior],JSON_THROW_ON_ERROR));
    }

    private static function readCommand(array $cmd): string
    {
        $p = proc_open($cmd,[['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes);
        if (!$p) throw new RuntimeException('اجرای ابزار بررسی SSH ممکن نشد');
        $out = stream_get_contents($pipes[1],65536);
        fclose($pipes[1]);
        proc_close($p);
        return (string)$out;
    }

    public static function scan(string $ip, int $port): string
    {
        if (!filter_var($ip,FILTER_VALIDATE_IP) || $port<1 || $port>65535) throw new RuntimeException('آدرس یا پورت مقصد نامعتبر است');
        $scan = self::readCommand(['ssh-keyscan','-T','6','-p',(string)$port,'-t','ed25519',$ip]);
        if (!preg_match('/^\S+\s+ssh-ed25519\s+([A-Za-z0-9+\/=]+)$/m',$scan,$match)) {
            throw new RuntimeException('کلید ED25519 دریافت نشد. پورت، دسترسی شبکه و نصب ssh-keyscan را بررسی کنید.');
        }
        $key = $match[1];
        return $key;
    }

    // Only the admin Save action can enroll a new key. Scheduled checks never replace pins.
    public static function enroll(int $id,array $input,Encryption $enc,?string $base): array
    {
        $dir = SshRemoteZip::sshStateDirectory($base);
        $pin = self::pin($dir,$id);
        $lock = fopen($pin.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('ذخیره دیگری در حال اجراست');
        try {
            $panel = PanelService::findById($id);
            if (!$panel || $id<1) throw new RuntimeException('پنل پیدا نشد');
            $old = SslServerService::findByPanelId($id);
            $user = trim((string)($input['user'] ?? '')) ?: 'root';
            $port = filter_var($input['port'] ?? 22,FILTER_VALIDATE_INT);
            $pass = (string)($input['password'] ?? '');
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D',$user) || $port<1 || $port>65535 || (!$old && $pass==='')) {
                throw new RuntimeException('کاربر، پورت و رمز اتصال را بررسی کنید');
            }
            if ($old && !$old['is_active']) throw new RuntimeException('ابتدا سرور را در بخش بکاپ SSL فعال کنید');
            $domain = ServerMonitor::domain($panel['base_url']);
            $ip = ServerMonitor::connectionIp($id,$domain);
            $key = self::scan($ip,$port);
            $fp = self::fingerprint($key);
            $alias = 'jaysub-panel-'.$id;
            $line = "$alias ssh-ed25519 $key\n";
            if (is_link($pin)) throw new RuntimeException('مسیر ذخیره نامعتبر است');
            $prior = is_file($pin) ? (string)file_get_contents($pin) : '';
            $previous = is_file($pin) ? $prior : null;
            $trusted = $prior === $line;
            if (!is_file($pin) && $old) {
                $old['panel_base_url'] = $panel['base_url'];
                $legacy = ServerMonitor::endpoint($old,$ip)['host_alias'];
                $prior = self::readCommand(['ssh-keygen','-F',$legacy,'-f',$dir.'/known_hosts']);
                foreach (explode("\n",$prior) as $entry) {
                    $parts = preg_split('/\s+/',trim($entry));
                    if (($parts[1] ?? '')==='ssh-ed25519' && ($parts[2] ?? '')===$key) $trusted=true;
                }
            }
            $token = self::token($id,$domain,$ip,$port,$fp,$prior);
            if (!$trusted && !hash_equals($token,(string)($input['approve_key'] ?? ''))) {
                return ['challenge'=>true,'ip'=>$ip,'domain'=>$domain,'port'=>$port,'fingerprint'=>$fp,'token'=>$token];
            }
            $tmp = tempnam($dir,'enroll-');
            if (!$tmp || file_put_contents($tmp,$line)!==strlen($line)) throw new RuntimeException('ثبت کلید ممکن نشد');
            $candidate = [
                'host'=>$ip,'host_alias'=>$alias,'require_known'=>true,'candidate_file'=>$tmp,
                'ssh_username'=>$user,'ssh_port'=>$port,'auth_type'=>$pass!==''?'password':$old['auth_type'],
                'ssh_secret_encrypted'=>$pass!==''?$enc->encrypt($pass):$old['ssh_secret_encrypted']
            ];
            $test = SshRemoteZip::runRemoteShell($candidate,$enc,'true',10,$base);
            if (!$test['ok']) throw new RuntimeException($test['error'] ?? 'ورود SSH ناموفق بود');
            if (!rename($tmp,$pin)) throw new RuntimeException('ذخیره کلید ممکن نشد');
            unset($tmp);
            try {
                ServerMonitor::save($id,$input,$enc);
            } catch (\Throwable $e) {
                if ($previous !== null) file_put_contents($pin,$previous,LOCK_EX);
                else unlink($pin);
                throw $e;
            }
            return ['saved'=>true];
        } finally {
            if (!empty($tmp) && is_file($tmp)) unlink($tmp);
            fclose($lock);
        }
    }
}
