<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use RuntimeException;

final class MigrationSwitch
{
    public static function revision(array $s): string
    {
        $fields = ['id','vpn_panel_id','host','ssh_port','ssh_username','auth_type','ssh_secret_encrypted','cert_path','is_active','panel_base_url'];
        return hash('sha256',serialize(array_map(fn($k)=>(string)($s[$k] ?? ''),$fields)));
    }

    public static function identity(array $input): array
    {
        $domain = trim((string)$input['target_host']);
        $user = trim((string)($input['target_user'] ?? 'root'));
        if ((!filter_var($domain,FILTER_VALIDATE_IP) && !filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))
            || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]*$/D',$user)) throw new RuntimeException('مشخصات مقصد نامعتبر است');
        $ip = ServerMonitor::resolve($domain);
        $port = (int)($input['target_port'] ?? 22);
        $key = PanelHostKey::scan($ip,$port);
        $fingerprint = PanelHostKey::fingerprint($key);
        $token = PanelHostKey::token((int)$input['source_ssl_server_id'],$domain,$ip,$port,$fingerprint,$user);
        return compact('ip','key','fingerprint','token');
    }

    public static function sameMachine(array $source,string $ip): bool
    {
        foreach (array_merge([$source['host'],$source['current'] ?? ''],preg_split('/[,\s]+/',$source['addresses'] ?? '')) as $value) {
            if (@inet_pton(explode('/',$value)[0]) === inet_pton($ip)) return true;
        }
        return false;
    }

    public static function apply(array $job,array $source,array $target,string $certPath,string $dir): void
    {
        $id = (int)$job['panel_id'];
        $pin = PanelHostKey::pin($dir,$id);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        $installed = false;
        $before = null;
        try {
            $stmt = $pdo->prepare('SELECT id FROM ssl_servers WHERE id=? FOR UPDATE');
            $stmt->execute([$source['id']]);
            $stmt->fetchColumn();
            $stmt = $pdo->prepare('SELECT base_url FROM vpn_panels WHERE id=? FOR UPDATE');
            $stmt->execute([$id]);
            $url = (string)$stmt->fetchColumn();
            $now = SslServerService::findById((int)$source['id']);
            if (!$now || self::revision($now)!==$job['source_revision'] || (int)$now['vpn_panel_id']!==$id) {
                throw new RuntimeException('اطلاعات مبدأ هنگام انتقال تغییر کرده است');
            }
            $ip = $target['host'];
            $domain = ServerMonitor::domain($url);
            if (filter_var($domain,FILTER_VALIDATE_IP)) {
                $newUrl = preg_replace('~^(https?://)(?:\\[[^]]+\\]|[^:/]+)~i','${1}'.(str_contains($ip,':')?"[$ip]":$ip),$url);
                if (ServerMonitor::domain($newUrl)!==$ip) throw new RuntimeException('آدرس پنل نامعتبر');
                $pdo->prepare('UPDATE vpn_panels SET base_url=? WHERE id=?')->execute([$newUrl,$id]);
            }
            $pdo->prepare('UPDATE ssl_servers SET host=?,ssh_port=?,ssh_username=?,auth_type=?,ssh_secret_encrypted=?,cert_path=?,is_active=1,last_error=NULL,last_backup_at=NULL,updated_at=CURRENT_TIMESTAMP WHERE id=? AND vpn_panel_id=?')
                ->execute([$ip,$target['ssh_port'],$target['ssh_username'],$target['auth_type'],$target['ssh_secret_encrypted'],$certPath,$source['id'],$id]);
            if (is_link($pin)) throw new RuntimeException('مسیر کلید نامعتبر است');
            if (is_file($pin) && ($before=file_get_contents($pin))===false) throw new RuntimeException('خواندن کلید قبلی ناموفق بود');
            $priorState = ServerMonitor::read($id);
            if (!rename($target['candidate_file'],$pin)) throw new RuntimeException('ثبت کلید مقصد ناموفق بود');
            $installed = true;
            ServerMonitor::replaceState($id,['ip'=>$ip,'pending_ip'=>$ip,'ok'=>false,'history'=>[]]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($installed) {
                rename($pin,$target['candidate_file']);
                if ($before!==null) file_put_contents($pin,$before,LOCK_EX);
                ServerMonitor::replaceState($id,$priorState);
            }
            throw $e;
        }
    }
}
