<?php

namespace Tests\Feature;

use App\Models\GenerationTask;
use App\Services\Content\PublishScheduler;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Sites\SiteGenerator;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StagedReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_site_opens_with_its_core_pages_and_releases_the_rest_over_weeks(): void
    {
        Settings::set('staged_weeks', 6);
        $this->fakeAi();
        $site = $this->makeSite(['domain' => 'staged.com.br']);
        app(SiteGenerator::class)->run(GenerationTask::create(['site_id' => $site->id, 'type' => 'full']));
        $site->refresh();
        $dir = StaticSiteBuilder::dirFor($site);

        $pages = $site->pages()->get()->keyBy('type');
        foreach (['home', 'contact'] as $core) {
            $this->assertNull($pages[$core]->publish_at, "{$core} goes out on day one");
        }
        foreach ((array) ($site->design_config['menu'] ?? []) as $type) {
            if (isset($pages[$type])) {
                $this->assertNull($pages[$type]->publish_at, "menu page {$type} goes out on day one");
            }
        }
        $later = $pages->filter(fn ($p) => $p->publish_at !== null);
        $this->assertNotEmpty($later, 'some secondary pages wait');
        foreach ($later as $page) {
            $this->assertTrue($page->publish_at->between(now()->addDays(2), now()->addWeeks(6)->addDay()));
            $this->assertFileDoesNotExist("{$dir}/{$page->slug}/index.html");
            $this->assertStringNotContainsString("/{$page->slug}/", file_get_contents("{$dir}/sitemap.xml"));
        }

        // When a page's day comes, the hourly release run builds it and lists it.
        $first = $later->sortBy('publish_at')->first();
        $this->travelTo($first->publish_at->copy()->addMinute());
        $released = app(PublishScheduler::class)->releasePages($site->fresh());
        $this->assertContains($site->url($first->slug), $released);
        $this->assertFileExists("{$dir}/{$first->slug}/index.html");
        $this->assertStringContainsString("/{$first->slug}/", file_get_contents("{$dir}/sitemap.xml"));
        $this->assertSame([], app(PublishScheduler::class)->releasePages($site->fresh()), 'released once');

    }

    public function test_last_modified_dates_move_only_when_the_copy_changes(): void
    {
        $site = $this->makeSite();
        $page = $site->pages()->create(['type' => 'about', 'slug' => 'sobre', 'title' => 'Sobre', 'content' => ['a' => 1]]);
        $first = $page->modifiedAt();
        $this->assertNotNull($first);

        $this->travel(3)->days();
        $page->update(['title' => 'Sobre', 'content' => ['a' => 1], 'noindex' => true]);
        $this->assertEquals($first, $page->fresh()->modifiedAt(), 'a save with the same copy is not a change');

        $page->update(['content' => ['a' => 2]]);
        $this->assertTrue($page->fresh()->modifiedAt()->gt($first));
    }
}
