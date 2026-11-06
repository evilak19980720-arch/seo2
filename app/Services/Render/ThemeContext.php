<?php

namespace App\Services\Render;

use App\Models\BrandProfile;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Site;
use App\Services\Content\SeoRules;
use App\Services\Sites\PictureRole;
use App\Services\Sites\ReferenceLibrary;
use App\Services\Sites\SiteStructure;
use App\Services\Sites\UrlScheme;
use App\Services\Theme\BarIcons;
use App\Services\Theme\DefaultDesign;
use App\Services\Theme\DesignConfigValidator;
use App\Services\Theme\MenuIcons;
use App\Services\Theme\Variants;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Everything a theme view needs about the site being rendered. Built once per
 * build and shared by every page so a full-site render stays cheap.
 */
class ThemeContext
{
    public readonly BrandProfile $brand;

    public readonly array $design;

    public readonly string $lang;

    /** @var Collection<string, Page> keyed by page type */
    public readonly Collection $pages;

    /** Page types left out of menus (thin or noindexed pages), and "blog" while it has too few posts. */
    public array $hidden = [];

    /** Hidden pages that have copy: noindex only for being thin or too close to another page. */
    public array $thin = [];

    /** A main menu shorter than this keeps its not-yet-indexed pages rather than look broken. */
    public const MIN_MENU = 4;

    /** Path of the page being rendered, so links and CTAs never point to it. */
    public string $currentPath = '';

    /** Media already shown on the current page: an image appears once per page. */
    protected array $usedImages = [];

    /** Entries already listed on the current page, so sections show different items where they can. */
    protected array $shownEntries = [];

    protected bool $taglineUsed = false;

    protected ?Collection $entryCache = null;

    /** Blocks whose picture is a page's main visual (a picture slot). */
    public const PICTURE_BLOCKS = ['hero', 'banner'];

    protected ?array $slots = null;

    protected ?Collection $poolCache = null;

    protected ?Collection $referenceCache = null;

    public function __construct(public readonly Site $site, public readonly MediaPublisher $media)
    {
        $this->brand = $site->brandProfile?->forDisplay() ?? new BrandProfile(['product_name' => $site->product_name]);
        $this->lang = $site->language();
        ThemeStrings::load($this->lang);
        // Pages of types the site no longer has wait for the next generation to be removed.
        $types = $site->typeConfig()['pages'];
        // Pages of a new site that are due later (released in batches) do not exist yet: not built, linked or listed.
        $this->pages = $site->pages()->get()->filter(fn (Page $p) => isset($types[$p->type]) && $p->isReleased())->keyBy('type');

        $config = $site->design_config ?: DefaultDesign::make($site->domain_id ?? $site->id, $site->typeConfig());
        $this->design = self::withLatestArticles((new DesignConfigValidator)->validate($config, $site->typeConfig()));
    }

    /**
     * Every home page shows the latest articles (sectioned layouts and AI
     * designs may leave them out), so a new article is visible and linked
     * from the first page at once. Shown only while there are articles.
     */
    protected static function withLatestArticles(array $design): array
    {
        $home = $design['pages']['home'] ?? null;
        if ($home === null || collect($home)->contains('block', 'article_list')) {
            return $design;
        }
        // Before a closing call to action, else last.
        $at = ($home !== [] && (end($home)['block'] ?? null) === 'cta') ? count($home) - 1 : count($home);
        array_splice($home, $at, 0, [['block' => 'article_list', 'variant' => 'cards']]);
        $design['pages']['home'] = $home;

        return $design;
    }

    /** Start rendering another page. */
    public function beginPage(string $path): void
    {
        $this->currentPath = trim($path, '/');
        $this->usedImages = [];
        $this->shownEntries = [];
        $this->taglineUsed = false;
    }

    /**
     * The brand tagline as stand-in copy for a block without its own text,
     * once per page: a second block falls back to nothing instead of
     * repeating the same promo line (the footer keeps its own).
     */
    public function tagline(): ?string
    {
        if ($this->taglineUsed || blank($this->brand->tagline ?? null)) {
            return null;
        }
        $this->taglineUsed = true;

        return $this->brand->tagline;
    }

    /** html lang / og:locale: the language with the target market, e.g. en + PH = en-PH. */
    public function seoLocale(): string
    {
        $country = strtoupper((string) $this->site->target_country);

        return $country !== '' && preg_match('/^[A-Z]{2}$/', $country) ? $this->lang.'-'.$country : $this->site->locale;
    }

    public function t(string $key, array $replace = []): string
    {
        // Fixed wording with alternatives (lang/*/variants.php): each site says it its own way, always in its own
        // language (a language without its own alternatives never borrows another language's).
        $options = Lang::has('variants.'.$key, $this->lang, false) ? __('variants.'.$key, [], $this->lang) : null;
        $pick = fn (array $list, string $salt) => $list === [] ? null : array_values($list)[hexdec(substr(md5($this->iconSeed().'|'.$key.$salt), 0, 8)) % count($list)];
        $text = null;
        if (is_array($options['parts'] ?? null)) {
            // Built from one piece of each list: many more wordings than a list of whole sentences.
            $pieces = [];
            foreach (array_values($options['parts']) as $i => $part) {
                $pieces[] = is_array($part) ? $pick(array_filter($part, 'is_string'), '|'.$i) : null;
            }
            $text = in_array(null, $pieces, true) ? null : trim(implode(' ', array_filter($pieces, fn ($p) => trim($p) !== '')));
            // A sentence whose last piece was dropped (older translations end in ";" or ",") still ends properly.
            $text = is_string($text) ? preg_replace_callback('/\s*([;,；，、])\s*$/u', fn ($m) => strlen($m[1]) > 1 ? '。' : '.', $text) : null;
        } elseif (is_array($options) && count($options) > 1) {
            $text = $pick(array_filter($options, 'is_string'), '');
        }
        if (is_string($text) && $text !== '') {
            return strtr($text, collect($replace)->mapWithKeys(fn ($v, $k) => [':'.$k => $v])->all());
        }

        return __('theme.'.$key, $replace, $this->lang);
    }

