<?php

namespace App\Services\Sites;

use App\Enums\AiPurpose;
use App\Models\LibraryGame;
use App\Models\Site;
use App\Services\Ai\AiManager;
use App\Services\Content\SeoRules;
use App\Services\Render\MediaPublisher;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Render\ThemeContext;
use App\Support\Media;
use App\Support\Settings;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * AI pictures for the home page's first-screen hero / banner and each main
 * column's cover, in one site-wide style, drawn once and kept on
 * regeneration. A slot whose drawing failed shows real or reference-site
 * pictures. Games, detail pages and articles never get AI pictures (user
 * decision 2026-11-02).
 */
class SiteArt
{
    /** Art directions; each site gets one, so sites of the network differ. */
    protected const STYLES = [
        'cinematic 3D render, soft volumetric light, depth of field',
        'photorealistic advertising photography, crisp studio lighting, premium materials',
        'vibrant neon glow, dark ambient background, glossy highlights',
        'painterly digital art, rich textures, warm rim light',
        'cinematic lifestyle photography, golden-hour light, shallow depth of field',
        'luxury product-style 3D scene, reflective surfaces, soft shadows',
    ];

    /**
     * Independent parts of an art direction. Each site draws one of each (seeded by its domain and its art
     * seed, which sites:redraw-art moves on), so thousands of sites get different looks and a redraw a new one.
     */
    protected const AXES = [
        'composition' => [
            'one large hero subject in the centre with props spiralling around it',
            'subject on the left third, the scene opening up towards the right',
            'subject on the right third, a deep vista on the left',
            'perfectly symmetrical stage composition with a vanishing point',
            'sweeping panoramic landscape with many small details across the width',
            'dynamic diagonal composition full of motion and flying elements',
            'overhead flat-lay of objects neatly arranged edge to edge',
            'macro close-up foreground with a blurred, glowing world behind',
            'layered depth: framing elements in the foreground, subject in the middle, a vast background',
            'radial burst composition exploding outward from the centre',
            'a group of people interacting naturally in a lively scene',
        ],
        'camera' => [
            'low-angle wide lens', 'eye-level 35 mm lens', 'telephoto compression', 'high aerial view', 'tilt-shift miniature view',
            'slight dutch angle', 'straight-on frontal view', 'over-the-shoulder view',
        ],
        'lighting' => [
            'warm golden-hour sunlight', 'neon night lights with wet reflections', 'soft even studio light', 'dramatic chiaroscuro with deep shadows',
            'bright clean daylight', 'cool moonlit blue light', 'strong sunset backlight with lens flare', 'warm firelight and lanterns',
            'festive spotlights and confetti', 'underwater caustic light', 'misty volumetric god rays',
        ],
        'setting' => [
            'a tropical beach at the shore', 'a modern city rooftop at night', 'a lively street carnival', 'an ancient temple of stone and gold',
            'a futuristic sci-fi interior', 'a lush jungle with waterfalls', 'golden desert dunes', 'a deep blue ocean world',
            'snowy mountains under a clear sky', 'a grand festival stage', 'a luxury lounge with velvet and marble', 'a cosy home living room',
            'a floating island in the sky', 'a neon arcade street', 'a royal palace hall', 'outer space with planets and nebulae',
        ],
        'finish' => [
            'high-contrast and saturated', 'airy pastel and light', 'moody dark with glowing accents', 'warm duotone grading',
            'metallic gold on deep tones', 'clean bright high-key look', 'rich film-like colour grading with fine grain', 'glossy, high-gloss reflections',
        ],
        'lettering' => [
            'glossy 3D metallic letters', 'a glowing neon-tube sign', 'embossed gold letters with a soft shadow', 'bold clean sans-serif letters on a ribbon banner',
            'chrome retro letters with a bevel', 'letters carved into stone', 'a glowing holographic sign', 'bold flat letters on a rounded badge',
            'elegant serif letters in brushed silver', 'chunky letters made of the scene\'s own material',
        ],
    ];

