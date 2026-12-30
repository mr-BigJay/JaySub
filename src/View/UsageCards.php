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
        $total = $quota > 0 ? self::amount($quota) : '—';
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
  <div dir="rtl" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.6rem;container-type:inline-size;margin-bottom:.5rem">
    <div><h2 class="uv-card-title">حجم باقی‌مانده</h2>
      <strong style="display:block;color:#46d8fa;font-size:min(5.8cqw,1.35rem);margin-top:.35rem">$balance</strong>
    </div>
    <div style="text-align:left"><h2 class="uv-card-title" style="text-align:left">حجم کل</h2>
      <strong style="display:block;font-size:min(5.8cqw,1.35rem);margin-top:.35rem">$total</strong>
    </div>
  </div>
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
        $svg = '<svg style="direction:ltr;display:block" viewBox="0 0 336 170" width="100%" aria-hidden="true">
          <defs><linearGradient id="uw-fill" x2="0" y2="1"><stop stop-color="#22d3ee" stop-opacity=".36"/><stop offset="1" stop-color="#3182f6" stop-opacity=".02"/></linearGradient></defs>';
        foreach ([0, .5, 1] as $fraction) {
            $y = 138 - 108 * $fraction;
            $tick = round($max * $fraction, 3);
            $svg .= "<path d='M52 $y H320' stroke='#2a384f' stroke-dasharray='3 3'/><text x='45' y='$y' text-anchor='end' font-size='10' fill='#9cb1ca'>$tick</text>";
        }
        $line = $dots = $controls = '';
        $start = null;
        foreach ($days as $i => $day) {
            $x = 54 + 44 * $i;
            $date = htmlspecialchars($day['label'], ENT_QUOTES, 'UTF-8');
            $label = $i === 6 ? 'امروز' : $date;
            $dots .= "<text x='$x' y='159' text-anchor='middle' font-size='10' fill='#b7c8de'>$label</text>";
            if ($day['bytes'] === null) continue;
            $y = round(138 - 108 * $day['bytes'] / (1024 ** 3) / $max, 2);
            // Match the SVG coordinates, keeping the whole day column tappable.
            $left = round(($x - 22) * 100 / 336, 5);
            $top = round($y * 100 / 170, 5);
            $amount = self::amount($day['bytes']);
            $name = strip_tags($amount);
            $checked = $i === array_key_last($values) ? ' checked' : '';
            $controls .= <<<HTML
<input class="uw-hit" type="radio" name="usage-day" style="left:$left%" aria-label="$label · $name"$checked>
<span class="uw-selection" aria-hidden="true">
  <i style="left:calc($left% + 6.54762%);top:$top%"></i>
  <b><bdi>$label</bdi> · $amount</b>
</span>
HTML;
            $start ??= $x;
            $line .= ($line === '' ? 'M' : ' L') . "$x $y";
            $dots .= "<circle cx='$x' cy='$y' r='4' fill='#111827' stroke='#42dcff' stroke-width='2'/>";
            if (!isset($days[$i + 1]['bytes'])) {
                $svg .= "<path d='$line V138 H$start Z' fill='url(#uw-fill)'/><path d='$line' stroke='#36d4fa' stroke-width='2.5' stroke-linejoin='round' fill='none'/>";
                $line = '';
                $start = null;
            }
        }
        return $html . <<<HTML
<style>
.uw-plot {position:relative;direction:ltr;margin-top:2.5rem}
.uw-plot input.uw-hit {position:absolute;top:0;width:13.09524%;height:100%;margin:0;opacity:0;cursor:pointer;z-index:1;touch-action:manipulation}
.uw-selection {display:none;pointer-events:none}
.uw-hit:checked + .uw-selection {display:block}
.uw-selection i {position:absolute;width:12px;height:12px;transform:translate(-50%,-50%);background:#55e3ff;border:2px solid white;border-radius:50%;box-shadow:0 0 0 5px #22d3ee38}
.uw-hit:focus-visible + .uw-selection i {outline:2px solid white;outline-offset:5px}
.uw-selection b {position:absolute;top:-2rem;left:0;direction:rtl;font-size:.85rem;color:#64e4ff;background:#123044;padding:.2rem .6rem;border-radius:8px}
</style>
<small style="color:#9cb1ca">گیگابایت · به وقت تهران</small>
<div class="uw-plot" role="radiogroup" aria-label="مصرف روزانه به گیگابایت">
  $svg$dots</svg>
  $controls
</div>
</section>
HTML;
    }
}
