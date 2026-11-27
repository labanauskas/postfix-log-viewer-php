<?php
declare(strict_types=1);

/*
 * PNG charts for e-mail reports, drawn locally with PHP GD (no external chart service:
 * mail statistics never leave the server). Images are made at 2x for sharp display.
 */

const CHART_COLORS = [
    'sent'     => [0x22, 0xC5, 0x5E],
    'deferred' => [0xF5, 0x9E, 0x0B],
    'bounced'  => [0xEF, 0x44, 0x44],
    'rejected' => [0xA8, 0x55, 0xF7],
    'error'    => [0xBE, 0x18, 0x5D],
    'warning'  => [0xEA, 0xB3, 0x08],
    'failed'   => [0xEF, 0x44, 0x44],
    'other'    => [0xA8, 0xA2, 0x9E],
];

function charts_available(): bool
{
    return function_exists('imagecreatetruecolor') && function_exists('imagepng');
}

function chart_font(bool $bold = false): ?string
{
    static $cache = [];
    if (array_key_exists((int)$bold, $cache)) {
        return $cache[(int)$bold];
    }
    $name = $bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf';
    $found = null;
    if (function_exists('imagettftext')) {
        foreach (['/usr/share/fonts/dejavu/', '/usr/share/fonts/truetype/dejavu/', '/usr/share/fonts/TTF/'] as $dir) {
            if (is_file($dir . $name)) {
                $found = $dir . $name;
                break;
            }
        }
        if ($found === null) {
            $hits = glob('/usr/share/fonts/*/' . $name) ?: glob('/usr/share/fonts/*/*/' . $name) ?: [];
            $found = $hits[0] ?? null;
        }
    }
    return $cache[(int)$bold] = $found;
}

function chart_color($im, array $rgb, int $alpha = 0): int
{
    return imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha);
}

/** Draw text. $align: l | c | r (relative to $x). $y is the baseline. Falls back to GD's built-in font. */
function chart_text($im, string $text, float $size, int $x, int $y, int $color, string $align = 'l', bool $bold = false): void
{
    $font = chart_font($bold);
    if ($font === null) {
        $f = $size >= 20 ? 5 : 3;
        $w = imagefontwidth($f) * strlen($text);
        $dx = $align === 'c' ? -intdiv($w, 2) : ($align === 'r' ? -$w : 0);
        imagestring($im, $f, $x + $dx, $y - imagefontheight($f), $text, $color);
        return;
    }
    $box = imagettfbbox($size, 0, $font, $text);
    $w = $box[2] - $box[0];
    $dx = $align === 'c' ? -intdiv($w, 2) : ($align === 'r' ? -$w : 0);
    imagettftext($im, $size, 0, $x + $dx, $y, $color, $font, $text);
}

function chart_png($im): string
{
    ob_start();
    imagepng($im, null, 9);
    imagedestroy($im);
    return (string)ob_get_clean();
}

/**
 * Donut chart. $segments: [[key, value], ...] (key from CHART_COLORS).
 * Returns PNG bytes, $size x $size pixels (shown at half size).
 */