    /** English country names for when PHP has no intl extension (the countries of config/locales.php). */
    protected const COUNTRIES = [
        'BR' => 'Brazil', 'PT' => 'Portugal', 'MX' => 'Mexico', 'AR' => 'Argentina', 'CO' => 'Colombia', 'CL' => 'Chile', 'PE' => 'Peru', 'ES' => 'Spain',
        'US' => 'the United States', 'GB' => 'the United Kingdom', 'CA' => 'Canada', 'AU' => 'Australia', 'IN' => 'India', 'PH' => 'the Philippines',
        'ID' => 'Indonesia', 'VN' => 'Vietnam', 'TH' => 'Thailand', 'MY' => 'Malaysia', 'TR' => 'Turkey', 'RU' => 'Russia', 'DE' => 'Germany',
        'FR' => 'France', 'IT' => 'Italy', 'NL' => 'the Netherlands', 'PL' => 'Poland', 'SA' => 'Saudi Arabia', 'AE' => 'the United Arab Emirates',
        'EG' => 'Egypt', 'NG' => 'Nigeria', 'ZA' => 'South Africa', 'JP' => 'Japan', 'KR' => 'South Korea', 'TW' => 'Taiwan',
    ];

    /**
     * Version of the art direction. A picture drawn under an older one counts as missing, so a change to the
     * prompts reaches every site on its next generation (or sites:redraw-art) without clearing anything by hand.
     */
    public const VERSION = 6;

    public function __construct(protected AiManager $ai) {}

    public function context(Site $site): ThemeContext
    {
        return new ThemeContext($site, new MediaPublisher(StaticSiteBuilder::dirFor($site), $site->domain?->name));
    }

    /**
     * Slots still without an AI picture (home first-screen picture, then each main column's cover),
     * within the per-site limit. Each slot is drawn once and kept.
     *
     * @return array<int, string>
     */
    public function missing(Site $site, ?ThemeContext $ctx = null): array
    {
        $ctx ??= $this->context($site);
        $slots = $ctx->aiSlots();
        $drawn = array_keys(array_filter((array) $site->ai_images, fn ($p) => filled($p['path'] ?? null) && (int) ($p['v'] ?? 1) === self::VERSION));
        $room = max(0, (int) Settings::get('ai_images_per_site', 20) - count(array_intersect($drawn, $slots)));

        return array_slice(array_values(array_diff($slots, $drawn)), 0, $room);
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
        $missing = $this->missing($site, $ctx);
        $samples = $missing !== [] ? $this->samples($site, $ctx) : [];
        ['briefs' => $briefs, 'look' => $look] = $this->briefs($site, $ctx, $missing, $samples);
        if ($missing !== [] && $progress) {
            $progress($look !== null
                ? '配图画风：按参考站自己的 '.count($samples).' 张横幅/活动图'
                : '配图画风：随机组合（'.($samples === [] ? '参考站没有合适的横幅/活动图' : '没有能看图的 AI 接口，无法读取参考站横幅').'）：'.$this->pick($site, 'medium', $this->media($site)).'；'.$this->pick($site, 'setting'));
        }
        foreach ($missing as $slot) {
            [$block, $type] = explode(':', $slot, 2);
            $ratio = $ctx->slotRatio($slot);
            $binary = $this->ai->image($this->prompt($site, $ctx, $block, $type, $briefs[$slot] ?? null, $ratio, $look), $site, $ratio, $look !== null ? array_slice($samples, 0, 2) : []);
            if ($binary === null) {
                $progress && $progress('AI 配图失败（'.($ctx->pages->get($type)->title ?? $type).'），这里和剩下的位置用参考站图片。原因：'.($this->ai->lastImageError ?? '未知'));
                break;
            }
            $binary = self::fit($binary, $ratio);
            $info = @getimagesizefromstring($binary);
            $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? 'png';
            $path = "art/{$site->id}/".Str::slug($slot).'-'.substr(md5($binary), 0, 10).".{$ext}";
            if (! Media::put($path, $binary)) {
                continue;
            }
            $images = (array) $site->fresh()->ai_images;
            $images[$slot] = ['v' => self::VERSION, 'path' => $path, 'alt' => Str::limit(($ctx->pages->get($type)->title ?? $site->product_name).' – '.$site->product_name, 120, '')];
            $site->forceFill(['ai_images' => $images])->save();
            $made++;
            $progress && $progress('AI 配图 '.($made).'：'.($ctx->pages->get($type)->title ?? $type));
        }

        return $made;
    }

