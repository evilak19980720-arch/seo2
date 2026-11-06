<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BannerTest extends TestCase
{
    public static function pictures(): array
    {
        $image = ['image' => ['src' => '/fallback.webp', 'avif' => null, 'width' => 800, 'height' => 400], 'alt' => 'Fallback description'];
        $gallery = ['image' => ['src' => '/gallery.webp', 'avif' => null, 'width' => 800, 'height' => 400], 'alt' => 'Gallery description'];

        return [
            'empty gallery uses fallback' => [[], [$image], 1],
            'short gallery uses fallback for later slide' => [[$gallery], [$image], 2],
            'no pictures renders artwork' => [[], [], 0],
        ];
    }

    #[DataProvider('pictures')]
    public function test_banner_keeps_picture_and_alt_together(array $gallery, array $fallbacks, int $count): void
    {
        $ctx = new class($gallery, $fallbacks)
        {
            public object $brand;

            public function __construct(private array $galleryImages, private array $fallbacks)
            {
                $this->brand = (object) ['product_name' => 'Galaxy Run'];
            }

            public function slotPicture(...$args) { return null; }
            public function gallery(...$args) { return $this->galleryImages; }
            public function primaryCta() { return null; }
            public function tagline() { return 'Play now'; }
            public function titleClass(...$args) { return ''; }
            public function fallbackImage(...$args) { return array_shift($this->fallbacks); }
        };

        $html = view('theme.blocks.banner', [
            'ctx' => $ctx, 'page' => null, 'variant' => 'slider', 'isFirst' => true,
            'data' => ['items' => [['title' => 'First slide'], ['title' => 'Second slide']]],
        ])->render();

        $this->assertSame($count, substr_count($html, '<picture>'));
        $this->assertStringContainsString('First slide', $html);
        $this->assertStringContainsString('Second slide', $html);
        if ($gallery !== []) {
            $this->assertStringContainsString('alt="Gallery description"', $html);
        }
        if ($fallbacks !== []) {
            $this->assertStringContainsString('alt="Fallback description"', $html);
        }
    }
}
