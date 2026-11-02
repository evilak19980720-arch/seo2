<?php

namespace Tests\Feature;

use App\Jobs\GenerateSiteArtJob;
use App\Models\AiProvider;
use App\Models\GenerationTask;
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

            return Http::response(['data' => [['b64_json' => base64_encode(self::png())]]]);
        }]);
        $this->fakeAi();
        AiProvider::query()->update(['image_model' => 'gpt-image-1']);
        $site = $this->makeSite(['domain' => 'art-'.uniqid().'.com.br', 'site_type' => 'game'], $brand + ['media' => []]);
        app(SiteGenerator::class)->generatePages($site);
        app(StaticSiteBuilder::class)->buildAll($site->fresh());

        return $site->fresh(['domain', 'brandProfile']);
    }

    public function test_only_the_home_first_screen_gets_an_ai_picture(): void
    {
        $site = $this->site();
        $art = app(SiteArt::class);
        $slots = $art->context($site)->pictureSlots();
        $this->assertSame('home', explode(':', $slots[0])[1], 'home comes first');
        $this->assertGreaterThan(1, count($slots));
        $this->assertSame([$slots[0]], $art->missing($site), 'no inner page, game or cover is drawn');

        $task = GenerationTask::create(['site_id' => $site->id, 'type' => 'full', 'status' => 'succeeded']);
        GenerateSiteArtJob::dispatchSync($site, $task);

        $site->refresh();
        $this->assertSame([$slots[0]], array_keys($site->ai_images));
        $this->assertCount(1, $this->prompts);
        $this->assertStringContainsString('no text', $this->prompts[0]);
        $this->assertTrue(Media::exists($site->ai_images[$slots[0]]['path']));
        $home = file_get_contents(StaticSiteBuilder::dirFor($site).'/index.html');
        $this->assertMatchesRegularExpression('#<img[^>]+src="[^"]*/media/[^"]+"#', $home, 'the home hero shows its picture');
        $this->assertMatchesRegularExpression('#<meta property="og:image" content="https://[^"]+/media/#', $home, 'and it is the share image');

        // AI pictures an older version drew for other places are no longer shown.
        $cover = collect($slots)->first(fn ($s) => str_starts_with($s, 'cover:'));
        $this->assertNotNull($cover);
        $site->forceFill(['ai_images' => $site->ai_images + [$cover => ['path' => 'art/old-cover.png', 'alt' => 'x']]])->save();
        [$block, $type] = explode(':', $cover);
        $this->assertNotSame('art/old-cover.png', $art->context($site->fresh(['domain', 'brandProfile']))->slotPicture($block, $type)['path'] ?? null);

        // Regeneration keeps the picture: nothing is drawn again.
        $this->assertSame([], $art->missing($site->fresh()));
        GenerateSiteArtJob::dispatchSync($site->fresh());
        $this->assertCount(1, $this->prompts);
    }

    public function test_a_brand_picture_takes_the_home_screen_and_nothing_is_drawn(): void
    {
        Media::put('brand/a.png', self::png());
        $site = $this->site(['media' => [['type' => 'image', 'path' => 'brand/a.png', 'alt' => 'A']]]);
        $art = app(SiteArt::class);
        $ctx = $art->context($site);
        [$block, $type] = explode(':', $ctx->pictureSlots()[0]);

        $this->assertSame([], $art->missing($site));
        $this->assertSame('brand/a.png', $ctx->slotPicture($block, $type)['path']);
        $this->assertSame(0, $art->draw($site));

        Settings::set('ai_images_per_site', 0);
        $this->assertSame([], $art->missing($this->site()), 'switched off');
    }

    public function test_nothing_is_queued_without_an_image_model(): void
    {
        $this->fakeAi();
        $site = $this->makeSite(['domain' => 'noart-'.uniqid().'.com.br']);

        $this->assertFalse(app(SiteArt::class)->canDraw());
        $this->assertNull($site->ai_images);
    }
}
