<?php

namespace App\Services\Sites;

use App\Models\GoneUrl;
use App\Models\Page;
use App\Models\Site;
use App\Services\Render\SiteRenderer;
use App\Services\Render\StaticSiteBuilder;

/**
 * Each site's own URL words (config/url_slugs.php plus the spare words in UrlWords), so thousands of sites do
 * not share one path layout: page slugs, where detail pages live, the article
 * section, its paging word and where single articles live. Stored on the site
 * (sites.url_scheme) once and kept; a site without one keeps the classic paths
 * (/blog/, /blog/page/2/, detail pages under their list page) until it is
 * next generated; a live site's old addresses then answer 301 to the new ones.
 */
class UrlScheme
{
    public const CLASSIC = ['blog' => 'blog', 'paging' => 'page', 'article' => null, 'detail' => []];

    /** @var array<int, array> scheme per site id for this process (articles ask for their path often) */
    protected static array $memo = [];

    public static function enabled(): bool
    {
        return (bool) config('platform.randomize_urls', true);
    }

    public static function forget(?int $siteId = null): void
    {
        if ($siteId === null) {
            self::$memo = [];
        } else {
            unset(self::$memo[$siteId]);
        }
    }

    /** @return array{blog: string, paging: string, article: ?string, detail: array<string, ?string>} */
    public static function of(?Site $site): array
    {
        if (! $site) {
            return self::CLASSIC;
        }

        return self::$memo[$site->id ?? 0] ??= array_replace(self::CLASSIC, (array) $site->url_scheme);
    }

    public static function forSiteId(int $siteId): array
    {
        return self::$memo[$siteId] ?? self::of(Site::find($siteId));
    }

    /**
     * Draws the site's words once; a site that has a scheme keeps it. Returns true when the words
     * were drawn just now (the pages then take new slugs too; a live site's old addresses are sent
     * to the new ones with redirect()). Picks are stable per site and favour words fewer sites use.
     */
    public static function ensure(Site $site): bool
    {
        if (! self::enabled() || filled($site->url_scheme)) {
            return false;
        }
        $lang = $site->language();
        $scheme = [
            'blog' => self::draw($site, 'blog', UrlWords::pool('blog', $lang) ?? ['blog']) ?? 'blog',
            'paging' => self::draw($site, 'paging', UrlWords::pool('paging', $lang) ?? ['page']) ?? 'page',
            'article' => self::draw($site, 'article', UrlWords::pool('article', $lang) ?? [null]),
            'detail' => [],
        ];
        foreach (array_keys((array) config('url_slugs.detail', [])) as $collection) {
            $scheme['detail'][$collection] = self::draw($site, 'detail.'.$collection, UrlWords::pool('detail.'.$collection, $lang) ?? [null]);
        }
        $site->forceFill(['url_scheme' => $scheme])->save();
        self::forget($site->id);

        return true;
    }

    /**
     * Every address the site serves, keyed by what it shows (page type, entry, article, list page),
     * so addresses taken before and after a change can be paired.
     *
     * @return array<string, string>
     */
    public static function addresses(Site $site): array
    {
        $site = $site->fresh(['domain', 'brandProfile']);
        if (! $site?->domain) {
            return [];
        }
        $renderer = new SiteRenderer($site, StaticSiteBuilder::dirFor($site));
        $out = [];
        foreach ($renderer->ctx->pages as $type => $page) {
            if ($page->slug !== '') {
                $out["page:{$type}"] = trim($page->slug, '/');
            }
        }
        foreach ($renderer->childPages() as [$page, $child]) {
            $out["child:{$page->type}:".($child['key'] ?? basename($child['path']))] = trim($child['path'], '/');
        }
        foreach ($renderer->entryPages() as $entry) {
            $out["entry:{$entry->collection}:{$entry->id}"] = trim((string) $renderer->ctx->entryPath($entry), '/');
        }
        for ($n = 1; $n <= max(1, $renderer->blogPageCount()); $n++) {
            $out["blog:{$n}"] = self::blogPath($site, $n);
        }
        foreach ($renderer->articles() as $article) {
            $out["article:{$article->id}"] = $article->path();
        }

        return $out;
    }

