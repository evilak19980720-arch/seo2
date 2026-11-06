<?php

namespace Tests\Unit;

use App\Support\ImageDecoder;
use PHPUnit\Framework\TestCase;

class ImageDecoderTest extends TestCase
{
    public function test_avif_is_decoded_to_real_logo_pixels(): void
    {
        if (! (gd_info()['AVIF Support'] ?? false) && (! class_exists(\Imagick::class) || ! \Imagick::queryFormats('AVIF'))) {
            $this->markTestSkipped('GD or Imagick with AVIF support is required.');
        }

        $image = ImageDecoder::decode(file_get_contents(__DIR__.'/../Fixtures/logo.avif'));

        $this->assertInstanceOf(\GdImage::class, $image);
        $this->assertSame(32, imagesx($image));
        $this->assertSame(32, imagesy($image));
        $pixel = imagecolorsforindex($image, imagecolorat($image, 16, 16));
        $this->assertGreaterThan(245, $pixel['red']);
        $this->assertLessThan(10, $pixel['green']);
        $this->assertLessThan(10, $pixel['blue']);
    }

    public function test_invalid_image_returns_null(): void
    {
        $this->assertNull(ImageDecoder::decode('not an image'));
        $this->assertNull(ImageDecoder::decode(''));
    }
}
