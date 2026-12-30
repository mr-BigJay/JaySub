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

    public static function activity(): string
    {
        $html = '<header style="display:flex;align-items:center;justify-content:space-between"><h3>آخرین فعالیت ربات</h3><a class="btn btn-secondary" href="?tab=activity">به‌روزرسانی</a></header><small class="muted">۱۰۰ رویداد اخیر · ساعت تهران</small>';
        try {
            $events = TelegramPool::history();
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
