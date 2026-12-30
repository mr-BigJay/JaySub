<?php
declare(strict_types=1);

namespace App\View;

use App\Core\Format;
use App\Services\SettingsService;
use App\Services\TelegramPool;

final class TelegramPanel
{
    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function announcements(string $csrf, array $state): string
    {
        $rows = \App\Services\TelegramAnnouncement::recipients();
        $count = count(\App\Services\TelegramAnnouncement::targets($rows, 'all'));
        $options = '';
        foreach ($rows as $row) {
            $name = self::esc($row['name'].' · '.$row['username'].' #'.$row['id']);
            $options .= '<option value="'.(int)$row['id'].'">'.$name.'</option>';
        }
        $disabled = (!$count || !$state['enabled'] || $state['token'] === '') ? 'disabled' : '';
        $note = $disabled ? 'گیرندگان فعال، توکن و تنظیمات ارسال را بررسی کنید.' :
            'فقط کاربران فعال دارای پنل و شناسه تلگرام با اعلان روشن پیام می‌گیرند. هر گفت‌وگو یک‌بار.';
        $script = Assets::url('js/telegram-announce.js');
        return <<<HTML
<style>
#tg-news {display:grid;gap:1rem}
#tg-news label {display:grid;gap:.45rem;min-width:0}
#tg-news :is(input,textarea,select){background:#10182b;border:1px solid #354466;border-radius:12px;padding:.85rem;color:#eef2ff;width:100%;min-width:0;font:inherit;box-sizing:border-box}
#tg-news :focus{outline:2px solid #8865fa}
#tg-news textarea{resize:vertical;line-height:1.9}
#tg-news button{width:100%;min-height:46px}
</style>
<h3>اطلاع‌رسانی</h3>
<form id="tg-news" action="/admin/telegram?tab=announce" method="post">
$csrf<input type="hidden" name="action" value="announce">
<label>عنوان<input name="title" maxlength="100" placeholder="مثلاً تغییر زمان پشتیبانی" required></label>
<label>گیرنده<select name="target" required>
<option value="" selected disabled>انتخاب گیرنده</option>
<option value="all">همه کاربران فعال ($count گفت‌وگو)</option>
<optgroup label="کاربر خاص">$options</optgroup>
</select></label>
<small class="muted">$note</small>
<label>متن پیام<textarea rows="7" name="body" maxlength="3500" required placeholder="متن اطلاعیه را بنویسید…"></textarea></label>
<output role="status" aria-live="polite"></output>
<button type="submit" class="btn btn-primary" $disabled>ارسال</button>
</form>
<script defer src="$script"></script>
HTML;
    }

