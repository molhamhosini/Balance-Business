<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Company logos often carry wide empty (transparent or white) margins, which make the mark look
 * small on documents. This keeps a trimmed copy beside the original (rebuilt when the logo changes)
 * and falls back to the original file if trimming is not possible.
 */
final class LogoTrim
{
    /** Relative path on the public disk of the trimmed logo, or the original path. */
    public static function path(?string $logoPath): ?string
    {
        $disk = Storage::disk('public');
        if (! $logoPath || ! $disk->exists($logoPath)) {
            return null;
        }
        $src = $disk->path($logoPath);
        $out = 'logos/trimmed/'.md5($logoPath.'|'.filemtime($src)).'.png';
        if ($disk->exists($out)) {
            return $out;
        }
        try {
            $png = self::trim($src);
        } catch (\Throwable) {
            $png = null;
        }
        if (! $png) {
            return $logoPath;
        }
        $disk->put($out, $png);

        return $out;
    }

    public static function file(?string $logoPath): ?string
    {
        $p = self::path($logoPath);

        return $p ? Storage::disk('public')->path($p) : null;
    }

    public static function url(?string $logoPath): ?string
    {
        $p = self::path($logoPath);

        return $p ? asset('storage/'.$p) : null;
    }

    /** PNG bytes of the image cut to its visible content (small padding kept), or null when nothing to cut. */
    private static function trim(string $file): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $im = @imagecreatefromstring((string) file_get_contents($file));
        if (! $im) {
            return null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $step = max(1, intdiv(max($w, $h), 600)); // sample big images
        [$x0, $y0, $x1, $y1] = [$w, $h, -1, -1];
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $c = imagecolorat($im, $x, $y);
                $a = ($c >> 24) & 0x7F; // 127 = fully transparent
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                if ($a < 100 && ($r < 240 || $g < 240 || $b < 240)) {
                    $x0 = min($x0, $x);
                    $y0 = min($y0, $y);
                    $x1 = max($x1, $x);
                    $y1 = max($y1, $y);
                }
            }
        }
        if ($x1 < 0) {
            return null;
        }
        $pad = (int) round(max($x1 - $x0, $y1 - $y0) * 0.02) + $step;
        $x0 = max(0, $x0 - $pad);
        $y0 = max(0, $y0 - $pad);
        $x1 = min($w - 1, $x1 + $pad);
        $y1 = min($h - 1, $y1 + $pad);
        $cw = $x1 - $x0 + 1;
        $ch = $y1 - $y0 + 1;
        if ($cw * $ch > 0.9 * $w * $h) {
            return null; // already tight
        }
        $out = imagecreatetruecolor($cw, $ch);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopy($out, $im, 0, 0, $x0, $y0, $cw, $ch);
        ob_start();
        imagepng($out);

        return ob_get_clean();
    }
}
