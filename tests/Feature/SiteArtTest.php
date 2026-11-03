<?php

namespace Tests\Feature;

use App\Jobs\GenerateSiteArtJob;
use App\Models\AiProvider;
use App\Models\GenerationTask;
use App\Models\LibraryGame;
use App\Services\Ai\AiManager;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Sites\SiteArt;
use App\Services\Sites\SiteGenerator;
use App\Support\Media;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SiteArtTest extends TestCase
{
    use RefreshDatabase;

    private array $sizes = [];

    private array $prompts = [];

    private static function png(): string
    {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, random_int(0, 255), 90, 200));
        ob_start();
        imagepng($img);

        return ob_get_clean();
    }

    private function site(array $brand = [])
    {
        Http::fake(['ai.test/v1/images/*' => function (Request $r) {
            $this->prompts[] = $r['prompt'];
            $this->sizes[] = $r['size'] ?? null;

            return Http::response(['data' => [['b64_json' => base64_encode(self::png())]]]);
        }]);
        $this->fakeAi();
        AiProvider::query()->update(['image_model' => 'gpt-image-1']);
        $site = $this->makeSite(['domain' => 'art-'.uniqid().'.com.br', 'site_type' => 'game'], $brand + ['media' => []]);
        app(SiteGenerator::class)->generatePages($site);
        app(StaticSiteBuilder::class)->buildAll($site->fresh());

        return $site->fresh(['domain', 'brandProfile']);
    }

    public function test_home_screen_and_column_covers_get_ai_pictures_in_one_style(): void
    {
        $site = $this->site();
        $art = app(SiteArt::class);
        $slots = $art->context($site)->pictureSlots();
        $this->assertSame('home', explode(':', $slots[0])[1], 'home comes first');
        $this->assertNotEmpty(array_filter($slots, fn ($s) => str_starts_with($s, 'cover:')), 'main columns have covers');
        $this->assertNotContains('cover:privacy', $slots, 'legal pages stay plain');
        $missing = $art->missing($site);
        $ctx = $art->context($site);
        $menu = $ctx->menuTypes();
        $this->assertNotEmpty($menu);
        $this->assertSame('hero:home', $missing[0]);
        foreach (array_slice($missing, 1) as $slot) {
            $this->assertContains(explode(':', $slot)[1], $menu, 'only header menu columns get AI pictures');
        }
        $this->assertLessThan(count($slots), count($missing), 'pages outside the menu get none');

        $task = GenerationTask::create(['site_id' => $site->id, 'type' => 'full', 'status' => 'succeeded']);
        GenerateSiteArtJob::dispatchSync($site, $task);

        $site->refresh();
        $this->assertSame($missing, array_keys($site->ai_images));
        $this->assertCount(count($missing), $this->prompts);
        $style = strstr($this->prompts[0], '.', true);
        foreach ($this->prompts as $prompt) {
            $this->assertStringStartsWith($style, $prompt, 'every picture shares the art direction');
            $this->assertStringContainsString('no other text', $prompt);
            $this->assertStringContainsString('never cartoon', $prompt, 'people are realistic');
            $this->assertStringContainsString('realistic, photographic adult', $prompt);
            $this->assertStringContainsString('"'.$site->product_name.'" as a big, bold title', $prompt, 'the site name is drawn in');
            if ($site->domain) {
                $this->assertStringContainsString('"'.$site->domain->name.'" in smaller', $prompt, 'the domain sits below it');
            }
            $this->assertStringContainsString('fills the ENTIRE canvas', $prompt, 'no half-empty pictures');
            $this->assertStringNotContainsString('empty space on one side', $prompt);
        }
        $this->assertTrue(Media::exists($site->ai_images[$slots[0]]['path']));
        $home = file_get_contents(StaticSiteBuilder::dirFor($site).'/index.html');
        $this->assertMatchesRegularExpression('#<img[^>]+src="[^"]*/media/[^"]+"#', $home, 'the home hero shows its picture');
        $this->assertMatchesRegularExpression('#<meta property="og:image" content="https://[^"]+/media/#', $home, 'and it is the share image');
        $cover = collect($missing)->first(fn ($s) => str_starts_with($s, 'cover:'));
        $page = $site->pages()->where('type', explode(':', $cover)[1])->sole();
        $this->assertMatchesRegularExpression('#<div class="container page-cover"><picture>.*?<img[^>]+fetchpriority="high"#s', file_get_contents(StaticSiteBuilder::dirFor($site).'/'.trim($page->slug, '/').'/index.html'));

        // Regeneration keeps the pictures: nothing is drawn again.
        $this->assertSame([], $art->missing($site));
        // A picture drawn under an older art direction is drawn again.
        $old = $site->ai_images;
        $old[$missing[0]]['v'] = SiteArt::VERSION - 1;
        $site->forceFill(['ai_images' => $old])->save();
        $this->assertSame([$missing[0]], $art->missing($site->fresh()));
        $old[$missing[0]]['v'] = SiteArt::VERSION;
        $site->forceFill(['ai_images' => $old])->save();
        GenerateSiteArtJob::dispatchSync($site);
        $this->assertCount(count($missing), $this->prompts);
    }

    public function test_pictures_follow_the_look_of_the_reference_sites_own_banners(): void
    {
        $looked = [];
        Http::fake(['ai.test/v1/chat/*' => function (Request $r) use (&$looked) {
            $content = collect($r['messages'])->last()['content'];
            if (! is_array($content) || ! str_contains(json_encode($content), 'banners and promotion pictures')) {
                return null;
            }
            $looked[] = collect($content)->where('type', 'image_url')->count();

            return Http::response(['choices' => [['message' => ['content' => json_encode(['look' => 'moody teal studio photography of smiling croupiers, glossy chips floating, heavy film grain and warm rim light', 'briefs' => []])]]]]);
        }]);
        $site = $this->site();
        $wide = function (int $w, int $h) {
            $img = imagecreatetruecolor($w, $h);
            imagefill($img, 0, 0, imagecolorallocate($img, 20, 160, 150));
            self::paintPhoto($img, 3);
            ob_start();
            imagepng($img);

            return ob_get_clean();
        };
        $game = 'Fortune Tiger';
        LibraryGame::create(['key' => LibraryGame::keyFor('Gates of Olympus'), 'title' => 'Gates of Olympus', 'provider' => 'Pragmatic Play', 'data' => []]);
        $rows = [['promo', 'Bônus de boas-vindas', 1200, 400], ['tile', $game, 300, 300], ['wide-game', 'Mais jogos', 900, 500], ['named', $game, 900, 500], ['library', 'Gates of Olympus', 1000, 500]];
        foreach ($rows as [$key, $name, $w, $h]) {
            $path = "brand/ref-{$site->id}/".($key === 'wide-game' ? 'games/' : '')."{$key}.png";
            Media::put($path, $wide($w, $h));
            $site->referenceItems()->create(['kind' => 'card', 'name' => $name, 'image_url' => "https://ref.test/{$key}.png", 'image_hash' => md5($key), 'image_path' => $path, 'width' => $w, 'height' => $h]);
        }
        $site->entries()->create(['collection' => 'game', 'slug' => 'fortune-tiger', 'title' => $game]);
        $art = app(SiteArt::class);

        $this->assertCount(1, $art->samples($site->fresh(), $art->context($site->fresh())), 'only the promotion banner: no game tiles, game folders or pictures named after a game');
        $art->draw($site->fresh());

        $this->assertSame([1], $looked, 'one call reads the banner\'s look');
        $this->assertNotEmpty($this->prompts);
        foreach ($this->prompts as $prompt) {
            $this->assertStringContainsString('moody teal studio photography', $prompt);
            $this->assertStringNotContainsString('Subject world', $prompt, 'the stock style gives way to the reference look');
        }
    }

    public function test_each_site_and_each_redraw_gets_its_own_art_direction(): void
    {
        $this->fakeAi();
        $art = app(SiteArt::class);
        $directions = collect(range(1, 12))->map(function ($i) use ($art) {
            $site = $this->makeSite(['domain' => "look{$i}.com.br", 'site_type' => 'game']);

            return $art->style($site, $art->context($site));
        });
        $this->assertGreaterThanOrEqual(10, $directions->unique()->count(), 'sites of the network do not share one look');

        $site = $this->makeSite(['domain' => 'redraw-look.com.br', 'site_type' => 'game']);
        $before = collect(['medium', 'composition', 'setting', 'lighting', 'lettering'])->map(fn ($a) => $a === 'medium' ? $art->style($site, $art->context($site)) : $art->pick($site, $a));
        $this->artisan('sites:redraw-art', ['domain' => 'redraw-look.com.br'])->assertSuccessful();
        $site->refresh();
        $this->assertSame(1, $site->ai_images['_seed']);
        $after = collect(['medium', 'composition', 'setting', 'lighting', 'lettering'])->map(fn ($a) => $a === 'medium' ? $art->style($site, $art->context($site)) : $art->pick($site, $a));
        $this->assertNotEquals($before->all(), $after->all(), 'a redraw picks a new direction');
    }

    public function test_pictures_are_drawn_and_cut_in_the_shape_of_their_place(): void
    {
        $site = $this->site();
        $art = app(SiteArt::class);
        $ctx = $art->context($site);
        $this->assertSame(21 / 8, $ctx->slotRatio('cover:games'));
        $ratio = $ctx->slotRatio('hero:home');
        $this->assertContains(round($ratio, 3), array_map(fn ($r) => round($r, 3), [4 / 3, 21 / 9, 16 / 9, 16 / 10, 1.0]));

        $art->draw($site);
        $this->assertContains('1536x1024', $this->sizes, 'gpt-image gets one of its own sizes');
        foreach ($site->fresh()->ai_images as $slot => $picture) {
            $info = getimagesizefromstring(Media::get($picture['path']));
            $this->assertEqualsWithDelta($ctx->slotRatio($slot), $info[0] / $info[1], 0.05, "{$slot} is cut to its place");
        }
        $this->assertStringContainsString('21:8 ultra-wide landscape', collect($this->prompts)->last());

        $this->assertSame('1792x1024', AiManager::sizeFor('dall-e-3', 21 / 9));
        $this->assertSame('1024x1024', AiManager::sizeFor('gpt-image-1', 1.0));
        $this->assertSame('2048x768', AiManager::sizeFor('flux-1', 21 / 8));
        $this->assertSame('1536x2048', AiManager::sizeFor('seedream', 3 / 4));
    }

    public function test_ai_pictures_come_before_real_ones_and_a_failed_slot_shows_a_real_one(): void
    {
        Settings::set('ai_images_per_site', 1);
        Media::put('brand/a.png', self::png());
        Media::put('brand/b.png', self::png());
        $site = $this->site(['media' => [['type' => 'image', 'path' => 'brand/a.png', 'alt' => 'A'], ['type' => 'image', 'path' => 'brand/b.png', 'alt' => 'B']]]);
        $art = app(SiteArt::class);
        $slots = $art->context($site)->pictureSlots();
        $this->assertSame([$slots[0]], $art->missing($site), 'the limit holds');

        $art->draw($site);
        $ctx = $art->context($site->fresh(['domain', 'brandProfile']));
        [$block, $type] = explode(':', $slots[0]);
        $this->assertStringStartsWith('art/', $ctx->slotPicture($block, $type)['path'], 'the AI picture wins over the real one');
        [$block, $type] = explode(':', $slots[1]);
        $this->assertSame('brand/b.png', $ctx->slotPicture($block, $type)['path'], 'a slot without an AI picture keeps its real one');

        Settings::set('ai_images_per_site', 0);
        $this->assertSame([], $art->missing($this->site()), 'switched off');
    }

    public function test_a_failed_drawing_leaves_the_reference_pictures(): void
    {
        $site = $this->site();
        AiProvider::query()->update(['image_model' => null]);
        $made = app(SiteArt::class)->draw($site);
        $this->assertSame(0, $made);
        $this->assertEmpty((array) $site->fresh()->ai_images);
    }

    public function test_nothing_is_queued_without_an_image_model(): void
    {
        $this->fakeAi();
        $site = $this->makeSite(['domain' => 'noart-'.uniqid().'.com.br']);

        $this->assertFalse(app(SiteArt::class)->canDraw());
        $this->assertNull($site->ai_images);
    }
}
