<?php

use App\Enums\ArticleStatus;
use App\Enums\SiteStatus;
use App\Jobs\GenerateArticleJob;
use App\Jobs\GenerateSiteArtJob;
use App\Models\AiProvider;
use App\Models\AiUsageLog;
use App\Models\Alert;
use App\Models\AnalyticsCache;
use App\Models\ArticleTask;
use App\Models\CrawlerVisit;
use App\Models\Domain;
use App\Models\GenerationTask;
use App\Models\LibraryGame;
use App\Models\Site;
use App\Services\Content\ArticlePipeline;
use App\Services\Content\PublishScheduler;
use App\Services\Domains\DomainSync;
use App\Services\Integrations\Analytics;
use App\Services\Integrations\Cloudflare;
use App\Services\Integrations\GoogleAuth;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Sites\GameLibrary;
use App\Services\Sites\SiteProvisioner;
use App\Services\Stats\ContentHealth;
use App\Services\Stats\CrawlerLogParser;
use App\Services\Stats\SearchConsoleSync;
use App\Support\Media;
use App\Support\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

$liveSites = fn () => Site::with(['domain', 'brandProfile'])->where('status', SiteStatus::Live->value)->get();

Artisan::command('content:generate', function (ArticlePipeline $pipeline, PublishScheduler $scheduler) use ($liveSites) {
    foreach ($liveSites() as $site) {
        // Articles publish as soon as they pass; the weekly cap limits how many are written.
        $queued = $site->articles()->where('status', ArticleStatus::Queued->value)->count();
        $busy = ArticleTask::where('site_id', $site->id)->whereIn('status', ['waiting', 'generating', 'polishing', 'reviewing', 'checking'])->where('created_at', '>', now()->subHour())->exists();
        if ($pipeline->ineligibleReason($site) === null && ! $busy && $queued + $scheduler->publishedThisWeek($site) < $scheduler->weeklyCap($site) && $pipeline->nextKeyword($site)) {
            GenerateArticleJob::dispatch($site);
            $this->line("queued generation for {$site->domain->name}");
        }
    }
})->purpose('Queue AI article generation for sites below their buffer');

Artisan::command('content:publish', function (PublishScheduler $scheduler) use ($liveSites) {
    foreach ($liveSites() as $site) {
        if ($article = $scheduler->publishNext($site)) {
            $this->line("published {$site->domain->name}/{$article->path()}");
        }
    }
})->purpose('Publish queued articles within each site\'s weekly cap');

Artisan::command('cloudflare:cache-html', function () {
    $cf = new Cloudflare;
    if (! $cf->configured()) {
        $this->error('Cloudflare API token is not configured');

        return 1;
    }
    $done = 0;
    foreach (Domain::whereNotNull('cf_zone_id')->whereHas('site')->get() as $domain) {
        try {
            $cf->cacheHtml($domain->cf_zone_id, $domain->name);
            $this->line("cache rule set: {$domain->name}");
            $done++;
        } catch (Throwable $e) {
            $this->warn("{$domain->name}: ".$e->getMessage());
        }
    }
    $this->info("{$done} domain(s) now cache their pages at the Cloudflare edge");
})->purpose('Add the page cache rule to every bound Cloudflare zone (new domains get it when they are set up)');

Artisan::command('pages:release', function (PublishScheduler $scheduler) use ($liveSites) {
    foreach ($liveSites() as $site) {
        foreach ($scheduler->releasePages($site) as $url) {
            $this->line("released {$url}");
        }
    }
})->purpose('Publish the pages of new sites whose release date has come (batched launch)');

Artisan::command('content:health', function (ContentHealth $health) use ($liveSites) {
    foreach ($liveSites() as $site) {
        $r = $health->handleColdContent($site);
        if ($reason = $health->circuitBreaker($site)) {
            $this->warn("{$site->domain->name}: circuit breaker — {$reason}");
        }
        if ($r['noindexed'] || $r['deleted']) {
            $this->line("{$site->domain->name}: noindexed {$r['noindexed']}, deleted {$r['deleted']}");
        }
    }
})->purpose('Cold content (noindex / 410) and traffic-drop circuit breaker');

Artisan::command('stats:search-console {--keywords} {--index}', function (SearchConsoleSync $sync) use ($liveSites) {
    if (! GoogleAuth::configured()) {
        return $this->warn('Search Console service account not configured.');
    }
    foreach ($liveSites() as $site) {
        if ($site->domain->gsc_status !== 'verified') {
            continue;
        }
        rescue(function () use ($sync, $site) {
            $sync->syncDaily($site);
            if ($this->option('keywords')) {
                $this->line("{$site->domain->name}: +".$sync->syncKeywords($site).' keywords');
            }
            if ($this->option('index')) {
                $sync->sampleIndexStatus($site);
            }
        });
    }
})->purpose('Pull Search Console performance, keyword backflow and index status');

