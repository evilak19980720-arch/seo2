<?php

namespace Tests\Feature;

use App\Enums\ArticleStatus;
use App\Enums\ArticleTaskStatus;
use App\Enums\SiteStatus;
use App\Jobs\GenerateArticleJob;
use App\Models\Article;
use App\Models\ArticleTask;
use App\Models\User;
use App\Services\Content\ArticlePipeline;
use App\Services\Content\PublishScheduler;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Sites\SiteGenerator;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ArticlePipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function liveSite(bool $staged = false)
    {
        // These tests are about the pipeline; the spacing of a new site's first weeks has its own test.
        Settings::set('staged_weeks', $staged ? 6 : 0);
        $site = $this->makeSite(['domain' => 'galaxy.com.br', 'status' => SiteStatus::Live, 'launched_at' => now()]);
        app(SiteGenerator::class)->generatePages($site);
        app(StaticSiteBuilder::class)->buildAll($site->fresh());
        $site->keywords()->create(['keyword' => 'como jogar galaxy run', 'source' => 'gsc', 'impressions' => 50]);
        $site->keywords()->create(['keyword' => 'galaxy run dicas', 'source' => 'ai']);

        return $site->fresh(['domain', 'brandProfile']);
    }

    public function test_article_passes_guardrails_then_publishes_incrementally(): void
    {
        $this->fakeAi();
        $site = $this->liveSite();

        $article = app(ArticlePipeline::class)->generateNext($site);

        $this->assertSame(ArticleStatus::Queued, $article->status, (string) $article->block_reason);
        $this->assertSame('como jogar galaxy run', $article->keyword->keyword, 'Search Console keywords go first');
        $this->assertNotNull($article->prompt_id);
        $this->assertSame('written', $article->keyword->fresh()->status->value);

        $published = app(PublishScheduler::class)->publishNext($site);
        $this->assertSame($article->id, $published->id);

        $dir = StaticSiteBuilder::dirFor($site);
        $html = file_get_contents("{$dir}/blog/como-jogar-galaxy-run/index.html");
        $this->assertStringContainsString('"@type":"Article"', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://galaxy.com.br/blog/como-jogar-galaxy-run/">', $html);
        $this->assertStringContainsString('/blog/como-jogar-galaxy-run/', file_get_contents("{$dir}/blog/index.html"));
        $this->assertStringContainsString('/blog/como-jogar-galaxy-run/', file_get_contents("{$dir}/index.html"), 'home "latest articles" is rebuilt');
        $this->assertStringContainsString('<loc>https://galaxy.com.br/blog/como-jogar-galaxy-run/</loc>', file_get_contents("{$dir}/sitemap.xml"));
        $this->assertStringContainsString('como-jogar-galaxy-run', file_get_contents("{$dir}/feed.xml"));
    }

    public function test_article_queue_shows_each_step_and_the_result(): void
    {
        $this->fakeAi();
        $site = $this->liveSite();
        $seen = [];
        ArticleTask::updating(function ($task) use (&$seen) {
            if ($task->isDirty('status')) {
                $seen[] = $task->status->value;
            }
        });

        GenerateArticleJob::dispatchSync($site);

        $task = ArticleTask::sole();
        $this->assertSame(['generating', 'polishing', 'checking', 'done'], $seen);
        $this->assertSame('como jogar galaxy run', $task->keyword);
        $this->assertNotNull($task->article_id);
        $this->assertNotNull($task->finished_at);
        // Published at once: the blog list, home and sitemap show it.
        $article = Article::find($task->article_id);
        $this->assertSame(ArticleStatus::Published, $article->status);
        $this->assertStringContainsString('已发布', $task->note);
        $this->assertStringContainsString('/'.$article->path().'/', file_get_contents(StaticSiteBuilder::dirFor($site).'/blog/index.html'));
        $this->assertStringContainsString($article->path(), file_get_contents(StaticSiteBuilder::dirFor($site).'/sitemap.xml'));

        // Nothing left to write: the next run is shown as skipped, with the reason.
        $site->keywords()->update(['status' => 'written']);
        GenerateArticleJob::dispatchSync($site);
        $this->assertSame(ArticleTaskStatus::Skipped, ArticleTask::latest('id')->first()->status);

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->get('https://admin.test/admin/article-tasks')->assertOk()->assertSee('文章队列')->assertSee('已完成');
    }

    public function test_publishing_notifies_bing_and_google(): void
    {
        Settings::setMany(['indexnow_key' => 'abc123', 'bing_api_key' => 'bing-key']);
        Http::fake(['api.indexnow.org/*' => Http::response('', 202), 'ssl.bing.com/*' => Http::response(['d' => null])]);
        $site = $this->liveSite();
        $article = Article::create(['site_id' => $site->id, 'title' => 'Dicas', 'slug' => 'dicas', 'type' => 'guide', 'body' => '<p>Texto.</p>', 'status' => 'queued']);

        $log = app(PublishScheduler::class)->publish($article);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'indexnow') && in_array('https://galaxy.com.br/blog/dicas/', $r['urlList'], true) && ! collect($r['urlList'])->contains(fn ($u) => str_ends_with($u, '.xml')));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'SubmitUrlBatch') && in_array('https://galaxy.com.br/blog/dicas/', $r['urlList'], true));
        $this->assertStringContainsString('IndexNow', implode(' ', $log));
    }

    public function test_weekly_cap_by_site_age(): void
    {
        $site = $this->liveSite();
        $scheduler = app(PublishScheduler::class);
        $this->assertSame(3, $scheduler->weeklyCap($site));

        foreach (range(1, 4) as $i) {
            Article::create(['site_id' => $site->id, 'title' => "A{$i}", 'slug' => "a{$i}", 'type' => 'guide', 'body' => '<p>x</p>', 'status' => $i <= 3 ? 'published' : 'queued', 'published_at' => $i <= 3 ? now()->subDay() : null]);
        }
        $this->assertNull($scheduler->publishNext($site), 'cap of 3/week reached');

        $site->update(['launched_at' => now()->subMonths(4)]);
        $this->assertSame(5, $scheduler->weeklyCap($site->fresh()));
        $this->assertNotNull($scheduler->publishNext($site->fresh()));
    }

    public function test_a_new_site_spaces_its_articles_over_the_first_weeks(): void
    {
        $this->fakeAi();
        $site = $this->liveSite(staged: true);
        $scheduler = app(PublishScheduler::class);

        GenerateArticleJob::dispatchSync($site);
        $task = ArticleTask::sole();
        $this->assertSame(ArticleStatus::Queued, Article::find($task->article_id)->status, 'not published on launch day');
        $this->assertStringContainsString('新站分批发布', $task->note);
        $this->assertNull($scheduler->publishNext($site->fresh()));

        $slot = $scheduler->nextSlot($site->fresh());
        $this->assertNotNull($slot);
        $this->assertTrue($slot->between(now()->addHours(30), now()->addHours(80)), 'about 168/3 hours apart, with some jitter');
        $this->travelTo($slot->copy()->addMinute());
        $this->assertNotNull($scheduler->publishNext($site->fresh()), 'goes out once its slot has come');
    }

    public function test_only_duplication_blocks_an_article(): void
    {
        // Wrong language, AI-sounding text and unsupported claims all pass: only duplicates are stopped.
        $english = str_repeat('<p>As an AI, this is the best racing game and you will love it because the controls are simple.</p>', 40);
        $this->fakeAi(['article' => ['title' => 'Guide', 'html' => $english], 'polished' => $english, 'factcheck' => ['supported' => false, 'unsupported_claims' => ['x']]]);
        $article = app(ArticlePipeline::class)->generateNext($this->liveSite());

        $this->assertSame(ArticleStatus::Queued, $article->status, (string) $article->block_reason);
    }

    public function test_near_duplicate_is_blocked(): void
    {
        $this->fakeAi();
        $site = $this->liveSite();
        $first = app(ArticlePipeline::class)->generateNext($site);
        $this->assertSame(ArticleStatus::Queued, $first->status);

        $second = app(ArticlePipeline::class)->generateNext($site);
        $this->assertSame(ArticleStatus::Blocked, $second->status);
        $this->assertStringContainsString('相似度', $second->block_reason);
    }

    public function test_low_completeness_disables_auto_articles(): void
    {
        $site = $this->liveSite();
        $site->brandProfile->update(['description' => 'curto', 'media' => [], 'faq' => [], 'specs' => []]);

        $this->assertSame('品牌资料完整度不足', app(ArticlePipeline::class)->ineligibleReason($site->fresh('brandProfile')));
    }

    public function test_deleted_article_returns_410(): void
    {
        $this->fakeAi();
        $site = $this->liveSite();
        app(ArticlePipeline::class)->generateNext($site);
        $article = app(PublishScheduler::class)->publishNext($site);

        $article->update(['status' => ArticleStatus::Deleted]);
        app(PublishScheduler::class)->afterChange($article);

        $this->get('https://galaxy.com.br/blog/como-jogar-galaxy-run/')->assertStatus(410);
        $this->get('https://galaxy.com.br/blog/nao-existe/')->assertStatus(404);
    }
}
