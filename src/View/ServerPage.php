<?php
declare(strict_types=1);

namespace App\View;

use App\Services\ServerMonitor;
use App\Core\Format;

final class ServerPage
{
    public static function render(array $panels,array $servers,string $csrf,bool $tls=false,string $notice=''): string
    {
        $e = static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $linked = array_column($servers,null,'vpn_panel_id');
        $hint = $tls ? 'انقضای گواهی ارائه‌شده روی پورت پنل · تمدید خودکار دامنه‌های فعال از ۲۱ روز مانده به انقضا با acme.sh و تنظیمات نصب x-ui'
            : 'آدرس از DNS پنل دریافت می‌شود. اتصال و آمار روزانه بررسی می‌شوند. اطلاعات SSH با بکاپ SSL مشترک است.';
        $out = '<p class="muted">'.$hint.'</p>'.($notice ? '<p class="alert">'.$e($notice).'</p>' : '');
        $out .= '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),1fr));gap:16px;align-items:start">';
        foreach ($panels as $p) {
            $id = (int)$p['id'];
            $s = $linked[$id] ?? null;
            $m = ServerMonitor::read($id);
            $fresh = time()-($m['time'] ?? 0)<36*3600;
            $out .= '<section id="server-'.$id.'" class="ui-card stack" style="padding:18px;overflow-wrap:anywhere;scroll-margin-top:90px"><h3>'.$e($p['name']).'</h3>';
            $out .= '<div dir="ltr">'.$e(parse_url($p['base_url'],PHP_URL_HOST)).' · '.$e($m['ip'] ?? '—').'</div>';
            $out .= '<small class="muted">آخرین بررسی · '.(isset($m['time'])?date('Y/m/d H:i',$m['time']):'انجام نشده').'</small>';
            $form = '<form class="stack" method="post" action="/admin/servers">'.$csrf.'<input type="hidden" name="panel" value="'.$id.'">';
            if ($tls) {
                $days = isset($m['expires']) ? (int)floor(($m['expires']-time())/86400) : null;
                if ($days!==null) {
                    $out .= '<strong style="color:'.($days>21?'#34d399':'#fbbf24').'">'.($days<0?'منقضی شده':$days.' روز باقی مانده').' · '.date('Y/m/d H:i',$m['expires']).'</strong>';
                }
                $out .= '<span>'.$e($m['tlsError'] ?? '').'</span>';
                if (!empty($s['is_active']) && (!$fresh || empty($m['ok']))) $out .= '<small>تمدید نیازمند اتصال موفق SSH است</small>';
                if (empty($s['is_active'])) $out .= '<span>تمدید غیرفعال · اتصال SSH را تنظیم کنید</span>';
                if (!empty($m['renewed'])) $out .= '<small>'.date('Y/m/d H:i',$m['renewed']).' · '.$e($m['renew']).'</small>';
                $out .= '<a href="/admin/servers#server-'.$id.'">تنظیمات اتصال</a>'.$form.'<input type="hidden" name="status" value="1">';
            } else {
                $ok = $fresh && !empty($m['ok']) && !empty($s['is_active']);
                $label = !$s ? 'نیاز به تنظیم SSH' : (!$s['is_active']?'غیرفعال':(!$fresh?'نیاز به بررسی':($ok?'✓ متصل':'اتصال ناموفق')));
                $out .= '<strong style="color:'.($ok?'#34d399':'#fbbf24').'">'.$label.'</strong>';
                if (!empty($m['error'])) $out .= '<span class="alert alert-error">'.$e($m['error']).'</span>';
                $out .= '<small>پینگ · '.$e($m['ping'] ?? '—').'</small>';
                if (!empty($m['ok'])) {
                    $out .= '<div>آخرین راه‌اندازی · '.date('Y/m/d H:i',$m['started']).'</div><div>بار یک دقیقه · '.$e($m['load']).' &nbsp; حافظه · '.$e($m['ram']).'%</div><div>آدرس‌های شبکه</div><div dir="ltr">'.$e($m['addresses']).'</div>';
                }
                $out .= '<details><summary>مصرف روزانه و رویدادها</summary><p class="muted">مجموع دریافت و ارسال رابط‌های غیرلوپ‌بک بین دو نمونه. نمونه اول و بازه ریبوت قابل محاسبه نیست.</p>';
                foreach (array_reverse($m['history'] ?? []) as $h) {
                    $from = !empty($h['since']) ? date('m/d H:i',$h['since']).' تا ' : '';
                    $out .= '<p>'.$from.date('m/d H:i',$h['time']).' · '.$e($h['ip']).' · '.($h['delta']===null?'—':$e(Format::bytesAuto($h['delta']))).' '.($h['reboot']?' · ریبوت '.date('m/d H:i',$h['started']):'').'</p>';
                }
                $out .= '</details><details'.(!$s?' open':'').'><summary>تنظیمات SSH</summary>'.$form
                    .'<label>کاربر<input dir="ltr" name="user" required value="'.$e($s['ssh_username'] ?? 'root').'"></label>'
                    .'<label>پورت<input dir="ltr" type="number" min="1" max="65535" required name="port" value="'.(int)($s['ssh_port'] ?? 22).'"></label>'
                    .'<label>رمز عبور<input dir="ltr" type="password" autocomplete="new-password" name="password" '.(!$s?'required':'placeholder="خالی برای حفظ رمز یا کلید قبلی"').'></label>'
                    .'<button class="btn btn-primary" name="action" value="save">ذخیره و تست اتصال</button></form></details>'.$form;
            }
            $out .= '<button class="btn btn-secondary" name="action" value="check">بررسی اکنون</button></form></section>';
        }
        return $out.'</div>';
    }
}
