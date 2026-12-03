<?php

namespace App\Support\Security;

use Illuminate\Filesystem\FilesystemAdapter;
use Symfony\Component\HttpFoundation\Response;

/** Serving files people uploaded without letting a disguised file run as a web page on our domain. */
final class SafeFile
{
    public const INLINE_IMAGES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** A download name with no path parts, quotes or control characters. */
    public static function name(string $name, string $fallback = 'file'): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|]+/u', '', $name) ?? '';
        $name = trim($name, " .\t");

        return $name === '' ? $fallback : mb_substr($name, 0, 150);
    }

    /**
     * Shows a picture in the browser only when its content really is a raster image
     * (a file named photo.png that holds HTML or SVG is downloaded instead), and
     * sandboxes every response so nothing in it can run scripts.
     */
    public static function serve(FilesystemAdapter $disk, string $path, ?string $name, bool $wantInline): Response
    {
        $name = self::name((string) $name);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($disk->path($path)) ?: 'application/octet-stream';
        $inline = $wantInline && in_array($mime, self::INLINE_IMAGES, true);

        $headers = ['Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self'; style-src 'unsafe-inline'", 'X-Content-Type-Options' => 'nosniff'];

        return $inline
            ? $disk->response($path, $name, ['Content-Type' => $mime] + $headers)
            : $disk->download($path, $name, ['Content-Type' => 'application/octet-stream'] + $headers);
    }
}