    /**
     * The site-wide art direction: one look per site (from the site type's own looks when it has
     * them), the design palette, and what the product's world shows.
     */
    public function style(Site $site, ThemeContext $ctx, ?string $look = null): string
    {
        $art = (array) ($site->typeConfig()['art'] ?? []);
        $style = $this->pick($site, 'medium', $this->media($site));
        // The design's colours follow the reference site, so the pictures take them on strongly.
        $c = (array) ($ctx->design['colors'] ?? []);
        $hex = fn ($v) => is_string($v) && preg_match('/^#[0-9a-f]{6}$/i', $v) ? $v : null;
        $tone = ($bg = $hex($c['background'] ?? null)) ? ((0.299 * hexdec(substr($bg, 1, 2)) + 0.587 * hexdec(substr($bg, 3, 2)) + 0.114 * hexdec(substr($bg, 5, 2))) < 110 ? 'dark' : 'light') : null;
        $colors = collect(['dominant colour' => $c['primary'] ?? null, 'second colour' => $c['secondary'] ?? null, 'accent colour' => $c['accent'] ?? null, 'background tone' => $c['background'] ?? null])
            ->map($hex)->filter()->map(fn ($v, $k) => "{$k} {$v}")->implode(', ');
        $colors = $colors !== '' ? $colors.'; the picture must be built on these exact brand colours (the dominant colour clearly leading)'.($tone ? ", on a {$tone} overall tone" : '') : 'vivid brand colours';
        $world = $art['subject'] ?? ($site->typeConfig()['label'] ?? $site->site_type);
        $tagline = $ctx->brand->tagline ? ' ('.$ctx->brand->tagline.')' : '';

        // The look read off the reference site's own banners replaces the stock style and subject world.
        $frame = 'Composition: '.$this->pick($site, 'composition').', '.$this->pick($site, 'camera').'.';
        if ($look !== null) {
            return 'Art direction for every picture of this website, taken from the brand\'s existing official banners: '.rtrim($look, '. ')
                .". Colour palette: {$colors}. Brand: {$site->product_name}{$tagline}. {$frame}";
        }

        return "Art direction for every picture of this website: {$style}; {$this->pick($site, 'lighting')}; {$this->pick($site, 'finish')}. Colour palette: {$colors}. "
            ."Brand: {$site->product_name}{$tagline}. Setting: {$this->pick($site, 'setting')}. Subject world: {$world}. {$frame}"
            .(isset($art['mood']) ? " Mood: {$art['mood']}." : '');
    }

    /** The rendering media a site may draw: the site type's own looks plus the general ones. */
    protected function media(Site $site): array
    {
        return array_values(array_unique([...(array) ($site->typeConfig()['art']['styles'] ?? []), ...self::STYLES]));
    }

    /**
     * One option of an art-direction part for this site: fixed per site and art seed, independent per part.
     *
     * @param  array<int, string>|null  $options  defaults to the part's list in AXES
     */
    public function pick(Site $site, string $axis, ?array $options = null): string
    {
        $options = array_values($options ?? self::AXES[$axis]);
        $seed = (string) ($site->domain?->name ?? $site->id).'|'.(int) ($site->ai_images['_seed'] ?? 0).'|'.$axis;

        return $options[crc32($seed) % count($options)];
    }

