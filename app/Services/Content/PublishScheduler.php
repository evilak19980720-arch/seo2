<?php

namespace App\Services\Content;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\Site;
use App\Services\Integrations\Cloudflare;
use App\Services\Integrations\GoogleAuth;
use App\Services\Integrations\IndexNow;
use App\Services\Integrations\SearchConsole;
use App\Services\Render\StaticSiteBuilder;
use App\Support\Settings;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Weekly per-site caps by site age, then: publish → incremental rebuild of
 * every page that lists articles → Cloudflare purge of the changed URLs →
 * search engines (IndexNow / Bing, Google via the Search Console sitemap).
 */
class PublishScheduler
{
    public function __construct(protected StaticSiteBuilder $builder) {}

    public function weeklyCap(Site $site): int
    {
        $months = $site->ageInMonths();
        if ($months < 3) {
            return (int) Settings::get('cap_months_0_3', 3);
        }
        if ($months < 6) {
            return (int) Settings::get('cap_months_3_6', 5);
        }

        $cap = (int) Settings::get('cap_after_6', 5);
        $published = $site->articles()->where('status', ArticleStatus::Published->value)->where('published_at', '<', now()->subDays(30));
        $total = (clone $published)->count();
        $withImpressions = (clone $published)->where('impressions_30d', '>', 0)->count();
        if ($total > 0 && $withImpressions / $total > (float) Settings::get('cap_raise_ratio', 0.5)) {
            $cap = min((int) Settings::get('cap_max', 14), $cap + (int) Settings::get('cap_step', 2));
        }

        return $cap;
    }

    public function publishedThisWeek(Site $site): int
    {
        return $site->articles()->whereNotNull('published_at')->where('published_at', '>=', now()->subDays(7))->count();
    }

    /** @var array<int, string> what the last afterChange() did, for logs */
    public array $log = [];

    /** Publish one article now: rebuild its listings and notify search engines. */
    public function publish(Article $article): array
    {
        $article->update(['status' => ArticleStatus::Published, 'published_at' => now()]);
        $this->afterChange($article);

        return $this->log;
    }

    /**
     * While a site is new (its first `staged_weeks` weeks), articles go out one at a time, spaced
     * over the week instead of together: the gap is a week divided by the weekly cap, shifted per
     * site and article, and the first one waits that long after launch. Null: no spacing.
     */
    public function nextSlot(Site $site): ?Carbon
    {
        $weeks = (int) Settings::get('staged_weeks', 6);
        $launched = $site->launched_at;
        if ($weeks <= 0 || ! $launched || $launched->lt(now()->subWeeks($weeks))) {
            return null;
        }
        $last = $site->articles()->whereNotNull('published_at')->max('published_at');
        $from = $last ? Carbon::parse($last) : $launched;
        $count = $site->articles()->whereNotNull('published_at')->count();
        $gap = 168 / max(1, $this->weeklyCap($site));
        $factor = 0.75 + (hexdec(substr(md5('gap|'.$site->id.'|'.$count), 0, 6)) / 0xFFFFFF) * 0.5;

        return $from->copy()->addMinutes((int) round($gap * $factor * 60));
    }

    /** True when the site may publish an article now (weekly cap, and the spacing of a new site). */
    public function canPublishNow(Site $site): bool
    {
        if ($this->publishedThisWeek($site) >= $this->weeklyCap($site)) {
            return false;
        }
        $slot = $this->nextSlot($site);

        return $slot === null || $slot->lte(now());
    }

    /** Publish at most one queued article for the site if under its cap. */
    public function publishNext(Site $site): ?Article
    {
        if ($site->auto_publish_paused || ! $this->canPublishNow($site)) {
            return null;
        }
        $article = $site->articles()->where('status', ArticleStatus::Queued->value)->orderBy('id')->first();
        if (! $article) {
            return null;
        }

        $this->publish($article);

        return $article;
    }

    /**
     * Pages of a new site whose release date has come: the site is rebuilt (menus, footer, sitemap
     * and related links now include them) and the new addresses go to the search engines.
     *
     * @return array<int, string> released URLs
     */
    public function releasePages(Site $site): array
    {
        $due = $site->pages()->whereNotNull('publish_at')->where('publish_at', '<=', now())
            ->when($site->built_at, fn ($q) => $q->where('publish_at', '>', $site->built_at))->get();
        if ($due->isEmpty()) {
            return [];
        }
        $this->builder->buildAll($site->load(['domain', 'brandProfile']));
        $urls = $due->map(fn ($p) => $site->url($p->slug))->all();
        $this->notify($site, [...$urls, $site->url()]);

        return $urls;
    }

    /** Rebuild affected pages, purge CDN cache and notify search engines. */
    public function afterChange(Article $article): array
    {
        $urls = $this->builder->rebuildForArticle($article);
        $site = $article->site;
        $this->log = ['已更新 '.count($urls).' 个页面（文章页、博客列表、首页、站点地图、RSS）'];

        $this->notify($site, $urls);

        return $urls;
    }

    /** Purge the CDN copies of the URLs and tell the search engines about them. */
    protected function notify(Site $site, array $urls): void
    {
        try {
            $cf = new Cloudflare;
            if ($cf->configured() && $site->domain->cf_zone_id) {
                $cf->purgeUrls($site->domain->cf_zone_id, $urls);
            }
        } catch (Throwable $e) {
            report($e);
        }

        $indexNow = new IndexNow;
        $notify = [
            'IndexNow（Bing 等）' => fn () => $indexNow->submit($site->domain->name, $urls),
            'Bing 站长平台' => fn () => $indexNow->bingSubmitUrls($site->url(), $urls),
            // Google has no ping for ordinary pages: resubmitting the sitemap makes it re-read it.
            'Google（Search Console 站点地图）' => fn () => GoogleAuth::configured() && $site->domain->gsc_status === 'verified'
                && (app(SearchConsole::class)->submitSitemap($site->domain->name, $site->baseUrl().'/sitemap.xml') ?? true),
        ];
        $sent = [];
        foreach ($notify as $name => $call) {
            try {
                if ($call()) {
                    $sent[] = $name;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->log[] = $sent !== [] ? '已推送：'.implode('、', $sent) : '未推送搜索引擎（未配置 IndexNow Key / Bing API Key / 未验证 Search Console）';
    }
}
