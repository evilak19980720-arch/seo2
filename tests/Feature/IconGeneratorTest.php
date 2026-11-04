<?php

namespace Tests\Feature;

use App\Models\Site;
use App\Services\Render\IconGenerator;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IconGeneratorTest extends TestCase
{
    public static function unusableLogos(): array
    {
        return [
            'corrupt image' => ['not an image'],
            'unsupported SVG' => ['<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16"/></svg>'],
            'empty file' => [''],
            'missing file' => [null],
        ];
    }

    #[DataProvider('unusableLogos')]
    public function test_unusable_logo_generates_letter_mark_icons(?string $contents): void
    {
        Storage::fake('media');
        Storage::fake('public');
        if ($contents !== null) {
            Storage::disk('media')->put('brand/logo.png', $contents);
        }

        $this->generate('brand/logo.png');
        $this->assertArtifacts();
        $icon = imagecreatefrompng($this->tmp.'/icon-192.png');
        $this->assertSame(0x123456, imagecolorat($icon, 0, 0));
    }

    public function test_valid_logo_is_used_for_icons(): void
    {
        Storage::fake('media');
        Storage::fake('public');
        $image = imagecreatetruecolor(32, 32);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagepng($image);
        Storage::disk('media')->put('brand/logo.png', ob_get_clean());

        $this->generate('brand/logo.png');
        $this->assertArtifacts();
        $icon = imagecreatefrompng($this->tmp.'/icon-192.png');
        $this->assertSame(0xff0000, imagecolorat($icon, 96, 96));
    }

    public function test_site_without_logo_generates_icons(): void
    {
        $this->generate(null);
        $this->assertArtifacts();
    }

    public function test_avif_logo_is_used_for_icons(): void
    {
        if (! (gd_info()['AVIF Support'] ?? false) && (! class_exists(\Imagick::class) || ! \Imagick::queryFormats('AVIF'))) {
            $this->markTestSkipped('GD or Imagick with AVIF support is required.');
        }
        Storage::fake('media');
        Storage::fake('public');
        Storage::disk('media')->put('brand/logo.avif', file_get_contents(__DIR__.'/../Fixtures/logo.avif'));

        $this->generate('brand/logo.avif');
        $this->assertArtifacts();
        $icon = imagecreatefrompng($this->tmp.'/icon-192.png');
        $pixel = imagecolorsforindex($icon, imagecolorat($icon, 96, 96));
        $this->assertGreaterThan(245, $pixel['red']);
        $this->assertLessThan(10, $pixel['green']);
        $this->assertLessThan(10, $pixel['blue']);
    }

    private function generate(?string $logoPath): void
    {
        IconGenerator::generate(new Site([
            'name' => 'Galaxy Run', 'locale' => 'pt-BR', 'logo_path' => $logoPath,
        ]), $this->tmp, [
            'primary' => '#123456', 'on_primary' => '#ffffff', 'background' => '#eeeeee',
        ]);
    }

    private function assertArtifacts(): void
    {
        foreach (['apple-touch-icon.png' => 180, 'icon-192.png' => 192, 'icon-512.png' => 512] as $file => $size) {
            $image = imagecreatefrompng($this->tmp.'/'.$file);
            $this->assertInstanceOf(\GdImage::class, $image);
            $this->assertSame($size, imagesx($image));
            $this->assertSame($size, imagesy($image));
        }
        $this->assertSame(pack('vvv', 0, 1, 2), substr(file_get_contents($this->tmp.'/favicon.ico'), 0, 6));
        $manifest = json_decode(file_get_contents($this->tmp.'/site.webmanifest'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Galaxy Run', $manifest['name']);
        $this->assertCount(2, $manifest['icons']);
    }
}