    /**
     * One AI call that reads each column (its name, what the page says, the brand and the reference
     * site) and writes a concrete scene for its picture, so pictures show what the column is about
     * instead of a generic mood. Slots it does not answer fall back to the plain prompt.
     *
     * With samples (the reference site's own banners and promotion pictures), the same call reads their
     * look, so each site's pictures follow its reference instead of one stock style (user 2026-11-03).
     *
     * @param  array<int, string>  $slots
     * @param  array<int, string>  $samples  data URIs of the reference site's non-game pictures
     * @return array{briefs: array<string, string>, look: ?string} slot => scene description (English), and the reference's look
     */
    public function briefs(Site $site, ThemeContext $ctx, array $slots, array $samples = []): array
    {
        if ($slots === []) {
            return ['briefs' => [], 'look' => null];
        }
        $pages = [];
        foreach ($slots as $slot) {
            $type = explode(':', $slot, 2)[1];
            $page = $ctx->pages->get($type);
            $text = trim(preg_replace('/\s+/u', ' ', strip_tags(implode(' ', Arr::flatten(array_filter((array) ($page->content ?? []), 'is_array'))))));
            $pages[$slot] = [
                'column' => $type === 'home' ? 'home page (first screen of the whole site)' : ($page->title ?? Str::headline($type)),
                'summary' => Str::limit(trim(($page->meta_description ?? '').' '.$text), 700),
            ];
        }
        $about = Str::limit(trim(($ctx->brand->tagline ?? '').'. '.($ctx->brand->description ?? $site->description ?? '').'. '.collect((array) ($ctx->brand->selling_points ?? []))->flatten()->filter(fn ($v) => is_string($v))->implode('; ')), 700);
        $games = $site->entries()->where('collection', 'game')->orderBy('sort')->limit(8)->pluck('title')->implode(', ');
        $ask = fn (bool $withSamples) => [
            ['role' => 'system', 'content' => 'You are the art director of a premium brand website. You write image-generation briefs in English. Answer with JSON only.'],
            ['role' => 'user', 'content' => "Website: {$site->product_name} ({$site->typeConfig()['label']}). About the brand: {$about}"
                .($games !== '' ? " Games on the site: {$games}." : '')
                .($withSamples
                    ? "\nThe attached pictures are this brand's own banners and promotion pictures from its current website (not game screenshots)."
                        .' First study them and write "look": 50-80 words describing their visual style so new pictures feel made by the same studio:'
                        .' rendering technique (photo, 3D, painted, collage…), typical subjects and props, how people are shown, composition and depth, lighting, colour treatment, textures and mood.'
                        .' Describe the style only: never their text, logos, prices or exact layout. Then write every brief in that look.'
                        ."\nColour palette and brand: ".$this->style($site, $ctx, 'the look of the attached pictures')
                    : "\nArt direction: ".$this->style($site, $ctx))
                ."\nFor each slot below write one brief (50-90 words) for a wide, impressive, high-end banner picture that clearly shows what that column is about"
                .' (for example: the games column shows several game worlds, promotions show gifts and celebration, help shows a friendly local support agent, news shows announcements), set in the setting and composition of the art direction.'
                .' Invent an original scene for this brand: avoid the clichés every site uses. Describe concrete subjects, a full-bleed picture that fills the whole canvas edge to edge (never an empty or plain half), lighting and colours from the art direction.'
                .' The picture must feel like the grand key visual of this brand\'s official website: same world, same colour palette, same mood on every slot.'
                .' '.$this->people($site)
                .' Do not describe any text or lettering (the site name and address are added to the picture separately); never ask for logos, user interface, celebrities or real brands.'
                ."\nSlots: ".json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                ."\nAnswer: {".($withSamples ? '"look": "<look>", ' : '').'"briefs": {"<slot>": "<brief>"}}'],
        ];
        $answer = null;
        if ($samples !== []) {
            try {
                $answer = $this->ai->chat($ask(true), 'site_art', $site, $samples, true)->json();
            } catch (\Throwable) {
                // No vision provider or it failed: the stock style below.
            }
        }
        $look = is_string($answer['look'] ?? null) && mb_strlen(trim($answer['look'])) > 30 ? Str::limit(trim($answer['look']), 700, '') : null;
        if ($look === null) {
            try {
                $answer = $this->ai->chat($ask(false), 'site_art', $site, [], true)->json();
            } catch (\Throwable) {
                return ['briefs' => [], 'look' => null];
            }
        }
        $briefs = (array) ($answer['briefs'] ?? []);

        return ['briefs' => array_filter(array_intersect_key($briefs, array_flip($slots)), fn ($b) => is_string($b) && mb_strlen(trim($b)) > 20), 'look' => $look];
    }

