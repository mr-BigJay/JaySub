<?php
declare(strict_types=1);

namespace App\View;

final class UsageCards
{
    private static function amount(?float $bytes): string
    {
        if ($bytes === null) return '—';
        $gb = $bytes / (1024 ** 3);
        $value = $gb > 0 && $gb < 0.01 ? '&lt;0.01' : number_format($gb, 2);
        return '<bdi dir="ltr">' . $value . ' <small>GB</small></bdi>';
    }

    public static function balance(float $left, float $quota, array $week, string $status): string
    {
        $balance = $quota > 0 ? self::amount($left) : 'بدون سقف ثبت‌شده';
        $avg = $week['average'] ?? null;
        $today = self::amount($week['days'][6]['bytes'] ?? null);
        $mean = self::amount($avg);
        $hint = 'برای برآورد زمان اتمام حجم، حداقل ۳ روز آمار کامل لازم است.';
        if ($avg !== null) {
            $count = (int) $week['count'];
            $hint = "میانگین بر اساس $count روز از ۶ روز گذشته";
            if ($avg > 0 && $left > 0 && $status === 'active') {
                $days = $left / $avg;
                $duration = $days < 1 ? 'کمتر از یک روز' : 'حدود ' . number_format($days) . ' روز';
                $hint = "تا اتمام حجم $duration · بر اساس مصرف $count روز";
            }
        }
        if ($quota > 0 && $left <= 0) $hint = 'حجم اشتراک تمام شده است.';
        elseif ($quota <= 0 || $status !== 'active') $hint = '';
        return <<<HTML
<section class="uv-card" style="background:radial-gradient(ellipse at 0 0,#10354c,transparent 72%),#111827">
  <h2 class="uv-card-title">حجم باقی‌مانده</h2>
  <strong style="display:block;color:#46d8fa;font-size:clamp(1.45rem,7vw,2rem);margin:.35rem 0">$balance</strong>
  <div style="font-size:.78rem;color:#b1c6dc">$hint</div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem;border-top:1px solid #253449;margin-top:1rem;padding-top:.8rem">
    <div><small>امروز تا این لحظه</small><br><strong>$today</strong></div>
    <div><small>میانگین روزانه</small><br><strong>$mean</strong></div>
  </div>
</section>
HTML;
    }

    public static function chart(array $days): string
    {
        $html = '<section class="uv-card"><h2 class="uv-card-title">مصرف ۷ روز اخیر</h2>';
        $values = array_filter(array_column($days, 'bytes'), 'is_int');
        if (!$values) return $html . '<p class="muted">هنوز داده کافی برای نمایش مصرف روزانه نداریم.</p></section>';
        $max = max(0.01, ceil(max($values) / (1024 ** 3) * 100) / 100);
        $svg = '<svg dir="ltr" viewBox="0 0 336 170" width="100%" role="img" aria-label="مصرف روزانه به گیگابایت، جزئیات در پایین نمودار">
          <defs><linearGradient id="uw-fill" x2="0" y2="1"><stop stop-color="#22d3ee" stop-opacity=".36"/><stop offset="1" stop-color="#3182f6" stop-opacity=".02"/></linearGradient></defs>';
        foreach ([0, .5, 1] as $fraction) {
            $y = 138 - 108 * $fraction;
            $tick = round($max * $fraction, 3);
            $svg .= "<path d='M52 $y H320' stroke='#2a384f' stroke-dasharray='3 3'/><text x='45' y='$y' text-anchor='end' font-size='10' fill='#9cb1ca'>$tick</text>";
        }
        $line = $dots = $rows = '';
        $start = null;
        foreach ($days as $i => $day) {
            $x = 54 + 44 * $i;
            $date = htmlspecialchars($day['label'], ENT_QUOTES, 'UTF-8');
            $label = $i === 6 ? 'امروز' : $date;
            $dots .= "<text x='$x' y='159' text-anchor='middle' font-size='10' fill='#b7c8de'>$label</text>";
            $amount = $day['bytes'] === null ? 'داده کافی نیست' : self::amount($day['bytes']);
            $rows = "<div style='display:flex;justify-content:space-between;padding:.5rem 0;border-bottom:1px solid #243247'><bdi>$label</bdi>$amount</div>" . $rows;
            if ($day['bytes'] === null) continue;
            $y = round(138 - 108 * $day['bytes'] / (1024 ** 3) / $max, 2);
            $start ??= $x;
            $line .= ($line === '' ? 'M' : ' L') . "$x $y";
            $dots .= "<circle cx='$x' cy='$y' r='4' fill='#111827' stroke='#42dcff' stroke-width='2'/>";
            if (!isset($days[$i + 1]['bytes'])) {
                $svg .= "<path d='$line V138 H$start Z' fill='url(#uw-fill)'/><path d='$line' stroke='#36d4fa' stroke-width='2.5' stroke-linejoin='round' fill='none'/>";
                $line = '';
                $start = null;
            }
        }
        return $html . '<small style="color:#9cb1ca">گیگابایت · به وقت تهران</small>' . $svg . $dots .
            '</svg><details style="font-size:.82rem"><summary style="cursor:pointer;color:#53d9ff;padding:.5rem 0">جزئیات روزانه</summary>' .
            $rows . '<p>فقط مصرف ثبت‌شده بین نمونه‌های همان روز محاسبه می‌شود. آمار امروز و روزهای با ثبت ناقص ممکن است کمتر از مصرف واقعی باشد.</p></details></section>';
    }
}
