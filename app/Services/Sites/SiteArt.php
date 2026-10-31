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
 * AI pictures for a site's picture slots (each page's hero or banner).
 * Real pictures (brand, reference) fill the slots first; only the slots past
 * them get an AI picture, drawn once in one site-wide style and kept on
 * regeneration. Game covers and promotion banners are never drawn (they show
 * reference pictures only); a game without screenshots gets one AI game
 * screen for its detail page.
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
     * Slots that still need an AI picture, within the per-site limit.
     *
     * @return array<int, string>
     */
    public function missing(Site $site, ?ThemeContext $ctx = null): array
    {
        $ctx ??= $this->context($site);
        $slots = $ctx->pictureSlots();
        $open = array_slice($slots, $ctx->realPictures()->count());
        $drawn = array_keys(array_filter((array) $site->ai_images, fn ($p) => filled($p['path'] ?? null)));
        $room = max(0, (int) Settings::get('ai_images_per_site', 8) - count(array_intersect($drawn, $slots)));

        return [...array_slice(array_values(array_diff($open, $drawn)), 0, $room), ...array_values(array_diff($this->shotSlots($site), $drawn))];
    }

    /**
     * Games without pictures of their own beyond the cover: one AI game-screen picture each ("shot:{slug}"),
     * shown in the detail page's screenshot area, up to the per-site limit (first games first).
     *
     * @return array<int, string>
     */
    public function shotSlots(Site $site): array
    {
        $limit = (int) Settings::get('ai_game_shots_per_site', 12);
        if ($limit <= 0) {
            return [];
        }

        return $site->entries()->where('collection', 'game')->orderBy('sort')->get()
            ->filter(fn ($game) => collect((array) $game->get('images', []))->filter(fn ($p) => is_string($p) && $p !== $game->image)->isEmpty())
            ->take($limit)->map(fn ($game) => 'shot:'.$game->slug)->values()->all();
    }

    public function canDraw(): bool
    {
        return $this->ai->candidates(AiPurpose::Image)->isNotEmpty();
    }

    /**
     * Draw the missing pictures, saving each one as soon as it is made.
     *
     * @param  callable(string): void|null  $progress
     * @return int pictures made
     */
    public function draw(Site $site, ?callable $progress = null): int
    {
        $ctx = $this->context($site);
        $missing = $this->missing($site, $ctx);
        $made = 0;
        foreach ($missing as $i => $slot) {
            [$block, $type] = explode(':', $slot, 2);
            $game = $block === 'shot' ? $site->entries()->where('collection', 'game')->where('slug', $type)->first() : null;
            if ($block === 'shot' && ! $game) {
                continue;
            }
            $page = $ctx->pages->get($type);
            $binary = $this->ai->image($game ? $this->shotPrompt($site, $ctx, $game) : $this->prompt($site, $ctx, $block, $type), $site);
            if ($binary === null) {
                $progress && $progress('AI 配图失败（'.($game->title ?? $page->title ?? $type).'），其余位置不再生成，用默认设计');
                break;
            }
            $info = @getimagesizefromstring($binary);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? 'png';
            $path = "art/{$site->id}/".Str::slug($slot).'-'.substr(md5($binary), 0, 10).".{$ext}";
            if (! Media::put($path, $binary)) {
                continue;
            }
            $images = (array) $site->fresh()->ai_images;
            $images[$slot] = ['path' => $path, 'alt' => Str::limit(($game->title ?? $page->title ?? $site->product_name).' – '.$site->product_name, 120, '')];
            $site->forceFill(['ai_images' => $images])->save();
            $made++;
            $progress && $progress('AI 配图 '.($i + 1).'/'.count($missing).'：'.($game->title ?? $page->title ?? $type));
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

    /** A game screen in the game's own theme, drawn from its data (theme, mechanics, reels), for the detail page. */
    public function shotPrompt(Site $site, ThemeContext $ctx, \App\Models\Entry $game): string
    {
        $themes = implode(', ', array_filter((array) $game->get('themes', []), 'is_string'));
        $mechanics = implode(', ', array_filter((array) $game->get('mechanics', []), 'is_string'));
        $reels = $game->get('reels') ? ' with '.$game->get('reels').' reels' : '';

        return "Game screen of the online slot game \"{$game->title}\"{$reels}: the reels full of the game's symbols in its theme"
            .($themes !== '' ? " ({$themes})" : '').($mechanics !== '' ? ", a moment of its {$mechanics}" : '')
            .', glowing frame, rich detailed game art, landscape view as on a tablet. '.Str::limit((string) $game->summary, 300, '')
            .' No readable text, numbers, logos, watermarks, real people or real brands.';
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