    /**
     * The reference site's own banners and promotion pictures (never game covers, logos or icons), the
     * largest first, as small JPEG data URIs for the art director to read their look from.
     *
     * @return array<int, string>
     */
    public function samples(Site $site, ThemeContext $ctx, int $max = 4): array
    {
        $norm = fn ($v) => SeoRules::normalize((string) $v);
        $games = $site->entries()->whereIn('collection', ['game', 'provider'])->pluck('title')->map($norm)->filter()->flip();
        // Picture names that are games of the library also count (key = normalised title).
        $names = $ctx->referencePictures()->pluck('alt')->filter()->map(fn ($n) => LibraryGame::keyFor((string) $n))->unique()->values();
        $library = $names->isEmpty() ? collect() : LibraryGame::whereIn('key', $names)->pluck('key')->flip();
        $picked = $ctx->referencePictures()
            ->filter(function ($p) use ($games, $norm, $library) {
                [$w, $h] = [(int) ($p['width'] ?? 0), (int) ($p['height'] ?? 0)];
                $where = strtolower(($p['source'] ?? '').' '.$p['path']);

                return $p['role'] !== PictureRole::LOGO
                    // Game covers and icons are small and squarish; banners and promotion pictures are wide.
                    && $w >= 480 && $h > 0 && $w / $h >= 1.3
                    && ! isset($games[$norm($p['alt'] ?? '')]) && ! isset($library[LibraryGame::keyFor((string) ($p['alt'] ?? ''))])
                    && ! preg_match('#(^|[/_.-])(games?|slots?|jogos?|juegos?|icons?|thumbs?|providers?|vendors?|logos?|avatars?)([/_.-]|\d|$)#', $where);
            })
            ->sortByDesc(fn ($p) => (int) $p['width'] * (int) $p['height'])->take($max * 2);
        $out = [];
        foreach ($picked as $p) {
            if (count($out) >= $max) {
                break;
            }
            $binary = Media::get($p['path']);
            $img = is_string($binary) && $binary !== '' ? @imagecreatefromstring($binary) : false;
            if (! $img) {
                continue;
            }
            $small = imagescale($img, min(768, imagesx($img)));
            ob_start();
            imagejpeg($small ?: $img, null, 80);
            $jpeg = ob_get_clean();
            $hash = md5($jpeg);
            $out[$hash] = 'data:image/jpeg;base64,'.base64_encode($jpeg);
        }

        return array_values($out);
    }