    public static function users(array $state, string $csrf): string
    {
        $query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        $page = max(1, (int)($_GET['page'] ?? 1));
        $db = \App\Core\Database::pdo();
        $where = " FROM customers c WHERE EXISTS (SELECT 1 FROM vpn_panels vp WHERE vp.customer_id=c.id)";
        $args = [];
        if ($query !== '') {
            $where .= ' AND (LOCATE(?,c.name)>0 OR LOCATE(?,c.username)>0 OR LOCATE(?,c.telegram_chat_id)>0)';
            $args = [$query,$query,$query];
        }
        $count = $db->prepare('SELECT COUNT(*)'.$where);
        $count->execute($args);
        $total = (int)$count->fetchColumn();
        $pages = max(1, (int)ceil($total/25));
        $page = min($page,$pages);
        $offset = ($page-1)*25;
        $stmt = $db->prepare("SELECT c.id,c.name,c.username,c.telegram_chat_id,c.is_active,
            (SELECT setting_value FROM system_settings WHERE setting_key=CONCAT('tg_user_',c.id)) AS pref,
            (SELECT s.quota_bytes FROM subscriptions s WHERE s.customer_id=c.id
             AND s.status IN ('active','exhausted') ORDER BY s.id DESC LIMIT 1) AS quota"
            .$where." ORDER BY c.is_active DESC,c.id DESC LIMIT 25 OFFSET $offset");
        $stmt->execute($args);
        $q = self::esc($query);
        $admin = self::esc($state['admin_chat_id'] ?: 'ثبت نشده');
        $html = <<<HTML
<style>
.tg-admin-page .tg-tabs:has(a[href$="tab=users"]){display:grid;grid-template-columns:repeat(auto-fit,minmax(96px,1fr))}
.tg-admin-page .tg-tabs .tg-tab{min-width:0}
.tgr-item{background:#10182b;border:1px solid #293550;border-radius:14px;padding:1rem;margin:.75rem 0;overflow-wrap:anywhere}
.tgr-line{display:flex;align-items:center;justify-content:space-between;gap:.6rem;flex-wrap:wrap}
.tgr-item small{display:block;color:#aabbd4;margin-top:.55rem}
.tgr-item bdi{color:#65dcfa}
.tgr-item summary{list-style:none;cursor:pointer;padding:.6rem;font-weight:bold;letter-spacing:2px}
.tgr-item summary::-webkit-details-marker{display:none}
.tgr-item details[open] summary{color:#65dcfa}
.tgr-item form{display:grid;gap:.45rem;background:#1a253e;border-radius:12px;padding:.7rem;margin-top:.5rem}
.tgr-item input[type=text]{min-width:0;width:100%;padding:.6rem;background:#10182b;border:1px solid #465374;color:white;border-radius:8px}
</style>
<div class="tgr-line"><h3>کاربران دارای پنل ($total)</h3><a href="/admin/telegram?tab=setup">تنظیمات ارسال</a></div>
<p class="muted">هشدار موجودی در ۲۰۰، ۱۰۰، ۵۰ گیگابایت و اتمام حجم · وضعیت هر ردیف مربوط به اعلان‌های همان کاربر است.</p>
<form action="/admin/telegram" method="get" class="tgr-line">
<input type="hidden" name="tab" value="users">
<input name="q" type="search" value="$q" style="min-width:0;flex:1;background:#10182b;color:inherit;border:1px solid #354466;border-radius:10px;padding:.7rem" placeholder="نام، نام کاربری یا Chat ID" aria-label="جستجوی گیرندگان">
<button class="btn btn-primary">جستجو</button></form>
HTML;
        if ($query !== '') $html .= '<a href="?tab=users">نمایش همه</a>';
        if (!$state['enabled']) $html .= '<p class="alert alert-error">ارسال اعلان مشتریان خاموش است.</p>';
        if ($state['token'] === '') $html .= '<p class="alert alert-error">توکن ربات ثبت نشده است.</p>';
        if (!$total) $html .= $query === '' ? '<p>هنوز پنلی به کاربر متصل نشده است.</p>' : '<p>موردی پیدا نشد.</p>';
        while ($row = $stmt->fetch()) {
            $html .= self::recipient($row, $csrf);
        }
        $html .= '<nav class="tgr-line">';
        foreach ([-1=>'قبلی',1=>'بعدی'] as $step=>$label) {
            $n = $page + $step;
            if ($n >= 1 && $n <= $pages) {
                $html .= '<a class="btn btn-secondary" href="?tab=users&amp;q='.rawurlencode($query).'&amp;page='.$n.'">'.$label.'</a>';
            }
        }
        return $html.'<script defer src="'.Assets::url('js/telegram-start.js').'"></script></nav><p class="muted">گیرنده پیام تست ادمین · <bdi>'.$admin.'</bdi></p>';
    }

    public static function recipient(array $row, string $csrf): string
    {
        $id = (int)$row['id'];
        $name = self::esc((string)$row['name']);
        $user = self::esc((string)$row['username']);
        $chat = self::esc((string)$row['telegram_chat_id']);
        $bound = \App\Services\TelegramStart::bound($chat);
        $on = $row['is_active'] && $bound && ($row['pref'] ?? '1') === '1';
        $color = $on ? '#34d399' : '#fb7185';
        $mark = $on ? '✓' : '×';
        $label = $on ? 'فعال' : 'غیرفعال';
        $status = match (true) {
            !$row['is_active'] => 'حساب غیرفعال',
            !$bound => 'در انتظار اتصال تلگرام',
            !$on => 'اعلان خاموش',
            $row['quota'] === null => 'بدون اشتراک جاری',
            (int)$row['quota'] <= 0 => 'بدون سقف مصرف',
            default => 'اعلان فعال',
        };
        $invite = !$bound && $row['is_active'] ? <<<HTML
      <button type="button" class="btn btn-primary" data-invite="issue">کپی لینک اختصاصی ربات</button>
      <small>یک‌بارمصرف · معتبر تا ۲۴ ساعت · ساخت لینک جدید، قبلی را باطل می‌کند. فقط برای خود مشتری بفرستید.</small>
      <input type="text" readonly hidden dir="ltr" aria-label="لینک اختصاصی ربات" data-invite-url>
      <small role="status" data-invite-status></small>
      <button type="button" class="btn btn-secondary" data-invite="revoke">لغو لینک قبلی</button>
HTML : '<small>برای حساب متصل، تغییر شناسه فقط به‌صورت دستی انجام می‌شود.</small>';
        return <<<HTML
<article class="tgr-item" style="position:relative">
  <div style="padding-left:5rem"><strong>$name <bdi>$user</bdi></strong>
  <small>$status · <bdi dir="ltr">$chat</bdi></small></div>
  <span title="$label" role="img" aria-label="$label" style="position:absolute;left:3.5rem;top:1.4rem;background:$color;border-radius:50%;display:grid;place-items:center;width:23px;height:23px;color:#091327;font-weight:900">$mark</span>
  <details name="tg-actions"><summary style="position:absolute;left:.4rem;top:.7rem" aria-label="منوی $name">•••</summary>
    <form method="post">
      $csrf<input type="hidden" name="action" value="recipient"><input type="hidden" name="customer" value="$id">
      $invite
      <button class="btn btn-secondary" name="mode" value="on">فعال</button>
      <button class="btn btn-secondary" name="mode" value="off">غیرفعال</button>
      <label>شناسه عددی تلگرام<input type="text" name="chat" dir="ltr" value="$chat"></label>
      <button class="btn btn-primary" name="mode" value="chat">ذخیره شناسه</button>
      <small>بعد از تغییر شناسه، ارسال را دوباره فعال کنید.</small>
      <a href="/admin/customers/$id">مدیریت کاربر</a>
    </form>
  </details>
</article>
HTML;
    }

    public static function activity(): string
    {
        $html = '<header style="display:flex;align-items:center;justify-content:space-between"><h3>آخرین فعالیت ربات</h3><a class="btn btn-secondary" href="?tab=activity">به‌روزرسانی</a></header><small class="muted">۱۰۰ رویداد اخیر · ساعت تهران</small>';
        try {
            $events = array_filter(TelegramPool::history(), static fn($e) =>
                !in_array($e[1], ['افزودن پروکسی','حذف پروکسی','انتخاب اتصال مستقیم','اتصال به پروکسی','بررسی ربات','ارسال پیام','درخواست ربات'], true));
        } catch (\Throwable) {
            return $html . '<p class="alert alert-error">دسترسی به فایل فعالیت در storage را بررسی کنید.</p>';
        }
        if (!$events) return $html . '<p>هنوز رویدادی ثبت نشده است.</p>';
        foreach ($events as [$ts,$event,$ok,$note]) {
            $color = $ok ? '#48e5ae' : '#ff879f';
            $result = $ok ? 'موفق' : 'ناموفق';
            $time = Format::dateTehran('Y/m/d H:i:s', $ts);
            $html .= '<article style="border-right:2px solid #334466;margin-right:.5rem;padding:1rem 1rem .5rem;overflow-wrap:anywhere">
                <span style="display:inline-block;margin-right:-1.45rem;color:'.$color.'">●</span> <strong>'.self::esc($event).'</strong>
                <small style="color:'.$color.'">'.$result.'</small>
                <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:.5rem;margin-top:.4rem" class="muted"><bdi>'.self::esc($note).'</bdi><time dir="ltr">'.$time.'</time></div></article>';
        }
        return $html;
    }

    public static function pool(string $csrf, bool $enabled): string
    {
        try {
            $nodes = TelegramPool::nodes();
        } catch (\Throwable) {
            return '<p class="alert alert-error">خواندن فهرست ممکن نشد. کلید رمزگذاری پنل را بررسی کنید.</p>';
        }
        $last = SettingsService::get('telegram_last_route');
        $import = Assets::url('js/outbound-import.js');
        $script = Assets::url('js/telegram-pool.js');
        $status = $enabled ? 'فعال' : 'غیرفعال';
        $warn = TelegramPool::binary() ? '' : '<p class="alert alert-error">اجرای Xray روی سرور پنل در دسترس نیست. نصب Xray و دسترسی PHP به proc_open و timeout را بررسی کنید.</p>';
        $html = <<<HTML
<script defer src="$import"></script><script defer src="$script"></script>
<h3>انتخاب خودکار پروکسی · $status</h3>
$warn
<form method="post" id="tg-add" action="?tab=proxy">
$csrf<input type="hidden" name="action" value="pool_add"><input name="node" type="hidden">
<div style="display:flex;gap:.45rem">
<input id="tg-link" type="password" dir="ltr" autocomplete="off" style="min-width:0;flex:1" aria-label="لینک کانفیگ" placeholder="vless://  vmess://  trojan://  ss://" required>
<button class="btn btn-primary">افزودن</button></div>
<p class="muted" id="tg-note" role="status">با چسباندن لینک، مسیر ذخیره و انتخاب خودکار فعال می‌شود. در صورت قطع همه مسیرها، ارسال مستقیم انجام نمی‌شود.</p>
</form>
HTML;
        if (!$nodes) $html .= '<p class="muted">هنوز مسیری اضافه نشده است.</p>';
        foreach ($nodes as $node) {
            $id = self::esc($node['id']);
            $name = self::esc($node['name']);
            $type = self::esc($node['outbound']['protocol']);
            $tag = $enabled && $id === $last ? '<small style="color:#48e5ae">● آخرین اتصال موفق</small>' : '';
            $html .= <<<HTML
<form action="?tab=proxy" method="post" style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;margin:.5rem 0;padding:.85rem;border:1px solid #303c56;border-radius:14px;background:#101729">
$csrf<input type="hidden" name="id" value="$id">
<div style="overflow-wrap:anywhere"><strong><bdi>$name</bdi></strong><br><small class="muted">$type</small> $tag</div>
<button class="btn btn-secondary" name="action" value="pool_delete">حذف</button></form>
HTML;
        }
        $html .= '<form method="post" action="?tab=proxy" class="toolbar" style="margin:1rem 0">'.$csrf;
        if ($nodes) $html .= '<button class="btn btn-primary" name="action" value="pool_test">'.($enabled ? 'بررسی اتصال' : 'فعال‌سازی و بررسی').'</button>';
        if ($enabled) $html .= '<button class="btn btn-secondary" name="action" value="pool_disable">اتصال مستقیم</button>';
        return $html.'</form>';
    }
}