    public function url(string $path = ''): string
    {
        return $this->site->url($path);
    }

    /** Root-relative link used inside HTML (canonical/OG use absolute URLs). */
    public function href(string $path = ''): string
    {
        $path = trim($path, '/');

        return $path === '' ? '/' : '/'.$path.'/';
    }

    public function pageHref(string $type): ?string
    {
        $page = $this->pages->get($type);

        return $page ? $this->href($page->slug) : null;
    }

    /** Body classes for the design's global style switches. */
    public function bodyClass(): string
    {
        $frame = Variants::frame($this->design);

        return collect($this->design['style'] ?? [])->map(fn ($value, $key) => "st-{$key}-{$value}")
            ->when($frame, fn ($c) => $c->push("fr-{$frame}"))->when($this->currentPath === '', fn ($c) => $c->push('pg-home'))->implode(' ');
    }

    public function blocks(string $pageType): array
    {
        return $this->design['pages'][$pageType] ?? [];
    }

    /**
     * Header menu in the order of the design's "menu" (taken from the reference
     * site), each item with its dropdown children; with $all a flat list of
     * every page follows, for the footer.
     *
     * @return array<int, array{label: string, href: string, children: array<int, array{label: string, href: string}>}>
     */
    public function navLinks(bool $all = false): array
    {
        $listed = collect(array_keys($this->site->typeConfig()['pages']))
            ->reject(fn ($type) => $type === 'home' || in_array($type, $this->legalTypes(), true) || ! $this->pages->has($type))
            ->push('blog')->values();
        // Pages left out of search (thin or empty for now) stay out of the menu, except when that would leave a
        // menu too short to look like a real site: then pages that do have copy (thin, not empty) stay in it.
        $available = $listed->reject(fn ($type) => in_array($type, $this->hidden, true))->values();
        if (collect($this->design['menu'] ?? [])->intersect($available)->count() < self::MIN_MENU) {
            $available = $listed->reject(fn ($type) => in_array($type, $this->hidden, true) && ! in_array($type, $this->thin, true))->values();
        }
        $menu = collect($this->design['menu'] ?? [])->intersect($available)->values();
        // Articles are the site's fresh content: once the blog is listed, the main menu links to it.
        if ($menu->isNotEmpty() && $available->contains('blog') && ! $menu->contains('blog') && ! collect($this->design['navigation']['submenu'] ?? [])->flatten()->contains('blog')) {
            $menu->push('blog');
        }
        $submenu = collect($this->design['navigation']['submenu'] ?? [])->map(fn ($children) => collect($children)->intersect($available)->values());

        if ($all) {
            $nested = $menu->flatMap(fn ($type) => [$type, ...($submenu[$type] ?? [])]);

            return $nested->merge($available->diff($nested))->map(fn ($type) => $this->link($type) + ['children' => []])->values()->all();
        }

        return ($menu->isEmpty() ? $available : $menu)
            ->map(fn ($type) => $this->link($type) + ['children' => collect($submenu[$type] ?? [])->map(fn ($child) => $this->link($child))->all()])
            ->all();
    }

    /**
     * Footer link groups, kept short (2-3 groups, about a dozen links): the
     * main menu's own pages, a few useful pages from outside it (the site
     * type's "footer_picks" first), and the essential legal pages with the
     * sitemap, which lists everything else. How many of each, and whether the
     * first two share a group, is drawn per site (a new template draws again).
     * Phones show the groups folded, open or inline (style "mlinks").
     *
     * @return array<int, array{title: string, links: array<int, array{label: string, href: string}>}>
     */
    public function footerGroups(): array
    {
        $draw = new Randomizer(new Mt19937(crc32('footer|'.($this->site->domain_id ?: $this->site->id).'|'.($this->design['look']['round'] ?? 0))));
        $main = collect($this->navLinks())->map(fn ($l) => Arr::except($l, 'children'));
        $shown = $main->pluck('href')->all();
        $legalTypes = $this->legalTypes();
        $picks = collect($this->site->typeConfig()['footer_picks'] ?? [])
            ->filter(fn ($t) => $this->pages->has($t) && ! in_array($t, $this->hidden, true) && ! in_array($t, $legalTypes, true))
            ->map(fn ($t) => $this->link($t))
            ->merge(collect($this->navLinks(all: true))->map(fn ($l) => Arr::except($l, 'children')))
            ->reject(fn ($l) => in_array($l['href'], $shown, true))->unique('href')->values();
        $main = $main->take($draw->getInt(4, 5))->all();
        $extra = $picks->take($draw->getInt(2, 4))->all();

        // Legal: the site's terms and privacy pages, the cookie policy only where cookies are set, and the sitemap.
        $essential = array_values(array_filter(['terms', 'privacy', 'game_terms', SiteRenderer::needsConsent($this->site) ? 'cookies' : null, 'sitemap'],
            fn ($t) => $t && in_array($t, $legalTypes, true) && $this->pages->has($t)));
        $legal = array_map(fn ($t) => ['label' => $this->pages[$t]->title, 'href' => $this->href($this->pages[$t]->slug)], array_slice($essential, 0, 4));
        if ($legal === []) {
            $legal = array_slice($this->legalLinks(), 0, 4);
        }
        if ($this->brand->company_email) {
            $legal[] = ['label' => $this->brand->company_email, 'href' => 'mailto:'.$this->brand->company_email];
        }

        $groups = $draw->getInt(0, 1) === 1 || $extra === []
            ? [['title' => $this->t('pages'), 'links' => array_merge($main, $extra)]]
            : [['title' => $this->t('pages'), 'links' => $main], ['title' => $this->t('more_pages'), 'links' => $extra]];
        $groups[] = ['title' => $this->t('legal'), 'links' => $legal];

        return array_values(array_filter($groups, fn ($g) => $g['links'] !== []));
    }

