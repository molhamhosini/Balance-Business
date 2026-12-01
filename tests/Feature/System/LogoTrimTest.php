<?php

namespace Tests\Feature\System;

use App\Support\LogoTrim;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LogoTrimTest extends TestCase
{
    public function test_empty_margins_around_a_logo_are_cut(): void
    {
        Storage::fake('public');
        $im = imagecreatetruecolor(400, 400);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagefilledrectangle($im, 100, 150, 299, 249, imagecolorallocate($im, 10, 120, 100));
        ob_start();
        imagepng($im);
        Storage::disk('public')->put('logos/a.png', ob_get_clean());

        $path = LogoTrim::path('logos/a.png');
        $this->assertStringStartsWith('logos/trimmed/', $path);
        [$w, $h] = getimagesize(Storage::disk('public')->path($path));
        $this->assertLessThan(230, $w);
        $this->assertLessThan(130, $h);
        $this->assertNull(LogoTrim::path(null));
    }
}
