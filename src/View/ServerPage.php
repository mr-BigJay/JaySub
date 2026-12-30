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
                    'stats'=>array_intersect_key($m, array_flip(['time','ok','ip','pending_ip','ping','started','load','ram','cpu','disk','mem','addresses','history','error']))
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
        return self::certificates($panels,$linked,$csrf);
    }

    private static function certificates(array $panels,array $linked,string $csrf): string
    {
        $e = static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $now = time();
        $items = [];
        $counts = ['bad'=>0,'soon'=>0,'valid'=>0];
        foreach ($panels as $panel) {
            $id = (int)$panel['id'];
            $m = ServerMonitor::read($id);
            $s = $linked[$id] ?? [];
            $expiry = (int)($m['expires'] ?? 0);
            $fresh = $now-($m['time'] ?? 0)<36*3600;
            $days = (int)floor(($expiry-$now)/86400);
            $tlsError = $m['tlsError'] ?? '';
            $tone = !$fresh || $tlsError || $expiry<=$now ? 'bad' : ($expiry-$now<=21*86400?'soon':'valid');
            ++$counts[$tone];
            $label = !$fresh ? 'نیاز به بررسی' : ($tlsError || !$expiry ? 'خطای گواهی' : ($expiry<=$now?'منقضی':($tone==='soon'?'نزدیک انقضا':'معتبر')));
            $left = !$expiry ? '—' : ($expiry<=$now?'پایان اعتبار':($days===0?'کمتر از یک روز':$days.' روز'));
            $ssh = empty($s['is_active']) ? 'غیرفعال' : (!$fresh || empty($m['ok'])?'نیاز به بررسی':'متصل');
            $when = static fn($ts)=>$ts ? date('Y/m/d · H:i',$ts) : '—';
            $detail = [];
            if ($tlsError) $detail[] = $tlsError;
            if (!empty($m['pending_ip'])) $detail[] = 'در انتظار تغییر DNS به '.$m['pending_ip'];
            if (!empty($m['renewed'])) $detail[] = $when($m['renewed']).' · '.($m['renew'] ?? '');
            $domain = parse_url($panel['base_url'],PHP_URL_HOST);
            $items[] = ['rank'=>array_search($tone,['bad','soon','valid'],true),'expiry'=>$expiry,'html'=>
                '<article class="cert-item cert-'.$tone.'"><header><bdi>'.$e($panel['name']).'</bdi><span>● '.$label.'</span></header>'
                .'<div class="cert-address" dir="ltr">'.$e($domain).'<br><small>'.$e($m['ip'] ?? '—').'</small></div>'
                .'<div class="cert-left"><strong>'.$left.'</strong> اعتبار باقی‌مانده</div>'
                .'<dl><div><dt>انقضا</dt><dd dir="ltr">'.$when($expiry).'</dd></div>'
                .'<div><dt>آخرین بررسی</dt><dd dir="ltr">'.$when($m['time'] ?? 0).'</dd></div>'
                .'<div><dt>اتصال SSH</dt><dd>'.$ssh.'</dd></div></dl>'
                .($detail?'<details><summary>جزئیات وضعیت</summary><p>'.$e(implode(' · ',$detail)).'</p></details>':'')
                .'<footer><a href="/admin/servers#server-'.$id.'">تنظیمات اتصال</a>'
                .'<form action="/admin/servers" method="post">'.$csrf.'<input type="hidden" name="panel" value="'.$id.'">'
                .'<input type="hidden" name="status" value="1"><button class="btn btn-secondary btn-sm">↻ بررسی اکنون</button></form></footer></article>'];
        }
        usort($items,static fn($a,$b)=>[$a['rank'],$a['expiry']]<=>[$b['rank'],$b['expiry']]);
        return '<section class="cert-board"><h2>وضعیت گواهی‌ها</h2>'
            .'<div class="cert-totals"><span class="cert-valid"><b>'.$counts['valid'].'</b> معتبر</span>'
            .'<span class="cert-soon"><b>'.$counts['soon'].'</b> نزدیک انقضا</span><span class="cert-bad"><b>'.$counts['bad'].'</b> نیاز به بررسی</span></div>'
            .'<p>تمدید خودکار دامنه‌های واجد شرایط از ۲۱ روز مانده به انقضا · زمان‌ها به وقت تهران</p>'
            .'<div class="cert-grid">'.(implode('',array_column($items,'html')) ?: 'پنلی ثبت نشده است.').'</div></section>';
    }
}