    /** @return array{label: string, href: string} */
    public function link(string $type): array
    {
        if ($type === 'blog') {
            return ['label' => $this->t('blog'), 'href' => $this->href(UrlScheme::blogPath($this->site))];
        }
        $fallback = Lang::has("theme.page_titles.{$type}", $this->lang) ? $this->t("page_titles.{$type}") : null;

        // Menus get short labels; the page keeps its full SEO title.
        return ['label' => SeoRules::navLabel($this->pages[$type]->title, $fallback), 'href' => $this->href($this->pages[$type]->slug)];
    }

    /**
     * Pages linked from a page's "see also" list: the site type's related
     * pages for it first (config "related"), then menu order; never the page
     * itself or a hidden page.
     */
    public function relatedPages(string $type, int $limit = 3): array
    {
        $all = collect($this->navLinks(all: true))->reject(fn ($l) => trim($l['href'], '/') === $this->currentPath)->keyBy('href');
        $first = collect($this->site->typeConfig()['related'][$type] ?? [])
            ->filter(fn ($t) => $this->pages->has($t) && ! in_array($t, $this->hidden, true))
            ->map(fn ($t) => $this->href($this->pages[$t]->slug))
            ->filter(fn ($href) => $all->has($href));

        return $first->map(fn ($href) => $all[$href])->merge($all->except($first->all()))->take($limit)->values()->all();
    }

    /**
     * Where a detail page leads next: for a game its provider and the
     * category sections that list it, then the related pages of its kind.
     *
     * @return array<int, array{label: string, href: string}>
     */
    public function entryLinks(Entry $entry, int $limit = 4): array
    {
        $links = [];
        if ($entry->collection === 'game') {
            $provider = $this->allEntries()->where('collection', 'provider')
                ->first(fn (Entry $p) => filled($entry->get('provider')) && SeoRules::normalize($p->title) === SeoRules::normalize((string) $entry->get('provider')));
            if ($provider && ($href = $this->entryHref($provider))) {
                $links[] = ['label' => $provider->title, 'href' => $href];
            }
            foreach (['slot_types' => 'types', 'themes' => 'theme_keys'] as $pageType => $field) {
                if (! $this->pages->has($pageType) || in_array($pageType, $this->hidden, true)) {
                    continue;
                }
                foreach ((array) $entry->get($field, []) as $key) {
                    if (is_string($key) && ($child = $this->child($pageType, $key))) {
                        $links[] = ['label' => $child['title'], 'href' => $child['href']];
                    }
                }
            }
        }
        $links = array_merge($links, $this->relatedPages('entry:'.$entry->collection, $limit));

        return collect($links)->unique('href')->take($limit)->values()->all();
    }

    /**
     * The phone bottom bar: home, up to three (four without a CTA) menu pages
     * with labels short enough to read in a fifth of a phone, and the brand's
     * own call to action raised in the middle. A stand-in "Read more" link is
     * no call to action, so it is never raised. The current page is marked.
     *
     * @return array{items: array<int, array{label: string, href: string, current: bool}>, cta: ?array{label: string, url: string}, home_current: bool}
     */
    public function mobileBar(): array
    {
        $cta = $this->ctaLinks(1)[0] ?? null;
        $types = $this->pages->mapWithKeys(fn ($page, $type) => [$this->href($page->slug) => $type])->put($this->href(UrlScheme::blogPath($this->site)), 'blog');
        $slots = max(3, min(5, (int) ($this->navigation()['mobile_bar_items'] ?? 5))) - 1;
        $items = collect($this->navLinks())->take($cta ? $slots - 1 : $slots)->map(function ($link) use ($types) {
            $type = $types[$link['href']] ?? null;
            $fallback = $type === 'blog' ? $this->t('blog') : ($type && Lang::has("theme.page_titles.{$type}", $this->lang) ? $this->t("page_titles.{$type}") : null);

            return ['label' => self::shortLabel($link['label'], $fallback), 'href' => $link['href'], 'current' => trim($link['href'], '/') === $this->currentPath,
                'icon' => BarIcons::svg($type, $this->iconSeed())];
        })->values()->all();
        if ($cta) {
            $cta['label'] = self::shortLabel($cta['label'], $this->t('get_started'));
        }

        return ['items' => $items, 'cta' => $cta, 'home_current' => $this->currentPath === '', 'home_icon' => BarIcons::svg('home', $this->iconSeed())];
    }

    /** The phone header's menu button (open and close icons), one of MenuIcons' 50 per site. */
    public function menuIcon(): array
    {
        return MenuIcons::pick($this->iconSeed());
    }

    /** Which icon shapes the site draws: its own, and new ones with each new template. */
    protected function iconSeed(): string
    {
        return ($this->site->domain_id ?: $this->site->id).'#'.($this->design['look']['round'] ?? 0);
    }

    /** A label that fits a bottom-bar slot: the page's own if short, else the default name, else its first word. */
    public static function shortLabel(string $label, ?string $fallback = null, int $max = 12): string
    {
        foreach (array_filter([trim($label), trim((string) $fallback)]) as $candidate) {
            if (mb_strlen($candidate) <= $max) {
                return $candidate;
            }
        }
        $source = $fallback !== null && trim($fallback) !== '' && mb_strlen(trim($fallback)) < mb_strlen(trim($label)) ? trim($fallback) : trim($label);
        $first = preg_split('/[\s\-–—|:·,]+/u', $source, -1, PREG_SPLIT_NO_EMPTY)[0] ?? $source;

        return mb_strlen($first) <= $max + 4 ? $first : mb_substr($first, 0, $max);
    }

