<?php

namespace Tests\Feature;

use App\Enums\AiPurpose;
use App\Enums\PromptType;
use App\Filament\Pages\AiRouting;
use App\Models\AiProvider;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Support\Settings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\TestCase;

class AiRoutingTest extends TestCase
{
    use RefreshDatabase;

    private AiProvider $openai;

    private AiProvider $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->openai = AiProvider::create(['name' => 'OpenAI', 'driver' => 'openai', 'base_url' => 'https://openai.test/v1', 'api_key' => 'o', 'model' => 'gpt-5', 'image_model' => 'gpt-image-1', 'supports_vision' => true, 'is_default' => true, 'is_active' => true]);
        $this->deepseek = AiProvider::create(['name' => 'DeepSeek', 'driver' => 'openai', 'base_url' => 'https://deepseek.test/v1', 'api_key' => 'd', 'model' => 'deepseek-chat', 'supports_vision' => false, 'is_active' => true]);
    }

    private function fakeChat(array $failing = []): void
    {
        Http::fake(function (Request $r) use ($failing) {
            $host = parse_url($r->url(), PHP_URL_HOST);
            if (in_array($host, $failing, true)) {
                return Http::response(['error' => 'down'], 500);
            }
            if (str_ends_with($r->url(), '/responses')) {
                return Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"from":"responses"}']]]], 'usage' => ['input_tokens' => 5, 'output_tokens' => 3]]);
            }

            return Http::response(['choices' => [['message' => ['content' => json_encode(['from' => $host, 'model' => $r['model']])]]], 'usage' => []]);
        });
    }

    private function route(array $routes): void
    {
        Settings::set('ai_routes', $routes);
    }

    public function test_each_purpose_uses_its_own_provider(): void
    {
        $this->fakeChat();
        $this->route([
            'site' => ['primary' => $this->openai->id, 'primary_model' => 'gpt-5.1'],
            'article' => ['primary' => $this->deepseek->id],
        ]);
        $ai = app(AiManager::class);

        $article = $ai->prompt(PromptType::ArticlePolish, ['brand' => 'b', 'html' => '<p>x</p>', 'keyword' => 'k'])->json();
        $site = $ai->prompt(PromptType::SiteMeta, ['brand' => 'b', 'keywords' => 'k', 'facts' => ''])->json();

        $this->assertSame(['from' => 'deepseek.test', 'model' => 'deepseek-chat'], $article);
        $this->assertSame(['from' => 'openai.test', 'model' => 'gpt-5.1'], $site, 'the model override is sent');
        $this->assertSame('gpt-5', $this->openai->fresh()->model, 'the override is not saved on the provider');
    }

    public function test_prompt_many_sends_at_once_and_failed_answers_go_the_normal_way(): void
    {
        $this->fakeChat();
        $this->route(['site' => ['primary' => $this->openai->id, 'fallback' => $this->deepseek->id]]);
        $vars = fn ($n) => ['brand' => "b{$n}", 'keywords' => 'k', 'facts' => ''];

        $answers = app(AiManager::class)->promptMany(PromptType::SiteMeta, ['a' => $vars(1), 'b' => $vars(2), 'c' => $vars(3)]);
        $this->assertSame(['a', 'b', 'c'], array_keys($answers));
        foreach ($answers as $answer) {
            $this->assertSame('openai.test', $answer->json()['from']);
            $this->assertNotNull($answer->promptId);
        }
        Http::assertSentCount(3);
    }

    public function test_prompt_many_falls_back_to_the_backup(): void
    {
        $this->fakeChat(failing: ['openai.test']);
        $this->route(['site' => ['primary' => $this->openai->id, 'fallback' => $this->deepseek->id]]);
        $vars = fn ($n) => ['brand' => "b{$n}", 'keywords' => 'k', 'facts' => ''];
        $answers = app(AiManager::class)->promptMany(PromptType::SiteMeta, [$vars(1), $vars(2)]);
        $this->assertSame(['deepseek.test', 'deepseek.test'], array_map(fn ($a) => $a->json()['from'], $answers));
    }

    public function test_backup_provider_takes_over_when_the_main_one_fails(): void
    {
        $this->fakeChat(failing: ['deepseek.test']);
        $this->route(['article' => ['primary' => $this->deepseek->id, 'fallback' => $this->openai->id, 'fallback_model' => 'gpt-5-mini']]);

        $res = app(AiManager::class)->chat([['role' => 'user', 'content' => 'hi']], 'article_generate', json: true)->json();

        $this->assertSame(['from' => 'openai.test', 'model' => 'gpt-5-mini'], $res);
        $this->assertDatabaseHas('ai_usage_logs', ['ai_provider_id' => $this->deepseek->id, 'success' => false]);
        $this->assertDatabaseHas('ai_usage_logs', ['ai_provider_id' => $this->openai->id, 'success' => true]);
    }

    public function test_screenshots_go_to_a_provider_that_can_read_them(): void
    {
        $this->fakeChat();
        $this->route(['site' => ['primary' => $this->deepseek->id]]);

        $res = app(AiManager::class)->chat([['role' => 'user', 'content' => 'hi']], 'design_config', images: ['data:image/png;base64,AA'], json: true)->json();

        $this->assertSame('openai.test', $res['from']);
    }

    public function test_nothing_assigned_uses_the_default_provider(): void
    {
        $this->fakeChat();

        $this->assertSame('openai.test', app(AiManager::class)->chat([['role' => 'user', 'content' => 'hi']], 'article_generate', json: true)->json()['from']);
    }

    public function test_codex_models_use_the_responses_api(): void
    {
        $this->fakeChat();
        $this->route(['site' => ['primary' => $this->openai->id, 'primary_model' => 'gpt-5-codex']]);

        $res = app(AiManager::class)->chat([['role' => 'system', 'content' => 'be brief'], ['role' => 'user', 'content' => 'hi']], 'site_data', json: true);

        $this->assertSame(['from' => 'responses'], $res->json());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/responses') && $r['model'] === 'gpt-5-codex'
            && $r['instructions'] === 'be brief' && $r['input'][0]['content'][0]['text'] === 'hi');
    }

    public function test_codex_batches_are_sent_together_on_the_responses_api(): void
    {
        $this->fakeChat();
        $this->route(['site' => ['primary' => $this->openai->id, 'primary_model' => 'gpt-5-codex']]);

        $answers = app(AiManager::class)->promptMany(PromptType::SiteMeta, ['a' => ['brand' => 'a', 'keywords' => 'k', 'facts' => ''], 'b' => ['brand' => 'b', 'keywords' => 'k', 'facts' => '']]);

        $this->assertSame(['from' => 'responses'], $answers['a']->json());
        $this->assertSame(['from' => 'responses'], $answers['b']->json());
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/chat/completions'));
    }

    public function test_images_use_the_image_route_and_its_backup(): void
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        $other = AiProvider::create(['name' => 'Img2', 'driver' => 'openai', 'base_url' => 'https://img2.test/v1', 'api_key' => 'x', 'model' => 'm', 'image_model' => 'flux', 'is_active' => true]);
        Http::fake([
            'openai.test/*' => Http::response(['error' => 'busy'], 500),
            'img2.test/*' => Http::response(['data' => [['b64_json' => base64_encode($png)]]]),
        ]);
        $this->route(['image' => ['primary' => $this->openai->id, 'primary_model' => 'gpt-image-1', 'fallback' => $other->id, 'fallback_model' => 'flux-2']]);

        $this->assertSame($png, app(AiManager::class)->image('a cat'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'img2.test') && $r['model'] === 'flux-2');

        // The image model is set on the assignment only.
        $this->route(['image' => ['primary' => $other->id]]);
        $this->assertNull(app(AiManager::class)->image('a cat'));
    }

    public function test_gemini_image_models_use_generate_content(): void
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        $gemini = AiProvider::create(['name' => 'Gemini', 'driver' => 'openai', 'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'api_key' => 'gk', 'model' => 'gemini-3.8-flash', 'is_active' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'here'], ['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($png)]]]]]]])]);
        $this->route(['image' => ['primary' => $gemini->id, 'primary_model' => 'gemini-3-pro-image-preview']]);

        $this->assertSame($png, app(AiManager::class)->image('a cat', null, 21 / 9));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro-image-preview:generateContent'
            && $r->hasHeader('x-goog-api-key', 'gk') && $r['generationConfig']['imageConfig']['aspectRatio'] === '21:9');

        // Style pictures go along with the prompt.
        app(AiManager::class)->image('a cat', null, 1.5, ['data:image/jpeg;base64,'.base64_encode('jpg')]);
        Http::assertSent(fn (Request $r) => ($r['contents'][0]['parts'][0]['inlineData']['mimeType'] ?? null) === 'image/jpeg'
            && str_contains($r['contents'][0]['parts'][1]['text'], 'style references'));
    }

    public function test_nanogpt_pictures_go_to_its_image_host(): void
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        $nano = AiProvider::create(['name' => 'NanoGPT', 'preset' => 'nanogpt', 'driver' => 'openai', 'base_url' => 'https://nano-gpt.com/api/v1', 'api_key' => 'nk', 'model' => 'gpt-5-mini', 'is_active' => true]);
        Http::fake(['api.nano-gpt.com/*' => Http::response(['data' => [['b64_json' => base64_encode($png)]]])]);
        $this->route(['image' => ['primary' => $nano->id, 'primary_model' => 'hidream']]);

        $this->assertSame($png, app(AiManager::class)->image('a cat'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.nano-gpt.com/v1/images/generations' && $r['model'] === 'hidream' && $r->hasHeader('Authorization', 'Bearer nk'));
    }

    public function test_routing_page_saves_the_assignment(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->get('https://admin.test/admin/ai-routing')->assertOk()->assertSee('网站生成')->assertSee('查重向量');

        Livewire::test(AiRouting::class)
            ->set('data.routes.article.primary', (string) $this->deepseek->id)
            ->set('data.routes.site.primary', (string) $this->openai->id)
            ->set('data.routes.site.primary_model', ' gpt-5-codex ')
            ->call('save');

        $routes = Settings::get('ai_routes');
        $this->assertSame($this->deepseek->id, $routes['article']['primary']);
        $this->assertSame('gpt-5-codex', $routes['site']['primary_model']);
        $this->assertNull($routes['image']['primary']);
    }

    public function test_picking_a_provider_offers_its_models_for_the_purpose(): void
    {
        Http::fake([
            'openai.test/v1/models' => Http::response(['data' => [['id' => 'gpt-5'], ['id' => 'gpt-5-mini'], ['id' => 'gpt-image-1-mini'], ['id' => 'text-embedding-3-small'], ['id' => 'whisper-1'], ['id' => 'dall-e-3']]]),
            'deepseek.test/v1/models' => Http::response('nope', 500),
        ]);
        $this->openai->update(['preset' => 'openai']);
        $this->deepseek->update(['preset' => 'deepseek']);
        $ai = app(AiManager::class);

        $this->assertSame(['gpt-5', 'gpt-5-mini'], $ai->models($this->openai, AiPurpose::Site), 'the preset order first, only what the key really has');
        $this->assertSame(['gpt-image-1-mini', 'dall-e-3'], $ai->models($this->openai, AiPurpose::Image));
        $this->assertSame(['text-embedding-3-small'], $ai->models($this->openai, AiPurpose::Embedding));
        $this->assertSame(['deepseek-chat', 'deepseek-reasoner'], $ai->models($this->deepseek, AiPurpose::Article), 'no list from the provider: the preset suggestions');
        Http::assertSentCount(2);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Livewire::test(AiRouting::class)
            ->set('data.routes.image.primary', (string) $this->openai->id)
            ->assertSet('data.routes.image.primary_model', 'gpt-image-1-mini')
            ->set('data.routes.article.primary', (string) $this->deepseek->id)
            ->assertSet('data.routes.article.primary_model', 'deepseek-chat')
            ->assertSeeHtml('<option value="deepseek-reasoner"');
    }

    public function test_images_fall_back_to_the_images_endpoint_and_image_models_are_not_tested_as_chat(): void
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        Http::fake([
            'openai.test/v1/images/generations' => Http::response(['error' => ['message' => 'Not found']], 404),
            'openai.test/v1/images' => Http::response(['data' => [['b64_json' => base64_encode($png), 'media_type' => 'image/png']]]),
        ]);
        $this->route(['image' => ['primary' => $this->openai->id, 'primary_model' => 'openai/gpt-image-2']]);
        $this->assertSame($png, app(AiManager::class)->image('a cat'));

        $this->openai->update(['model' => 'openai/gpt-image-2']);
        $result = app(AiManager::class)->test($this->openai);
        $this->assertStringStartsWith('OK: openai/gpt-image-2 可以生成图片', $result, 'an image model is tested by drawing');
        $this->assertStringContainsString('对话模型', $result);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Livewire::test(AiRouting::class)
            ->set('data.routes.image.primary', (string) $this->openai->id)
            ->set('data.routes.image.primary_model', 'openai/gpt-image-2')
            ->callAction(TestAction::make('testImage')->schemaComponent('purpose-image', schema: 'form'))
            ->assertNotified('图片生成正常');
    }

    public function test_upgrade_assigns_the_current_providers(): void
    {
        Settings::set('ai_routes', []);
        (require database_path('migrations/2026_10_28_000026_assign_ai_providers_by_purpose.php'))->up();

        $routes = Settings::get('ai_routes');
        $this->assertSame([$this->openai->id, $this->deepseek->id], [$routes['site']['primary'], $routes['article']['fallback']]);
        $this->assertSame($this->openai->id, $routes['image']['primary']);
        $this->assertNull($routes['site']['fallback'], 'DeepSeek cannot read screenshots');
        $this->assertNull($routes['embedding']['primary']);
    }

    public function test_upgrade_moves_image_models_to_the_assignment(): void
    {
        $this->route(['image' => ['primary' => $this->openai->id], 'embedding' => ['primary' => $this->deepseek->id]]);
        (require database_path('migrations/2026_10_28_000028_move_image_and_embedding_models_to_routes.php'))->up();

        $routes = Settings::get('ai_routes');
        $this->assertSame('gpt-image-1', $routes['image']['primary_model']);
        $this->assertNull($routes['embedding']['primary_model']);
    }
}
