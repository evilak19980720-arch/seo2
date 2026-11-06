<?php

namespace App\Services\Render;

use App\Enums\ArticleStatus;
use App\Models\Site;
use App\Services\Sites\UrlScheme;
use App\Support\Settings;
use Illuminate\Support\Carbon;

class SitemapBuilder
{
    /** Crawlers that collect training data (blocked by default; search keeps working). */
    public const TRAINING_BOTS = ['GPTBot', 'Google-Extended', 'CCBot', 'ClaudeBot', 'anthropic-ai', 'Applebot-Extended', 'Bytespider', 'meta-externalagent', 'cohere-training-data-crawler', 'Diffbot', 'omgili', 'Timpibot'];

    /** AI search and assistant fetchers: they cite and link the site, so they are allowed. */
    public const AI_SEARCH_BOTS = ['OAI-SearchBot', 'ChatGPT-User', 'PerplexityBot', 'Perplexity-User', 'Claude-SearchBot', 'Claude-User', 'DuckAssistBot', 'MistralAI-User'];

    /**
     * Same rules on every site, written in a per-site way so robots.txt files cannot be lined up:
     * the order of groups and crawler names, one group per crawler or one shared group, an optional
     * redundant "Allow: /", where the sitemap line goes. The ad beacon path is not listed (crawlers
     * never POST to it), so no site shows the shared pattern of that path.
     */
    public static function robots(Site $site): string
    {
        $seed = 'robots|'.($site->domain_id ?: $site->id).'|'.config('app.key');
        $int = fn (string $salt, int $max) => $max <= 1 ? 0 : hexdec(substr(hash_hmac('sha256', $salt, $seed), 0, 8)) % $max;
        $shuffle = function (array $list, string $salt) use ($seed) {
            usort($list, fn ($a, $b) => strcmp(hash_hmac('md5', $salt.$a, $seed), hash_hmac('md5', $salt.$b, $seed)));

            return $list;
        };
        $nl = "\n";
        $group = function (array $agents, array $rules, string $salt) use ($int, $shuffle, $nl) {
            $agents = $shuffle($agents, $salt);
            // One group naming every crawler, or one group per crawler.
            if (count($agents) > 1 && $int($salt.'split', 3) === 0) {
                return implode($nl, array_map(fn ($a) => "User-agent: {$a}{$nl}".implode($nl, $rules), $agents)).$nl;
            }

            return 'User-agent: '.implode("{$nl}User-agent: ", $agents).$nl.implode($nl, $rules).$nl;
        };

        $groups = [$group(['*'], $int('allow', 2) ? ['Allow: /'] : ['Disallow:'], 'all')];
        if (Settings::get('robots_allow_ai_search', true) && $int('ai-search', 3) > 0) {
            // Redundant with "*", so some sites name the AI search crawlers and some do not.
            $groups[] = $group(self::AI_SEARCH_BOTS, $int('ai-allow', 2) ? ['Allow: /'] : ['Disallow:'], 'search');
        }
        if (Settings::get('robots_block_ai_training', true)) {
            $groups[] = $group(self::TRAINING_BOTS, ['Disallow: /'], 'training');
        }
        $first = array_shift($groups);
        $groups = $int('order', 2) ? $groups : array_reverse($groups);
        // "*" first or last: crawlers pick the group that names them, so the order changes nothing.
        $groups = $int('star', 2) ? [$first, ...$groups] : [...$groups, $first];
        $sitemap = "Sitemap: {$site->baseUrl()}/sitemap.xml{$nl}";
        $body = implode($nl, $groups);

        return $int('sitemap-top', 3) === 0 ? $sitemap.$nl.$body : $body.$nl.$sitemap;
    }

    /** Only indexable, 200, canonical URLs with real lastmod, plus the images each page shows. */
    public static function sitemap(Site $site, SiteRenderer $renderer): string
    {
        $urls = [];
        $latestArticle = $renderer->listedArticles()->max('updated_at');
        $og = $renderer->ogImageUrl();

        foreach ($renderer->ctx->pages as $page) {
            if ($renderer->isNoindex($page)) {
                continue;
            }
            $hasList = collect($renderer->ctx->blocks($page->type))->contains('block', 'article_list');
            $changed = $page->modifiedAt();
            $lastmod = $hasList && $latestArticle && $latestArticle > $changed ? $latestArticle : $changed;
            $urls[] = [$site->url($page->slug), $lastmod, $page->type === 'home' && $og ? [$og] : []];
        }
        foreach ($renderer->childPages() as [$page, $child]) {
            $urls[] = [$site->url($child['path']), $page->modifiedAt(), []];
        }
        foreach ($renderer->entryPages() as $entry) {
            $image = $entry->image ? $renderer->ctx->image($entry->image, 1400) : null;
            $urls[] = [$site->url($renderer->ctx->entryPath($entry)), $entry->modifiedAt(), $image ? [MediaPublisher::absolute($site, $image['src'])] : []];
        }
        if ($renderer->blogIsIndexable()) {
            $urls[] = [$site->url(UrlScheme::blogPath($site)), $latestArticle, []];
        }
        foreach ($renderer->articles() as $article) {
            if ($article->status === ArticleStatus::Published) {
                $image = $article->featured_image ? $renderer->ctx->image($article->featured_image, 1400) : null;
                $urls[] = [$site->url($article->path()), $article->updated_at ?? $article->published_at, $image ? [MediaPublisher::absolute($site, $image['src'])] : []];
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'."\n";
        foreach ($urls as [$loc, $lastmod, $images]) {
            $xml .= '<url><loc>'.htmlspecialchars($loc, ENT_XML1).'</loc>'.($lastmod ? '<lastmod>'.Carbon::parse($lastmod)->toAtomString().'</lastmod>' : '');
            foreach ($images as $img) {
                $xml .= '<image:image><image:loc>'.htmlspecialchars($img, ENT_XML1).'</image:loc></image:image>';
            }
            $xml .= "</url>\n";
        }

        return $xml.'</urlset>'."\n";
    }

    public static function feed(Site $site, SiteRenderer $renderer): string
    {
        $items = '';
        foreach ($renderer->listedArticles()->take(20) as $article) {
            $items .= '<item><title>'.htmlspecialchars($article->title, ENT_XML1).'</title>'
                .'<link>'.htmlspecialchars($site->url($article->path()), ENT_XML1).'</link>'
                .'<guid isPermaLink="true">'.htmlspecialchars($site->url($article->path()), ENT_XML1).'</guid>'
                .'<pubDate>'.$article->published_at?->toRssString().'</pubDate>'
                .'<description>'.htmlspecialchars((string) $article->meta_description, ENT_XML1).'</description></item>'."\n";
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<rss version="2.0"><channel><title>'.htmlspecialchars($site->name, ENT_XML1).'</title>'
            .'<link>'.$site->url().'</link><description>'.htmlspecialchars((string) $site->description, ENT_XML1).'</description>'
            .'<language>'.strtolower($site->locale).'</language>'."\n".$items.'</channel></rss>'."\n";
    }
}