    /** Header behaviour from the design (see DesignConfigValidator::navigation). */
    public function navigation(): array
    {
        $nav = ($this->design['navigation'] ?? []) + ['submenu' => [], 'buttons' => 1, 'mobile_bar' => false, 'sticky' => true, 'home_link' => false,
            'mobile_header' => 'standard', 'mobile_menu' => 'dropdown', 'mobile_bar_style' => 'raised', 'mobile_bar_items' => '5', 'mobile_bar_icons' => 'line'];
        if ($nav['mobile_bar_items'] === 'none') {
            $nav['mobile_bar'] = false;
        }

        return $nav;
    }

    /**
     * Brand call-to-action links, cleaned: links back to this site's home or
     * to the current page are dropped (a CTA must lead somewhere), account
     * wording ("Sign up", "Login") is replaced, external links get nofollow.
     *
     * @return array<int, array{label: string, url: string}>
     */
    public function ctaLinks(int $limit = 2): array
    {
        return collect($this->brand->cta_links ?? [])
            ->filter(fn ($l) => filled($l['url'] ?? null) && ! $this->isSelfLink($l['url']))
            ->map(fn ($l) => [
                'label' => filled($l['label'] ?? null) && ! SeoRules::accountLabel($l['label']) ? $l['label'] : $this->t('get_started'),
                'url' => $l['url'],
            ])->take($limit)->values()->all();
    }

    /** Whether a URL points to this site's home or to the page being rendered. */
    public function isSelfLink(string $url): bool
    {
        $parts = parse_url(trim($url));
        $host = strtolower($parts['host'] ?? '');
        if ($host !== '' && $host !== strtolower($this->site->domain?->name ?? '') && $host !== 'www.'.strtolower($this->site->domain?->name ?? '')) {
            return false;
        }
        $path = trim($parts['path'] ?? '', '/');

        return ! isset($parts['fragment']) && ($path === '' || $path === $this->currentPath);
    }

    /**
     * Size step for a big heading by its length, so a long hero title stays
     * within about three lines on a phone: ' class="title--long"' or ''.
     */
    public function titleClass(?string $title): string
    {
        $length = mb_strlen(trim((string) $title));

        return match (true) {
            $length > 70 => ' class="title--xlong"',
            $length > 42 => ' class="title--long"',
            default => '',
        };
    }

    /** Whether a root-relative link is the page being rendered. */
    public function isCurrent(string $href): bool
    {
        return parse_url($href, PHP_URL_HOST) === null && trim((string) parse_url($href, PHP_URL_PATH), '/') === $this->currentPath;
    }

    /** rel for a link: external links are nofollow, internal ones need nothing. */
    public function rel(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host === '' || $host === strtolower($this->site->domain?->name ?? '') ? '' : 'nofollow noopener';
    }

    /** Most useful internal page to send a visitor to when the brand has no CTA link. */
    public function fallbackCta(): ?array
    {
        foreach (['product', 'games', 'guide', 'help', 'faq', 'about', 'contact'] as $type) {
            $page = $this->pages->get($type);
            if ($page && trim($page->slug, '/') !== $this->currentPath && ! in_array($type, $this->hidden, true)) {
                return ['label' => $this->t('read_more'), 'url' => $this->href($page->slug)];
            }
        }

        return null;
    }

    /** Page types listed under "Legal" in the footer instead of the page list. */
    public function legalTypes(): array
    {
        $pages = $this->site->typeConfig()['pages'];
        $legal = array_keys(array_filter($pages, fn ($p) => ($p['nav'] ?? null) === 'legal'));

        return $legal !== [] ? $legal : ['privacy', 'terms'];
    }

    /** @return array<int, array{label: string, href: string}> */
    public function legalLinks(): array
    {
        return collect($this->legalTypes())
            ->filter(fn ($t) => $this->pages->has($t))
            ->map(fn ($t) => ['label' => $this->pages[$t]->title, 'href' => $this->href($this->pages[$t]->slug)])
            ->values()->all();
    }

    public function primaryCta(): ?array
    {
        return $this->ctaLinks(1)[0] ?? $this->fallbackCta();
    }

    public function image(?string $source, int $maxWidth = 1600): ?array
    {
        return $this->media->publish($source, $maxWidth);
    }