    /**
     * Old addresses of a live site answer 301 to where the same thing now lives; an address that is
     * live again stops redirecting.
     *
     * @param  array<string, string>  $before  addresses() taken before the change
     */
    public static function redirect(Site $site, array $before): int
    {
        $host = $site->domain?->name;
        if (! $host || $before === []) {
            return 0;
        }
        $after = self::addresses($site);
        GoneUrl::where('host', $host)->whereIn('path', array_values($after))->delete();
        $moved = 0;
        foreach ($before as $key => $old) {
            $new = $after[$key] ?? null;
            if ($new !== null && $new !== $old && ! in_array($old, $after, true)) {
                GoneUrl::updateOrCreate(['host' => $host, 'path' => $old], ['to' => '/'.$new.'/']);
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * After the pages have their slugs: section words must not be the first part of a page slug
     * (or of each other), else the next free word, else the classic place.
     */
    public static function settle(Site $site): void
    {
        $scheme = $site->url_scheme;
        if (! is_array($scheme) || $scheme === []) {
            return;
        }
        $taken = $site->pages()->pluck('slug')->map(fn ($s) => explode('/', (string) $s)[0])->filter()->flip()->all();
        $lang = $site->language();
        $free = function (?string $word, array $pool) use (&$taken): ?string {
            foreach (array_merge([$word], $pool) as $candidate) {
                if ($candidate === null) {
                    return null;
                }
                if (! isset($taken[$candidate])) {
                    $taken[$candidate] = true;

                    return $candidate;
                }
            }

            return null;
        };
        $scheme['blog'] = $free($scheme['blog'] ?? 'blog', array_merge(UrlWords::pool('blog', $lang) ?? [], ['blog', 'news', 'posts'])) ?? 'articles-'.$site->id;
        $scheme['article'] = isset($scheme['article']) ? $free($scheme['article'], []) : null;
        foreach ((array) ($scheme['detail'] ?? []) as $collection => $word) {
            $scheme['detail'][$collection] = $word !== null ? $free($word, []) : null;
        }
        if ($scheme !== $site->url_scheme) {
            $site->forceFill(['url_scheme' => $scheme])->save();
        }
        self::forget($site->id);
    }

    /**
     * The page's slug from its word list: kept when the site already uses one of them, else the
     * word fewest other sites use for that page (the site's seed breaks ties), skipping $used.
     *
     * @param  array<int, string>  $used  slugs other pages of the site already have
     */
    public static function pageSlug(Site $site, string $type, string $default, ?string $current, array $used): string
    {
        $pool = UrlWords::pool("pages.{$type}", $site->language());
        if (! self::enabled() || ! is_array($pool) || $pool === []) {
            return $default;
        }
        $pool = array_values(array_diff($pool, $used));
        if ($current !== null && in_array($current, $pool, true)) {
            return $current;
        }
        if ($pool === []) {
            return $default;
        }
        $counts = Page::where('type', $type)->whereIn('slug', $pool)->where('site_id', '!=', $site->id)
            ->selectRaw('slug, count(*) as n')->groupBy('slug')->pluck('n', 'slug')->all();
        usort($pool, fn ($a, $b) => [$counts[$a] ?? 0, self::rank($site, $type, $a)] <=> [$counts[$b] ?? 0, self::rank($site, $type, $b)]);

        return $pool[0];
    }

    /** One word from a list, at random per site (lists repeat a value to weight it). */
    protected static function draw(Site $site, string $key, array $pool): ?string
    {
        if ($pool === []) {
            return null;
        }

        return $pool[hexdec(substr(md5(self::seed($site).'|'.$key), 0, 8)) % count($pool)];
    }

    protected static function rank(Site $site, string $type, string $word): string
    {
        return md5(self::seed($site).'|page|'.$type.'|'.$word);
    }

    protected static function seed(Site $site): string
    {
        return 'urls|'.($site->domain_id ?: $site->id);
    }

    // Paths --------------------------------------------------------------

    /** "blog" or the site's article section. */
    public static function blogPath(?Site $site, int $page = 1): string
    {
        $s = self::of($site);

        return $page <= 1 ? $s['blog'] : "{$s['blog']}/{$s['paging']}/{$page}";
    }

    public static function articlePath(?Site $site, string $slug): string
    {
        $s = self::of($site);

        return ($s['article'] ?: $s['blog']).'/'.$slug;
    }

    /** Detail page path: under its list page, or in the collection's own section. */
    public static function entryPath(?Site $site, string $collection, string $listSlug, string $slug): string
    {
        $word = self::of($site)['detail'][$collection] ?? null;

        return trim(($word ?: $listSlug).'/'.$slug, '/');
    }
}
