<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/** Private images (signatures, stamps) embedded in printed documents as data URIs; never served by URL. */
final class DocImage
{
    public const DISK = 'local';

    public static function dataUri(?string $path): ?string
    {
        if (! $path || ! Storage::disk(self::DISK)->exists($path)) {
            return null;
        }
        $file = Storage::disk(self::DISK)->path($path);
        $mime = mime_content_type($file) ?: 'image/png';
        if (! str_starts_with($mime, 'image/')) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file));
    }

    /** Upload field settings shared by the signature and stamp inputs. */
    public static function upload(\Filament\Forms\Components\FileUpload $f, string $dir): \Filament\Forms\Components\FileUpload
    {
        return $f->image()->disk(self::DISK)->directory($dir)->visibility('private')
            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(2048)->imagePreviewHeight('90')
            ->helperText(__('A PNG with a transparent background looks best.'));
    }
}