    /**
     * Brand images not yet shown on this page; they count as shown from now
     * on, so a page never repeats an image (and its alt) across blocks.
     *
     * @return array<int, array{image: array, alt: string, caption: ?string}>
     */
    public function gallery(int $limit = 8): array
    {
        $items = [];
        foreach ($this->brand->media ?? [] as $item) {
            if (($item['type'] ?? 'image') !== 'image' || ! $this->useImage($item['path'] ?? null)) {
                continue;
            }
            if ($img = $this->image($item['path'] ?? null, 1200)) {
                $items[] = ['image' => $img, 'alt' => filled($item['alt'] ?? null) ? $item['alt'] : ($item['caption'] ?? $this->brand->product_name), 'caption' => $item['caption'] ?? null];
            }
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * Picture slots of the site in priority order: the first hero or banner
     * of each page, home first.
     *
     * @return array<int, string> e.g. ["hero:home", "banner:promotions"]
     */
    public function pictureSlots(): array
    {
        if ($this->slots !== null) {
            return $this->slots;
        }
        // Site type order (home, then the main pages), not database order.
        $order = array_flip(array_keys($this->site->typeConfig()['pages']));
        $types = collect($this->pages->keys())->sortBy(fn ($t) => [$t === 'home' ? 0 : 1, $order[$t] ?? PHP_INT_MAX])->values();
        $slots = [];
        foreach ($types as $type) {
            $blocks = array_column($this->blocks($type), 'block');
            $visual = collect($blocks)->first(fn ($b) => in_array($b, self::PICTURE_BLOCKS, true));
            if ($visual) {
                $slots[] = $visual.':'.$type;
            } elseif ($this->wantsCover($type, $blocks)) {
                $slots[] = 'cover:'.$type;
            }
        }

        return $this->slots = $slots;
    }

    /**
     * Slots an AI picture may fill: the home page's first-screen hero / banner and the picture of each
     * column in the header menu (one per menu item). Other pages, games and articles never get one.
     *
     * @return array<int, string>
     */
    public function aiSlots(): array
    {
        $types = ['home', ...$this->menuTypes()];

        return array_values(array_filter($this->pictureSlots(), fn ($slot) => in_array(explode(':', $slot, 2)[1], $types, true)));
    }

    /**
     * Width / height of the box a slot's picture fills on a desktop screen, from the layout the page's block
     * uses (split hero 4:3, stacked 21:9, full-background hero 16:9, page cover 21:8…), so AI pictures are drawn
     * in the shape they are shown in.
     */
    public function slotRatio(string $slot): float
    {
        [$block, $type] = array_pad(explode(':', $slot, 2), 2, 'home');
        if ($block === 'cover') {
            return 21 / 8;
        }
        $entry = collect($this->blocks($type))->firstWhere('block', $block) ?? [];
        $variant = $entry['variant'] ?? null;
        $base = Variants::base($block, $variant);
        if ($block === 'hero' && $variant === 'royal') {
            return 1.0;
        }

        return match ($block === 'hero' ? $base : $block) {
            'split' => 4 / 3,
            'stacked' => 21 / 9,
            'image-bg', 'centered' => 16 / 9,
            'banner' => 21 / 9,
            default => 16 / 10,
        };
    }

    /** Page types of the header menu's top-level items, in menu order. */
    public function menuTypes(): array
    {
        $byHref = collect(array_keys($this->site->typeConfig()['pages']))->push('blog')
            ->filter(fn ($t) => $t === 'blog' || $this->pages->has($t))
            ->mapWithKeys(fn ($t) => [$this->link($t)['href'] => $t]);

        return collect($this->navLinks())->map(fn ($l) => $byHref[$l['href']] ?? null)->filter()->values()->all();
    }

    /** Content pages without a hero get a cover picture; legal, utility and form pages do not. */
    protected function wantsCover(string $type, array $blocks): bool
    {
        if ($blocks === [] || in_array($type, $this->legalTypes(), true) || in_array($type, ['blog', 'article', 'not_found'], true)) {
            return false;
        }

        return ! in_array($blocks[0], ['legal', 'html_sitemap', 'site_search', 'contact', 'cookie_settings', 'glossary'], true);
    }

    /** Brand and reference pictures, in their order. */
    public function realPictures(): Collection
    {
        return collect($this->brand->media ?? [])
            ->filter(fn ($m) => ($m['type'] ?? 'image') === 'image' && filled($m['path'] ?? null))->values();
    }

    /**
     * The picture of a page's hero / banner / cover: the slot's AI picture,
     * else real pictures shared out one per slot, else reference pictures.
     *
     * @return array{path: string, alt: string}|null
     */
    public function slotPicture(string $block, ?string $pageType): ?array
    {
        if ($pageType === null) {
            return null;
        }
        $slot = $block.':'.$pageType;
        $index = array_search($slot, $this->pictureSlots(), true);
        // The slot's AI picture first; where drawing failed, real pictures, then the reference site's.
        $ai = in_array($slot, $this->aiSlots(), true) ? ($this->site->ai_images[$slot] ?? null) : null;
        if (filled($ai['path'] ?? null)) {
            return ['path' => $ai['path'], 'alt' => $ai['alt'] ?? $this->brand->product_name];
        }
        $real = $this->realPictures();
        if ($index !== false && isset($real[$index])) {
            return ['path' => $real[$index]['path'], 'alt' => filled($real[$index]['alt'] ?? null) ? $real[$index]['alt'] : $this->brand->product_name];
        }
        // No AI picture: a reference picture the real ones left over (wide ones first), drawn in the site's own random order.
        if ($index !== false && ($pic = $this->referenceSlotPicture($index - $real->count()))) {
            return $pic;
        }
        // Then the real pictures in turn rather than leave the slot empty.
        if ($index !== false && $real->isNotEmpty()) {
            $pic = $real[$index % $real->count()];

            return ['path' => $pic['path'], 'alt' => filled($pic['alt'] ?? null) ? $pic['alt'] : $this->brand->product_name];
        }

        return null;
    }

    /**
     * Pictures downloaded from the reference site that are not among the
     * real pictures, in a random order stable for the site, each with its
     * role (logo, banner, photo) and whether it shows a year already over.
     *
     * @return Collection<int, array{path: string, alt: string, width: int, height: int, words: string, role: string, expired: bool}>
     */
    public function referencePictures(): Collection
    {
        if ($this->referenceCache !== null) {
            return $this->referenceCache;
        }
        $real = $this->realPictures()->pluck('path')->flip();
        $seed = (string) ($this->site->id ?? $this->site->domain_id ?? '');
        // A picture named after a provider is that provider's logo.
        $providers = $this->allEntries()->where('collection', 'provider')->map(fn (Entry $e) => SeoRules::normalize($e->title))->filter()->flip();

        return $this->referenceCache = ReferenceLibrary::pictures($this->site)
            ->reject(fn ($p) => isset($real[$p['path']]))
            ->map(fn ($p) => [
                'alt' => $p['alt'] ?? $this->brand->product_name,
                'words' => $p['words'] ?? (string) $p['alt'],
                'role' => filled($p['alt']) && isset($providers[SeoRules::normalize($p['alt'])])
                    ? PictureRole::LOGO : PictureRole::of($p['path'], ($p['source'] ?? '').' '.$p['alt'], $p['width'] ?: null, $p['height'] ?: null),
                'expired' => PictureRole::expired(($p['source'] ?? '').' '.($p['words'] ?? $p['alt'])),
            ] + $p)
            ->sortBy(fn ($p) => md5($seed.'|'.$p['path']))->values();
    }

    /** Reference pictures that may stand in for a card or a block: ordinary pictures, no logos, banners or past years. */
    public function photoPictures(): Collection
    {
        return $this->referencePictures()->filter(fn ($p) => $p['role'] === PictureRole::PHOTO && ! $p['expired'])->values();
    }

    /** The n-th reference picture for a hero / banner / cover slot: wide pictures first, then the rest; never a logo. */
    protected function referenceSlotPicture(int $n): ?array
    {
        $pictures = $this->referencePictures()->filter(fn ($p) => $p['role'] !== PictureRole::LOGO && ! $p['expired'])->values();
        if ($n < 0 || $pictures->isEmpty()) {
            return null;
        }
        // Unknown sizes count as wide enough: the hero shows them uncropped either way.
        $ordered = $pictures->partition(fn ($p) => ! $p['height'] || $p['width'] >= $p['height'] * 1.3)->flatten(1)->values();
        $pic = $ordered[$n % $ordered->count()];

        return ['path' => $pic['path'], 'alt' => $pic['alt']];
    }

    /**
     * The picture whose own words (card name and text, alt) fit the place's
     * words best: "Telegram channel" finds the Telegram picture. Logos only
     * when the place names them. Null when none fits well enough.
     *
     * @return array{path: string, alt: string}|null
     */
    public function matchPicture(?string $text, bool $onPage = true): ?array
    {
        if (blank($text)) {
            return null;
        }
        $ignore = collect([$this->brand->product_name, $this->site->name])->flatMap(fn ($n) => explode(' ', SeoRules::normalize((string) $n)))->filter()->all();
        $candidates = $this->realPictures()
            ->map(fn ($m) => ['path' => $m['path'], 'alt' => (string) ($m['alt'] ?? ''), 'words' => trim(($m['alt'] ?? '').' '.($m['caption'] ?? '')), 'role' => PictureRole::PHOTO, 'expired' => false])
            ->merge($this->referencePictures());
        $best = null;
        $score = 0.0;
        foreach ($candidates as $c) {
            if ($c['expired'] || ($onPage && isset($this->usedImages[$c['path']]))) {
                continue;
            }
            $s = PictureRole::match($text, $c['words'], $ignore);
            // A logo must carry the place's name, not just share a word with it.
            if ($c['role'] === PictureRole::LOGO && $s < 1.0) {
                continue;
            }
            if ($s > $score) {
                [$best, $score] = [$c, $s];
            }
        }

        return $best && $score >= 0.5 ? ['path' => $best['path'], 'alt' => filled($best['alt']) ? $best['alt'] : $this->brand->product_name] : null;
    }

    /**
     * Every picture that may stand in for a card (brand pictures, ordinary
     * reference pictures, then the pictures of games, promotions and other
     * entries), without repeats, logos or text banners.
     *
     * @return Collection<int, array{path: string, alt: string}>
     */
    public function picturePool(): Collection
    {
        return $this->poolCache ??= $this->realPictures()
            ->filter(fn ($m) => PictureRole::of($m['path'], $m['alt'] ?? null) === PictureRole::PHOTO)
            ->map(fn ($m) => ['path' => $m['path'], 'alt' => filled($m['alt'] ?? null) ? $m['alt'] : $this->brand->product_name])
            ->merge($this->photoPictures()->map(fn ($p) => ['path' => $p['path'], 'alt' => $p['alt']]))
            ->merge($this->allEntries()->filter(fn (Entry $e) => filled($e->image) && $e->collection !== 'provider')->map(fn (Entry $e) => ['path' => $e->image, 'alt' => $e->title]))
            ->unique('path')->values();
    }

    /**
     * A stand-in picture for a card or block that has none of its own: the
     * picture that fits its words ($text) when there is one, else a pool
     * picture not yet shown on this page, starting from a stable spot for the
     * key so the same card keeps the same picture. Null once every picture is
     * on the page: a page never shows one picture twice.
     *
     * @return array{image: array, alt: string}|null
     */
    public function fallbackImage(string $key, int $maxWidth = 800, ?string $text = null): ?array
    {
        if (($match = $this->matchPicture($text)) && $this->useImage($match['path']) && ($image = $this->image($match['path'], $maxWidth))) {
            return ['image' => $image, 'alt' => $match['alt']];
        }
        $pool = $this->picturePool();
        if ($pool->isEmpty()) {
            return null;
        }
        $start = crc32($key) % $pool->count();
        $ordered = $pool->slice($start)->merge($pool->slice(0, $start));
        foreach ($ordered as $pick) {
            if ($this->useImage($pick['path']) && ($image = $this->image($pick['path'], $maxWidth))) {
                return ['image' => $image, 'alt' => $pick['alt']];
            }
        }

        return null;
    }

    /**
     * A picture for an item (game, promotion, notice…) that has none of its
     * own: the picture that fits its name and summary first, else a random
     * ordinary reference picture not shown on this page, preferring ones no
     * other item owns, so an item never wears another item's cover while a
     * free picture is left.
     *
     * @return array{image: array, alt: string}|null
     */
    /** An item's own picture, else (games) the AI game screen drawn for it; null when it has neither. */
    public function entryCover(Entry $entry, int $maxWidth = 640): ?array
    {
        if ($entry->image && ($img = $this->image($entry->image, $maxWidth))) {
            $this->useImage($entry->image);

            return $img;
        }

        return null;
    }

    public function entryFallback(Entry $entry, int $maxWidth = 640): ?array
    {
        if (($match = $this->matchPicture($entry->title.' '.$entry->summary)) && $this->useImage($match['path']) && ($image = $this->image($match['path'], $maxWidth))) {
            return ['image' => $image, 'alt' => $entry->title];
        }
        $owned = $this->allEntries()->pluck('image')->filter()->flip();
        [$free, $taken] = $this->photoPictures()->partition(fn ($p) => ! isset($owned[$p['path']]));
        $pool = $free->values()->merge($taken->values());
        if ($pool->isEmpty()) {
            return null;
        }
        $start = hexdec(substr(md5($entry->collection.':'.$entry->id.':'.$entry->title), 0, 8)) % max(1, $free->count() ?: $pool->count());
        $ordered = $pool->slice($start)->merge($pool->slice(0, $start));
        foreach ($ordered as $pick) {
            if ($this->useImage($pick['path']) && ($image = $this->image($pick['path'], $maxWidth))) {
                return ['image' => $image, 'alt' => $entry->title];
            }
        }

        return null;
    }

    /** Mark an image as shown on the current page; false when it already was. */
    public function useImage(?string $path): bool
    {
        if (! $path || isset($this->usedImages[$path])) {
            return false;
        }
        $this->usedImages[$path] = true;

        return true;
    }

    /**
     * The header logo. A wide wordmark (already showing the name) is shown at
     * full height on its own, sharp enough for its width; a square mark sits
     * next to the name.
     *
     * @return array{src: string, avif: ?string, width: int, height: int, wordmark: bool}|null
     */
    public function logo(): ?array
    {
        $logo = $this->site->logo_path ? $this->image($this->site->logo_path, 160) : null;
        if (! $logo || empty($logo['height'])) {
            return $logo ? $logo + ['wordmark' => false] : null;
        }
        $wordmark = $logo['width'] / $logo['height'] >= 1.6;
        if ($wordmark) {
            $logo = $this->image($this->site->logo_path, 480) ?? $logo;
        }

        return $logo + ['wordmark' => $wordmark];
    }

    /** All entries of the site, in their sort order. */
    protected array $childCache = [];

    public function allEntries(): Collection
    {
        return $this->entryCache ??= $this->site->exists
            ? $this->site->entries()->orderBy('sort')->orderBy('id')->get()
            : collect();
    }

    /**
     * Entries of a collection matching a section filter: all, hot, new,
     * classic, featured, demo, active, upcoming, ongoing, ended, latest,
     * tag:x, type:x, theme:x or device:x.
     * "hot" and "new" fall back to sort order and date when nothing is tagged.
     */
    public function entries(string $collection, string $filter = 'all', ?int $limit = null): Collection
    {
        $items = $this->allEntries()->where('collection', $collection)->values();
        $byDate = fn (Collection $c) => $c->sortByDesc(fn (Entry $e) => $e->date()?->timestamp ?? 0)->values();
        $tagged = fn (string $tag) => $items->filter(fn (Entry $e) => in_array($tag, $e->tags(), true))->values();
        $live = fn () => $items->reject(fn (Entry $e) => $e->status() === 'ended');

        $result = match (true) {
            $filter === 'hot' => $tagged('hot')->whenEmpty(fn () => $items),
            // "New" means tagged new or dated: undated items are not new, the section then stays out.
            $filter === 'new' => $tagged('new')->whenEmpty(fn () => $byDate($items->filter(fn (Entry $e) => $e->date() !== null))),
            $filter === 'featured' => $items->filter(fn (Entry $e) => $e->get('featured') || in_array('featured', $e->tags(), true))->whenEmpty($live),
            $filter === 'active' => $live(),
            $filter === 'ongoing' => $items->filter(fn (Entry $e) => in_array($e->status(), ['ongoing', null], true)),
            $filter === 'upcoming' && $collection === 'game' => $items->filter(fn (Entry $e) => in_array('upcoming', $e->tags(), true) || ($e->date()?->isFuture() ?? false)),
            in_array($filter, ['upcoming', 'ended'], true) => $items->filter(fn (Entry $e) => $e->status() === $filter),
            $filter === 'demo' => $items->filter(fn (Entry $e) => (bool) $e->get('demo')),
            str_starts_with($filter, 'type:') => $items->filter(fn (Entry $e) => in_array(substr($filter, 5), (array) $e->get('types', []), true)),
            str_starts_with($filter, 'theme:') => $items->filter(fn (Entry $e) => in_array(substr($filter, 6), (array) $e->get('theme_keys', []), true)),
            str_starts_with($filter, 'device:') => $items->filter(fn (Entry $e) => in_array(substr($filter, 7), (array) $e->get('devices', []), true)),
            $filter === 'latest' => $byDate($items),
            str_starts_with($filter, 'tag:') => $tagged(substr($filter, 4)),
            str_starts_with($filter, 'mech:') => $items->filter(fn (Entry $e) => SiteStructure::usesMechanic($e, substr($filter, 5))),
            $filter === 'classic' => $tagged('classic'),
            default => in_array($collection, ['news', 'notice'], true) ? $byDate($items) : $items,
        };

        return ($limit ? $result->take($limit) : $result)->values();
    }

    /**
     * The shape of a list's cards, from its items' own pictures: the most
     * common picture ratio (square game icons get square cards, so nothing
     * painted on them is cut off) and, for small pictures, the widest a card
     * may grow (1.5× the picture) so they are never blown up into a blur.
     *
     * @return array{ratio: ?string, cap: ?int} ratio null: too few own pictures, the layout keeps its own shape
     */
    public function tileShape(Collection $entries): array
    {
        $sizes = $entries->map(fn (Entry $e) => $e->image ? $this->image($e->image, 640) : null)->filter(fn ($i) => ($i['width'] ?? 0) > 0 && ($i['height'] ?? 0) > 0)->values();
        if ($sizes->count() < max(1, (int) ceil($entries->count() / 2))) {
            return ['ratio' => null, 'cap' => null];
        }
        $ratios = $sizes->map(fn ($i) => $i['width'] / $i['height'])->sort()->values();
        $median = $ratios[intdiv($ratios->count(), 2)];
        $ratio = match (true) {
            $median < 0.85 => '3/4',
            $median <= 1.18 => '1/1',
            $median <= 1.55 => '4/3',
            default => '16/9',
        };
        $widths = $sizes->pluck('width')->sort()->values();
        $width = $widths[intdiv($widths->count(), 2)];

        // A card never gets narrower than a readable one, however small the picture (provider logos can be 40px).
        return ['ratio' => $ratio, 'cap' => $width < 420 ? max(300, (int) round($width * 1.5)) : null];
    }

    /** Like entries(), but only items no other section of this page listed yet. */
    public function pickEntries(string $collection, string $filter, int $limit): Collection
    {
        $all = $this->entries($collection, $filter);
        $fresh = $all->reject(fn (Entry $e) => isset($this->shownEntries[$e->id]));
        // A later section never repeats what an earlier one listed: with nothing new left it stays out.
        $chosen = $fresh->take($limit)->values();
        foreach ($chosen as $entry) {
            $this->shownEntries[$entry->id] = true;
        }

        return $chosen;
    }

    /** Page type hosting a collection's detail pages, when the site has it. */
    public function ownerType(string $collection): ?string
    {
        $owner = SiteStructure::owner($this->site->typeConfig(), $collection);

        return $owner && $this->pages->has($owner) ? $owner : null;
    }

    /** "{owner page slug}/{entry slug}", or null when the site has no page for the collection. */
    public function entryPath(Entry $entry): ?string
    {
        $owner = $this->ownerType($entry->collection);

        return $owner ? UrlScheme::entryPath($this->site, $entry->collection, (string) $this->pages[$owner]->slug, $entry->slug) : null;
    }

    public function entryHref(Entry $entry): ?string
    {
        $path = $this->entryPath($entry);

        return $path !== null ? $this->href($path) : null;
    }

    /**
     * Level-3 pages of a split page (one per type, theme, knowledge article…):
     * every chosen section outside the index with its own copy, at
     * "{page slug}/{child slug}".
     *
     * @return Collection<int, array{type: string, key: string, path: string, href: string, title: string, excerpt: string, count: ?int}>
     */
    public function children(string $pageType): Collection
    {
        $def = $this->site->typeConfig()['pages'][$pageType] ?? [];
        $page = $this->pages->get($pageType);
        if (empty($def['split']) || ! $page) {
            return collect();
        }
        $index = (array) ($def['split']['index'] ?? []);

        return $this->childCache[$pageType] ??= collect($def['sections'])
            ->reject(fn ($s) => in_array($s['key'], $index, true))
            ->map(function ($s) use ($page, $pageType) {
                $data = $page->content[$s['key']] ?? [];
                $count = ! empty($s['collection']) ? $this->entries($s['collection'], $s['filter'] ?? 'all')->count() : null;
                if (blank($data['heading'] ?? null) || $count === 0) {
                    return null;
                }
                $path = trim($page->slug.'/'.self::childSlug($s['key'], $data), '/');
                $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($data['intro'] ?? $data['html'] ?? ''))));

                return ['type' => $pageType, 'key' => $s['key'], 'path' => $path, 'href' => $this->href($path), 'title' => $data['heading'], 'excerpt' => SeoHead::limit($text, 140), 'count' => $count];
            })->filter()->values();
    }

    /** Every level-3 page of the site. */
    public function allChildren(): Collection
    {
        return $this->pages->keys()->flatMap(fn ($type) => $this->children($type))->values();
    }

    /** The child page of a split page's section, if the site has it. */
    public function child(string $pageType, string $key): ?array
    {
        return $this->children($pageType)->firstWhere('key', $key);
    }

    public static function childSlug(string $key, array $data): string
    {
        return filled($data['slug'] ?? null) ? (string) $data['slug'] : str_replace('_', '-', $key);
    }

    /**
     * Breadcrumb trail down to a page: home, its parent pages (dropdown pages
     * sit under their menu page), the page itself.
     *
     * @return array<int, array{name: string, url: string}>
     */
    public function trail(?string $pageType): array
    {
        $crumbs = [];
        $types = $this->site->typeConfig()['pages'];
        for ($type = $pageType, $guard = 0; $type && $guard < 5; $type = $types[$type]['parent'] ?? null, $guard++) {
            if ($type === 'blog') {
                array_unshift($crumbs, ['name' => $this->t('blog'), 'url' => $this->url(UrlScheme::blogPath($this->site))]);

                continue;
            }
            if ($type === 'home' || ! $this->pages->has($type)) {
                break;
            }
            array_unshift($crumbs, ['name' => SeoRules::navLabel($this->pages[$type]->title, null), 'url' => $this->url($this->pages[$type]->slug)]);
        }
        array_unshift($crumbs, ['name' => $this->t('home'), 'url' => $this->url()]);

        return $crumbs;
    }

    /** Definition of a page section (collection, filter, link…) from the site type. */
    public function section(string $pageType, ?string $key): array
    {
        return collect($this->site->typeConfig()['pages'][$pageType]['sections'] ?? [])->firstWhere('key', $key) ?? [];
    }
}