Artisan::command('stats:analytics', function (Analytics $ga) use ($liveSites) {
    if (! GoogleAuth::configured()) {
        return $this->warn('Google service account not configured.');
    }
    foreach ($liveSites()->whereNotNull('ga4_property_id') as $site) {
        rescue(function () use ($ga, $site) {
            foreach ($ga->daily($site->ga4_property_id, now()->subDays(7)->toDateString(), 'yesterday') as $date => $row) {
                AnalyticsCache::updateOrCreate(['site_id' => $site->id, 'date' => $date], $row);
            }
        });
    }
})->purpose('Pull GA4 traffic into analytics_cache');

Artisan::command('stats:crawlers {file?}', function (CrawlerLogParser $parser, ?string $file = null) {
    $file ??= env('NGINX_SITES_LOG', '/var/log/nginx/sites.access.log');
    $key = 'crawler_log_offset:'.md5($file);
    $offset = (int) cache()->get($key, 0);
    cache()->forever($key, $parser->parse($file, $offset));
})->purpose('Count verified search engine crawler hits from the Nginx log');

Artisan::command('alerts:check', function () {
    foreach (Domain::whereNotNull('certificate_expires_at')->where('certificate_expires_at', '<', now()->addDays(21))->get() as $d) {
        Alert::raise('certificate', "域名 {$d->name} 的源站证书将于 {$d->certificate_expires_at->toDateString()} 过期", $d->site?->id, 'danger');
    }
    foreach (AiProvider::where('is_active', true)->get() as $p) {
        if ($p->monthly_budget && $p->monthSpend() >= 0.9 * $p->monthly_budget) {
            Alert::raise('ai_budget', "AI 服务商 {$p->name} 本月已用 ".round($p->monthSpend(), 2)." / {$p->monthly_budget}", null, 'warning');
        }
    }
})->purpose('Certificate and AI budget alerts');

Artisan::command('domains:activate', function (DomainSync $sync, SiteProvisioner $provisioner) {
    foreach ($sync->activatePending($provisioner) as $line) {
        $this->line($line);
    }
})->purpose('Check zones waiting for their name servers and finish setup once active');

Artisan::command('games:pictures', function () {
    $missing = 0;
    $total = 0;
    LibraryGame::query()->whereNotNull('image')->select(['id', 'title', 'image'])->chunkById(500, function ($games) use (&$missing, &$total) {
        foreach ($games as $game) {
            $total++;
            if (! Media::exists($game->image)) {
                $missing++;
                if ($missing <= 10) {
                    $this->line("缺图：{$game->title}（{$game->image}）");
                }
            }
        }
    });
    $this->info("游戏库有封面记录 {$total} 款，其中 {$missing} 款的图片文件在这台服务器的存储里找不到");
    if ($missing > 0) {
        $this->line('补图：把含图片的采集文件（library.json、library-jili-small.json、batch 文件等）用 games:import 再导入一次，同一张图会落到同一路径；或配置与原服务器相同的 OSS。然后 sites:rebuild。');
    }
})->purpose('Check that the game library pictures exist in this server\'s storage');

Artisan::command('games:localize {domain?}', function (GameLibrary $library, StaticSiteBuilder $builder, ?string $domain = null) {
    $sites = Site::with(['domain', 'brandProfile'])->whereHas('entries', fn ($q) => $q->where('collection', 'game'))
        ->when($domain, fn ($q) => $q->whereHas('domain', fn ($d) => $d->where('name', Domain::normalize($domain))))->get();
    foreach ($sites as $site) {
        $count = $library->localize($site) + $library->scrub($site);
        if ($count > 0 && in_array($site->status, [SiteStatus::Live, SiteStatus::Preview, SiteStatus::Paused], true)) {
            $builder->buildAll($site);
        }
        $this->line(($site->domain->name ?? $site->name).": {$count} 款游戏已转为 {$site->locale}");
    }
})->purpose('Show library games in each site language (themes, mechanics, series, volatility), then rebuild');

Artisan::command('admin:mfa {state : on 或 off}', function (string $state) {
    $on = in_array(strtolower($state), ['on', '1', 'true', 'yes'], true);
    Settings::set('mfa_required', $on);
    $this->info($on ? '后台已强制两步验证' : '后台不再强制两步验证（可在个人资料里自愿绑定）');
})->purpose('Turn forced two-step login for the admin on or off');

Artisan::command('sites:rebuild {domain?}', function (StaticSiteBuilder $builder, ?string $domain = null) {
    $sites = Site::with(['domain', 'brandProfile'])->whereIn('status', [SiteStatus::Live->value, SiteStatus::Preview->value, SiteStatus::Paused->value])
        ->when($domain, fn ($q) => $q->whereHas('domain', fn ($d) => $d->where('name', Domain::normalize($domain))))->get();
    foreach ($sites as $site) {
        $builder->buildAll($site);
        $this->line("rebuilt {$site->domain->name}");
    }
})->purpose('Re-render static pages (all sites, or one domain)');

