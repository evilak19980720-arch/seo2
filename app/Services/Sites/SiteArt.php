<?php

namespace App\Services\Sites;

use App\Enums\AiPurpose;
use App\Models\Site;
use App\Services\Ai\AiManager;
use App\Services\Render\MediaPublisher;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Render\ThemeContext;
use App\Support\Media;
use App\Support\Settings;
use Illuminate\Support\Str;

/**
 * The one AI picture of a site: the home page's first-screen hero / banner,
 * drawn once in the site's own style when the brand has no picture of its
 * own, and kept on regeneration. Every other place shows real or reference
 * pictures only (user decision 2026-11-02).
 */
class SiteArt
{
    /** Art directions; each site gets one, so sites of the network differ. */
    protected const STYLES = [
        'cinematic 3D render, soft volumetric light, depth of field',
        'bold flat vector illustration, clean shapes, subtle grain',
        'vibrant neon glow, dark ambient background, glossy highlights',
        'painterly digital art, rich textures, warm rim light',
        'isometric 3D scene, toy-like materials, bright studio light',
        'dreamy gradient illustration, floating elements, soft shadows',
    ];

    public function __construct(protected AiManager $ai) {}

    public function context(Site $site): ThemeContext
    {
        return new ThemeContext($site, new MediaPublisher(StaticSiteBuilder::dirFor($site), $site->domain?->name));
    }

    /**
     * The home page's first-screen picture when it still needs an AI picture: no real picture for it
     * and none drawn yet. No other place of a site gets AI pictures.
     *
     * @return array<int, string>
     */
    public function missing(Site $site, ?ThemeContext $ctx = null): array
    {
        if ((int) Settings::get('ai_images_per_site', 1) <= 0) {
            return [];
        }
        $ctx ??= $this->context($site);
        $slot = $ctx->aiSlot();
        if ($slot === null || $ctx->realPictures()->isNotEmpty() || filled($site->ai_images[$slot]['path'] ?? null)) {
            return [];
        }

        return [$slot];
    }

    public function canDraw(): bool
    {
        return $this->ai->candidates(AiPurpose::Image)->isNotEmpty();
    }

    /**
     * Draw the missing picture and save it.
     *
     * @param  callable(string): void|null  $progress
     * @return int pictures made
     */
    public function draw(Site $site, ?callable $progress = null): int
    {
        $ctx = $this->context($site);
        $made = 0;
        foreach ($this->missing($site, $ctx) as $slot) {
            [$block, $type] = explode(':', $slot, 2);
            $binary = $this->ai->image($this->prompt($site, $ctx, $block, $type), $site);
            if ($binary === null) {
                $progress && $progress('AI 首屏大图生成失败，用参考站图片或默认设计');
                break;
            }
            $info = @getimagesizefromstring($binary);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? 'png';
            $path = "art/{$site->id}/".Str::slug($slot).'-'.substr(md5($binary), 0, 10).".{$ext}";
            if (! Media::put($path, $binary)) {
                continue;
            }
            $images = (array) $site->fresh()->ai_images;
            $images[$slot] = ['path' => $path, 'alt' => Str::limit(($ctx->pages->get($type)->title ?? $site->product_name).' – '.$site->product_name, 120, '')];
            $site->forceFill(['ai_images' => $images])->save();
            $made++;
            $progress && $progress('AI 首屏大图已生成');
        }

        return $made;
    }

    /** The site-wide art direction: one style, the design palette, the product's world. */
    public function style(Site $site, ThemeContext $ctx): string
    {
        $colors = collect($ctx->design['colors'] ?? [])->only(['primary', 'secondary', 'accent', 'background'])->filter()->implode(', ');
        $style = self::STYLES[crc32((string) ($site->domain?->name ?? $site->id)) % count(self::STYLES)];

        return "Art direction for every picture of this website: {$style}. Colour palette: {$colors}. "
            .'Subject world: '.$site->product_name.' – '.($ctx->brand->tagline ?: ($site->typeConfig()['label'] ?? $site->site_type)).'.';
    }

    public function prompt(Site $site, ThemeContext $ctx, string $block, string $type): string
    {
        $page = $ctx->pages->get($type);
        $about = trim(($page->title ?? Str::headline($type)).'. '.($page->meta_description ?? ''));

        return $this->style($site, $ctx)
            ." Wide {$block} picture for the \"{$about}\" page: an atmospheric scene that fits the page's topic, with empty space on one side for a headline."
            .' Mood and setting only: no text, letters, numbers, logos, watermarks, user interface, screenshots, real people or real brands.';
    }
}