function chart_donut(array $segments, string $center, string $sub, int $size = 360): string
{
    $ss = 3; // supersampling for smooth edges
    $big = $size * $ss;
    $im = imagecreatetruecolor($big, $big);
    $white = imagecolorallocate($im, 255, 255, 255);
    imagefill($im, 0, 0, $white);

    $total = array_sum(array_column($segments, 1));
    $cx = $cy = intdiv($big, 2);
    $outer = (int)($big * 0.96);
    $inner = (int)($outer * 0.64);

    if ($total <= 0) {
        imagefilledellipse($im, $cx, $cy, $outer, $outer, chart_color($im, [0xF5, 0xF5, 0xF4]));
    } else {
        $start = -90.0;
        $nonZero = count(array_filter($segments, static fn($s) => $s[1] > 0));
        foreach ($segments as [$key, $val]) {
            if ($val <= 0) {
                continue;
            }
            $sweep = $val / $total * 360;
            $end = $start + $sweep;
            $col = chart_color($im, CHART_COLORS[$key] ?? CHART_COLORS['other']);
            if ($nonZero === 1) {
                imagefilledellipse($im, $cx, $cy, $outer, $outer, $col);
            } else {
                imagefilledarc($im, $cx, $cy, $outer, $outer, (int)round($start), (int)round(max($end, $start + 1)), $col, IMG_ARC_PIE);
            }
            $start = $end;
        }
        // thin white separators between segments
        if ($nonZero > 1) {
            imagesetthickness($im, 2 * $ss);
            $a = -90.0;
            foreach ($segments as [, $val]) {
                if ($val <= 0) {
                    continue;
                }
                $rad = deg2rad($a);
                imageline($im, $cx, $cy, (int)($cx + cos($rad) * $outer / 2), (int)($cy + sin($rad) * $outer / 2), $white);
                $a += $val / $total * 360;
            }
            imagesetthickness($im, 1);
        }
    }
    imagefilledellipse($im, $cx, $cy, $inner, $inner, $white);

    $out = imagecreatetruecolor($size, $size);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $big, $big);
    imagedestroy($im);

    $dark = imagecolorallocate($out, 0x1C, 0x19, 0x17);
    $grey = imagecolorallocate($out, 0x78, 0x71, 0x6C);
    $c = intdiv($size, 2);
    chart_text($out, $center, $size * 0.085, $c, (int)($c + $size * 0.02), $dark, 'c', true);
    chart_text($out, $sub, $size * 0.036, $c, (int)($c + $size * 0.1), $grey, 'c');
    return chart_png($out);
}

/**
 * Stacked bar chart.
 * $labels: x labels (one per bar; '' to skip), $series: [[key, values[]], ...] stacked bottom to top.
 * Returns PNG bytes, $w x $h pixels (shown at half size).
 */
function chart_bars(array $labels, array $series, int $w = 1360, int $h = 440): string
{
    $im = imagecreatetruecolor($w, $h);
    $white = imagecolorallocate($im, 255, 255, 255);
    imagefill($im, 0, 0, $white);
    $grid = imagecolorallocate($im, 0xE7, 0xE5, 0xE4);
    $axis = imagecolorallocate($im, 0xA8, 0xA2, 0x9E);

    $n = count($labels);
    $totals = array_fill(0, $n, 0);
    foreach ($series as [, $vals]) {
        foreach ($vals as $i => $v) {
            $totals[$i] += (int)$v;
        }
    }
    $max = max(1, max($totals ?: [0]));
    // round the axis maximum up to a "nice" number
    $max = max(2, $max);
    $mag = 10 ** max(0, (int)floor(log10($max)));
    foreach ([1, 2, 3, 4, 5, 6, 8, 10] as $m) {
        if ($m * $mag >= $max) {
            $top = (int)ceil($m * $mag);
            break;
        }
    }
    $top ??= $max;

    $padL = 70; $padR = 10; $padT = 16; $padB = 44;
    $plotW = $w - $padL - $padR;
    $plotH = $h - $padT - $padB;
    $fs = 17.0;

    for ($g = 0; $g <= 2; $g++) {
        $y = (int)($padT + $plotH - $plotH * $g / 2);
        imageline($im, $padL, $y, $w - $padR, $y, $grid);
        chart_text($im, number_format((int)round($top * $g / 2)), $fs, $padL - 12, $y + 6, $axis, 'r');
    }

    $slot = $plotW / max(1, $n);
    $bw = max(2, (int)($slot * 0.72));
    foreach ($labels as $i => $label) {
        $x0 = (int)($padL + $slot * $i + ($slot - $bw) / 2);
        $yBase = $padT + $plotH;
        foreach ($series as [$key, $vals]) {
            $v = (int)($vals[$i] ?? 0);
            if ($v <= 0) {
                continue;
            }
            $hgt = max(2, (int)round($v / $top * $plotH));
            imagefilledrectangle($im, $x0, $yBase - $hgt, $x0 + $bw - 1, $yBase - 1,
                chart_color($im, CHART_COLORS[$key] ?? CHART_COLORS['other']));
            $yBase -= $hgt;
        }
        if ($label !== '') {
            chart_text($im, (string)$label, $fs, (int)($x0 + $bw / 2), $h - 12, $axis, 'c');
        }
    }
    return chart_png($im);
}
