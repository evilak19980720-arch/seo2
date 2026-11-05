<?php

namespace Tests\Feature;

use App\Filament\Resources\CrawlerVisits\CrawlerVisitResource;
use App\Filament\Resources\CrawlerVisits\Pages\ListCrawlerVisits;
use App\Filament\Resources\Sites\Pages\EditSite;
use App\Filament\Resources\Sites\Pages\ListSites;
use App\Filament\Widgets\CrawlerStats;
use App\Models\CrawlerVisit;
use App\Models\User;
use App\Services\Stats\CrawlerLogParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Admin changes of 2026-11-05: crawl details, two index checks, no stray site buttons, menu names. */
class AdminCrawlerVisitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_crawler_counts_open_the_visits_behind_them(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $site = $this->makeSite(['domain' => 'crawl.com.br']);
        $log = tempnam(sys_get_temp_dir(), 'log');
        file_put_contents($log, implode("\n", [
            'crawl.com.br 66.249.66.1 [05/Nov/2026:10:00:00 +0000] "GET /jogos/ HTTP/1.1" 200 5120 "Mozilla/5.0 (compatible; Googlebot/2.1)"',
            'www.crawl.com.br 1.2.3.4 [05/Nov/2026:10:01:00 +0000] "GET /x HTTP/1.1" 404 10 "Googlebot/2.1"',
            'crawl.com.br 157.55.39.1 [05/Nov/2026:10:02:00 +0000] "GET /blog/ HTTP/1.1" 200 900 "bingbot/2.0"',
            'crawl.com.br 9.9.9.9 [05/Nov/2026:10:03:00 +0000] "GET / HTTP/1.1" 200 900 "Mozilla/5.0 Chrome"',
        ])."\n");
        $parser = new class extends CrawlerLogParser
        {
            public function verified(string $ip, array $suffixes): bool
            {
                return $ip !== '1.2.3.4';
            }
        };
        $parser->parse($log);

        $this->assertSame(3, CrawlerVisit::count(), 'every crawler request, real or fake, but no human visit');
        $fake = CrawlerVisit::where('ip', '1.2.3.4')->sole();
        $this->assertSame([false, 'GET', '/x', 404], [$fake->verified, $fake->method, $fake->path, $fake->status]);

        Livewire::test(ListCrawlerVisits::class, ['tableFilters' => ['bot' => ['value' => 'googlebot']]])
            ->assertCanSeeTableRecords(CrawlerVisit::where('bot', 'googlebot')->get())
            ->assertCanNotSeeTableRecords(CrawlerVisit::where('bot', 'bingbot')->get());
        $this->assertStringContainsString('filters[bot][value]=googlebot', urldecode(CrawlerVisitResource::urlFor('googlebot', $site->id, 7)));
        Livewire::test(CrawlerStats::class)->assertSee('点击看访问详情');
        $this->get(CrawlerVisitResource::urlFor('googlebot'))->assertOk()->assertSee('/jogos/');
    }

    public function test_site_list_and_menu(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $site = $this->makeSite(['domain' => 'list.com.br', 'status' => 'live']);

        Livewire::test(ListSites::class)
            ->assertTableActionDoesNotExist('rebuild')->assertTableActionDoesNotExist('generate')
            ->assertTableActionExists('googleIndex')->assertTableActionExists('bingIndex');
        Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
            ->assertActionExists('rebuild')->assertActionVisible('rebuild')->assertActionExists('generate');

        $menu = $this->get('https://admin.test/admin')->assertOk()->getContent();
        foreach (['游戏素材', '游戏列表', '厂商列表', '域名账户', '系统提醒'] as $name) {
            $this->assertStringContainsString($name, $menu);
        }
        $this->assertStringNotContainsString('>游戏库<', $menu);
        // 系统用户 is the last entry of the menu.
        preg_match_all('#<span[^>]*class="[^"]*fi-sidebar-item-label[^"]*"[^>]*>\s*([^<]+?)\s*</span>#', $menu, $items);
        $this->assertSame('系统用户', end($items[1]));
    }
}