Schedule::command('content:generate')->hourlyAt(5)->withoutOverlapping();
Schedule::command('content:publish')->cron('20 9-21/3 * * *')->withoutOverlapping(); // spread over the day
Schedule::command('pages:release')->hourlyAt(35)->withoutOverlapping();
Schedule::command('stats:search-console --index')->dailyAt('05:30')->withoutOverlapping();
Schedule::command('stats:search-console --keywords')->weeklyOn(1, '06:30')->withoutOverlapping();
Schedule::command('stats:analytics')->dailyAt('06:00');
Schedule::command('content:health')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('domains:activate')->everyTenMinutes()->withoutOverlapping();
Schedule::command('stats:crawlers')->everyTenMinutes()->withoutOverlapping();
// Crawler visit details are kept 30 days (the daily counts stay).
Schedule::call(fn () => CrawlerVisit::where('visited_at', '<', now()->subDays(30))->delete())->daily();
Schedule::command('alerts:check')->dailyAt('08:00');
Schedule::command('model:prune', ['--model' => [ArticleTask::class]])->dailyAt('04:00');

Artisan::command('ai:errors {purpose? : 例如 image、article_generate} {--n=10}', function (?string $purpose = null) {
    $rows = AiUsageLog::where('success', false)->when($purpose, fn ($q) => $q->where('purpose', $purpose))
        ->latest('id')->limit((int) $this->option('n'))->get();
    if ($rows->isEmpty()) {
        $this->info('没有失败记录');

        return;
    }
    $names = AiProvider::pluck('name', 'id');
    $this->table(['时间', '接口', '用途', '错误'], $rows->map(fn ($r) => [$r->created_at, $names[$r->ai_provider_id] ?? $r->ai_provider_id, $r->purpose, mb_substr((string) $r->error, 0, 300)])->all());
})->purpose('Show the latest failed AI calls with their error');

Artisan::command('sites:timing {domain? : 站点域名，留空看最近一次生成} {--top=15}', function (?string $domain = null) {
    $task = GenerationTask::query()
        ->when($domain, fn ($q) => $q->whereHas('site.domain', fn ($d) => $d->where('name', $domain)))
        ->latest('id')->first();
    if (! $task || empty($task->log)) {
        $this->error('没有找到生成记录');

        return;
    }
    $log = array_values((array) $task->log);
    $rows = [];
    foreach ($log as $i => $line) {
        $next = $log[$i + 1]['at'] ?? $task->updated_at?->toDateTimeString();
        $rows[] = ['seconds' => max(0, strtotime((string) $next) - strtotime((string) $line['at'])), 'at' => $line['at'], 'step' => mb_substr((string) $line['step'], 0, 90)];
    }
    $running = in_array((string) ($task->status->value ?? $task->status), ['queued', 'running'], true);
    if ($running) {
        $last = count($rows) - 1;
        $rows[$last]['seconds'] = max(0, time() - strtotime((string) $log[$last]['at']));
        $rows[$last]['step'] .= '（进行中）';
    }
    $total = ($running ? time() : strtotime((string) end($log)['at'])) - strtotime((string) $log[0]['at']);
    $this->info("任务 #{$task->id}（{$task->type}）".($running ? '还在进行，已用 ' : '共 ').round($total / 60, 1).' 分钟，最耗时的步骤：');
    $this->table(['秒', '开始', '步骤'], collect($rows)->sortByDesc('seconds')->take((int) $this->option('top'))->map(fn ($r) => [$r['seconds'], $r['at'], $r['step']])->all());
})->purpose('Show how long each step of a site generation took');

Artisan::command('sites:redraw-art {domain : 站点域名，all 表示全部站点}', function (string $domain) {
    $sites = Site::query()
        ->when($domain !== 'all', fn ($q) => $q->whereHas('domain', fn ($d) => $d->where('name', $domain)))->get();
    foreach ($sites as $site) {
        // A new art seed: the redraw gets a different art direction from the last one.
        $site->forceFill(['ai_images' => ['_seed' => (int) ($site->ai_images['_seed'] ?? 0) + 1]])->save();
        GenerateSiteArtJob::dispatch($site);
        $this->line("{$site->domain?->name}：已清除旧的 AI 配图，后台重新生成");
    }
    $this->info($sites->isEmpty() ? '没有找到这个站点' : '完成，画好后页面自动更新');
})->purpose('Drop a site\'s AI pictures and draw them again with the current art direction');

Artisan::command('sites:look {domain}', function (string $domain) {
    $site = Site::whereHas('domain', fn ($d) => $d->where('name', $domain))->first();
    if (! $site) {
        $this->error('没有这个站点');

        return;
    }
    $d = (array) $site->design_config;
    $this->line(json_encode(['colors' => $d['colors'] ?? null, 'look' => $d['look'] ?? null, 'style' => $d['style'] ?? null, 'navigation' => $d['navigation'] ?? null, 'variants' => $d['variants'] ?? null, 'fonts' => $d['fonts'] ?? null, 'custom_css' => mb_substr((string) $site->custom_css, 0, 3000)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
})->purpose('Print a site\'s design picks (colours, frame, skin, variants) for debugging');
