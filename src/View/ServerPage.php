<?php
declare(strict_types=1);

namespace App\View;

use App\Services\ServerMonitor;


final class ServerPage
{
    public static function render(array $panels,array $servers,string $csrf,bool $tls=false,string $notice=''): string
    {
        $e = static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $linked = array_column($servers,null,'vpn_panel_id');
        if (!$tls) {
            $data = [];
            foreach ($panels as $p) {
                $id = (int)$p['id'];
                $s = $linked[$id] ?? null;
                $m = ServerMonitor::read($id);
                $data[] = [
                    'id'=>$id, 'name'=>$p['name'], 'host'=>parse_url($p['base_url'],PHP_URL_HOST),
                    'configured'=>!!$s, 'active'=>!empty($s['is_active']),
                    'user'=>$s['ssh_username'] ?? 'root', 'port'=>(int)($s['ssh_port'] ?? 22),
                    'stats'=>array_intersect_key($m, array_flip(['time','ok','ip','ping','started','load','ram','cpu','disk','mem','addresses','history','error']))
                ];
            }
            $json = json_encode($data, JSON_HEX_TAG|JSON_HEX_AMP|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
            $html = '<section id="sv" dir="rtl"><script type="application/json" id="sv-data">'.$json.'</script>'
                .($notice ? '<p role="status">'.$e($notice).'</p>' : '');
            return $html.<<<HTML
<div class="sv-overview">
  <div class="sv-line"><h2>سرورها</h2><button class="sv-primary" id="sv-all">↻ بررسی همه</button></div>
  <div class="sv-bar sv-box"><div id="sv-counts"></div><input id="sv-q" type="search" placeholder="جستجوی نام، دامنه یا IP" aria-label="جستجوی سرورها"></div>
</div>
<div class="sv-grid">
  <div class="sv-list sv-box"><h3>فهرست سرورها</h3><div id="sv-list"></div></div>
  <div id="sv-detail"></div>
</div>
<dialog id="sv-dialog" aria-label="تنظیمات SSH">
<form action="/admin/servers" method="post" id="sv-form">
{$csrf}<input type="hidden" name="panel">
<div class="sv-line"><h3>تنظیمات SSH · <bdi id="sv-name"></bdi></h3><button type="button" id="sv-close" aria-label="بستن">×</button></div>
<label>نام کاربری<input dir="ltr" name="user" required value="root"></label>
<label>پورت<input dir="ltr" type="number" name="port" min="1" max="65535" required value="22"></label>
<label>رمز عبور<input dir="ltr" name="password" type="password" autocomplete="new-password"></label>
<small>برای حفظ رمز یا کلید قبلی این فیلد را خالی بگذارید.</small>
<div id="sv-confirm" hidden>
<strong>تایید هویت سرور</strong>
<p>اثر انگشت را با اطلاعات معتبر ارائه‌دهنده سرور تطبیق دهید. در صورت مغایرت، پنجره را ببندید.</p>
<code dir="ltr" id="sv-endpoint"></code>
<code dir="ltr" id="sv-fingerprint"></code>
</div>
<p id="sv-feedback" role="status"></p>
<button id="sv-save" class="sv-primary" name="action" value="save">ذخیره و تست اتصال</button>
</form></dialog></section>
HTML;
        }
        $hint = 'انقضای گواهی ارائه‌شده روی پورت پنل · تمدید خودکار دامنه‌های فعال از ۲۱ روز مانده به انقضا با acme.sh و تنظیمات نصب x-ui';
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
            }
            $out .= '<button class="btn btn-secondary" name="action" value="check">بررسی اکنون</button></form></section>';
        }
        return $out.'</div>';
    }
}