    /**
     * The picture cut to the slot's shape around its centre (models only offer a few sizes), so the stored
     * file is exactly as wide as the place it fills. Pictures already within 8% of it stay as they are.
     */
    public static function fit(string $binary, float $ratio): string
    {
        $img = function_exists('imagecreatefromstring') ? @imagecreatefromstring($binary) : false;
        if (! $img) {
            return $binary;
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        if ($h === 0 || abs(($w / $h) / $ratio - 1) < 0.08) {
            return $binary;
        }
        [$cw, $ch] = $w / $h > $ratio ? [(int) round($h * $ratio), $h] : [$w, (int) round($w / $ratio)];
        $crop = imagecrop($img, ['x' => intdiv($w - $cw, 2), 'y' => intdiv($h - $ch, 2), 'width' => $cw, 'height' => $ch]);
        if (! $crop) {
            return $binary;
        }
        ob_start();
        imagepng($crop, null, 6);

        return (string) ob_get_clean() ?: $binary;
    }

    /** How a width / height ratio reads in a prompt. */
    protected static function shape(float $ratio): string
    {
        $named = [[21 / 8, '21:8 ultra-wide landscape'], [21 / 9, '21:9 ultra-wide landscape'], [16 / 9, '16:9 landscape'], [16 / 10, '16:10 landscape'],
            [3 / 2, '3:2 landscape'], [4 / 3, '4:3 landscape'], [1.0, '1:1 square'], [3 / 4, '3:4 portrait']];

        return collect($named)->sortBy(fn ($n) => abs($n[0] - $ratio))->first()[1];
    }

    public function prompt(Site $site, ThemeContext $ctx, string $block, string $type, ?string $brief = null, float $ratio = 1.5, ?string $look = null): string
    {
        $page = $ctx->pages->get($type);
        $about = trim(($page->title ?? Str::headline($type)).'. '.($page->meta_description ?? ''));
        $what = $brief !== null
            ? 'Scene: '.trim($brief)
            : ($type === 'home'
                ? "Wide first-screen key visual for the home page of {$site->product_name}'s official site: the brand's world at its most striking, one clear focal subject"
                : "Wide cover picture for the \"{$about}\" page: a scene from the same world that shows this page's topic");

        $role = $type === 'home' ? 'the first-screen hero of the home page' : 'the wide banner at the top of the "'.($page->title ?? Str::headline($type)).'" column';

        return $this->style($site, $ctx, $look)
            .' '.rtrim($what, '. ').'. This picture is '.$role.' of the official website.'
            .' Full-bleed '.self::shape($ratio).' picture that fills the ENTIRE canvas edge to edge, following the composition above, with a detailed scene reaching every corner'
            .' in the brand colours; no blank, white, plain or empty areas, no half-empty side, no borders, frames, split panels or collage.'
            .' Polished and premium like the official site of a big brand, richly detailed and sharp.'
            .' '.$this->people($site)
            .' '.$this->lettering($site)
            .' Apart from those words: no other text, letters, numbers, logos, watermarks, user interface, buttons, screenshots, celebrities or real brands.';
    }

    /**
     * People in the pictures look like the site's target country and are never cartoon figures (user 2026-11-02).
     */
    public function people(Site $site): string
    {
        $code = strtoupper((string) $site->target_country);
        $country = $code !== '' && class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, 'en') : '';
        $country = $country !== '' && $country !== $code ? $country : (self::COUNTRIES[$code] ?? ($code !== '' ? "the country with code {$code}" : ''));
        $from = $country !== '' ? " from {$country}, with the local look, skin tones and style of dress of people there" : '';

        return "When a person is shown, it is a realistic, photographic adult (25+){$from}, natural, attractive and smiling;"
            .' never cartoon, anime, mascot, chibi or illustrated characters, and never a recognisable real person.';
    }

    /**
     * The site name over its domain, drawn into the picture (user 2026-11-02). Both are short Latin text, which
     * current image models spell reliably when it is quoted exactly.
     */
    public function lettering(Site $site): string
    {
        $name = trim((string) $site->product_name);
        $domain = strtolower(trim((string) $site->domain?->name));
        if ($name === '' && $domain === '') {
            return 'Absolutely no text anywhere in the picture.';
        }
        $lines = $name !== '' && $domain !== '' && strcasecmp($name, $domain) !== 0
            ? "exactly two lines: on top the site name \"{$name}\" as a big, bold title, and directly below it the web address \"{$domain}\" in smaller, clean letters"
            : 'exactly one line: "'.($name !== '' ? $name : $domain).'" as a big, bold title';

        return "Lettering: the picture shows {$lines}, spelled exactly as quoted (same letters, no extra words), centred together in a well-lit, uncluttered spot of the scene"
            .' (inside the middle 60% of the width and height, so it survives cropping on phones; never near an edge), styled as '.$this->pick($site, 'lettering').' that matches the art and colours, crisp and easy to read on top of the art.';
    }
}
