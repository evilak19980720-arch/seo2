<?php

namespace App\Services\Ai;

use App\Enums\AiPurpose;
use App\Enums\PromptType;
use App\Models\AiProvider;
use App\Models\AiUsageLog;
use App\Models\Alert;
use App\Models\Prompt;
use App\Models\Site;
use App\Support\Settings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Single entry point for every AI call: provider selection, prompt lookup,
 * concurrency slots, budget enforcement and usage accounting.
 */
class AiManager
{
    /**
     * Run a managed prompt (type × site type × language) and return the response.
     *
     * @param  array<string, mixed>  $vars  template variables
     * @param  array<int, string>  $images  image URLs or data URIs (needs a vision provider)
     */
    public function prompt(PromptType $type, array $vars, ?Site $site = null, array $images = [], bool $json = true): AiResponse
    {
        [$prompt, $messages] = $this->build($type, $vars, $site);
        $response = $this->chat($messages, $type->value, $site, $images, $json);

        return new AiResponse($response->text, $response->inputTokens, $response->outputTokens, $prompt->id, $response->truncated);
    }

    /**
     * The same prompt with several sets of variables, sent at the same time (up to the provider's
     * concurrency limit) instead of one after another. An answer that does not come back cleanly is
     * asked again the normal way (backup provider and all), so the result matches prompt().
     *
     * @param  array<array-key, array<string, mixed>>  $varsList
     * @return array<array-key, AiResponse|Throwable> one entry per key of $varsList
     */
    public function promptMany(PromptType $type, array $varsList, ?Site $site = null, bool $json = true): array
    {
        $results = [];
        $provider = count($varsList) > 1 ? $this->candidates(AiPurpose::forCall($type->value))->first() : null;
        $poolable = $provider && in_array($provider->driver, ['openai', 'azure'], true);
        // Codex and other newer OpenAI models answer on the Responses API; they are sent at the same time too.
        $responsesApi = $provider && (($provider->options['api'] ?? null) === 'responses' || str_contains(strtolower((string) $provider->model), 'codex'));
        if ($poolable) {
            $built = [];
            foreach ($varsList as $key => $vars) {
                try {
                    $built[$key] = $this->build($type, $vars, $site);
                } catch (Throwable $e) {
                    $results[$key] = $e;
                }
            }
            foreach (array_chunk($built, max(1, (int) $provider->max_concurrency), true) as $chunk) {
                $responses = Http::pool(fn (Pool $pool) => collect($chunk)->map(function ($b, $key) use ($pool, $provider, $json, $responsesApi) {
                    $request = $this->configure($pool->as((string) $key), $provider)->timeout(300);
                    if ($responsesApi) {
                        return $request->post('/responses', self::responsesPayload($provider, $b[1], [], $json));
                    }
                    $payload = ['model' => $provider->model, 'messages' => $b[1], 'max_tokens' => 16000] + ($json ? ['response_format' => ['type' => 'json_object']] : []);

                    return $request->post('/chat/completions', $payload);
                })->all());
                foreach ($chunk as $key => [$prompt]) {
                    $res = $responses[(string) $key] ?? null;
                    if (! $res instanceof Response || ! $res->successful()) {
                        continue;
                    }
                    if ($responsesApi) {
                        $answer = self::responsesAnswer((array) $res->json());
                        if ($answer->text !== '') {
                            $this->log($provider, $site, $type->value, $answer->inputTokens, $answer->outputTokens);
                            $results[$key] = new AiResponse($answer->text, $answer->inputTokens, $answer->outputTokens, $prompt->id, $answer->truncated);
                        }

                        continue;
                    }
                    $text = $res->json('choices.0.message.content');
                    if (is_string($text) && $text !== '') {
                        $in = (int) $res->json('usage.prompt_tokens', 0);
                        $out = (int) $res->json('usage.completion_tokens', 0);
                        $this->log($provider, $site, $type->value, $in, $out);
                        $results[$key] = new AiResponse($text, $in, $out, $prompt->id, $res->json('choices.0.finish_reason') === 'length');
                    }
                }
            }
        }
        foreach ($varsList as $key => $vars) {
            if (! array_key_exists($key, $results)) {
                try {
                    $results[$key] = $this->prompt($type, $vars, $site, [], $json);
                } catch (Throwable $e) {
                    $results[$key] = $e;
                }
            }
        }

        return $results;
    }

    /** @return array{0: Prompt, 1: array<int, array{role: string, content: string}>} */
    protected function build(PromptType $type, array $vars, ?Site $site): array
    {
        $prompt = Prompt::resolve($type, $site?->site_type, $site?->locale);
        if (! $prompt) {
            throw new AiException("No active prompt for type [{$type->value}].");
        }

        $vars += $site ? [
            'language' => $site->languageName(),
            'country' => $site->target_country,
            'product_name' => $site->product_name,
            'site_name' => $site->name,
            'site_type' => $site->typeConfig()['label'] ?? $site->site_type,
        ] : [];

        $messages = [];
        if ($prompt->system) {
            $messages[] = ['role' => 'system', 'content' => (new Prompt(['template' => $prompt->system]))->render($vars)];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt->render($vars)];

        return [$prompt, $messages];
    }

    /**
     * Send the messages to the provider assigned to this call's purpose
     * (AI 用途分配), switching to the backup provider when the first fails.
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    public function chat(array $messages, string $purpose, ?Site $site = null, array $images = [], bool $json = false): AiResponse
    {
        $candidates = $this->candidates(AiPurpose::forCall($purpose), vision: $images !== []);
        $last = null;
        foreach ($candidates as $provider) {
            try {
                return $this->withSlot($provider, function () use ($provider, $messages, $purpose, $site, $images, $json) {
                    try {
                        $response = $this->send($provider, $messages, $images, $json);
                    } catch (Throwable $e) {
                        $this->log($provider, $site, $purpose, 0, 0, $e->getMessage());
                        throw $e instanceof AiException ? $e : new AiException($e->getMessage(), 0, $e);
                    }
                    $this->log($provider, $site, $purpose, $response->inputTokens, $response->outputTokens);

                    return $response;
                });
            } catch (AiException $e) {
                $last = $e;
            }
        }

        throw $last ?? new AiException($images !== [] ? 'No active AI provider with vision support within budget.' : 'No active AI provider within budget.');
    }

    /**
     * Generate one image (OpenAI-compatible /images/generations), as binary,
     * or null when no provider has an image model or every one fails.
     */
    /** Why the last image() call returned null, for the task log. */
    public ?string $lastImageError = null;

    /**
     * @param  float  $ratio  width / height of the place the picture is shown in; each model gets the size
     *                        closest to it that it supports
     * @param  array<int, string>  $styleImages  data URIs of pictures whose look to follow; models that take
     *                                           pictures with the prompt (Gemini) get them, others the prompt only
     */
    public function image(string $prompt, ?Site $site = null, float $ratio = 1.5, array $styleImages = []): ?string
    {
        $this->lastImageError = '没有配置图片接口：在「AI 用途分配 → 图片生成」选接口并填图片模型';
        foreach ($this->candidates(AiPurpose::Image) as $provider) {
            try {
                $binary = $this->draw($provider, $prompt, self::sizeFor((string) $provider->image_model, $ratio), styleImages: $styleImages);
                $this->log($provider, $site, 'image', 0, 0);

                return $binary;
            } catch (Throwable $e) {
                $why = self::reason($e, '（接口地址或模型名不存在：检查图片模型名是否是这个接口开放的）');
                $this->log($provider, $site, 'image', 0, 0, $why);
                $this->lastImageError = $provider->name.'（'.$provider->image_model.'）：'.mb_substr($why, 0, 300);
            }
        }

        return null;
    }

    /**
     * The request size for a picture of this shape: OpenAI models only take a few fixed sizes, the others
     * (FLUX, Seedream, CogView, Kolors…) take any size in steps of 64 up to about 2048 px.
     */
    public static function sizeFor(string $model, float $ratio): string
    {
        $ratio = max(0.4, min(3.0, $ratio));
        $orient = $ratio > 1.2 ? 'wide' : ($ratio < 0.83 ? 'tall' : 'square');
        if (preg_match('/gpt-image/i', $model)) {
            return ['wide' => '1536x1024', 'tall' => '1024x1536', 'square' => '1024x1024'][$orient];
        }
        if (preg_match('/dall-e-3/i', $model)) {
            return ['wide' => '1792x1024', 'tall' => '1024x1792', 'square' => '1024x1024'][$orient];
        }
        if (preg_match('/dall-e-2/i', $model)) {
            return '1024x1024';
        }
        [$w, $h] = $ratio >= 1 ? [2048, 2048 / $ratio] : [2048 * $ratio, 2048];
        $step = fn ($v) => max(512, (int) round($v / 64) * 64);

        return $step($w).'x'.$step($h);
    }

    /**
     * Gemini's own image models (gemini-…-image) only answer on Google's generateContent API, not on the
     * OpenAI-compatible /images/generations (which serves Imagen only), so they are called there directly.
     */
    protected static function geminiNative(AiProvider $provider): bool
    {
        return str_contains((string) $provider->base_url, 'generativelanguage.googleapis.com')
            && (bool) preg_match('/^(models\/)?gemini-.*image/i', (string) $provider->image_model);
    }

    protected function drawGemini(AiProvider $provider, string $prompt, string $size, int $timeout, bool $retry, array $styleImages = []): string
    {
        [$w, $h] = array_map('intval', explode('x', $size.'x')) + [1024, 1024];
        $ratio = $h > 0 ? $w / $h : 1.5;
        // The aspect ratios generateContent accepts; the closest one is asked for.
        $ratios = ['1:1' => 1, '3:2' => 1.5, '2:3' => 2 / 3, '4:3' => 4 / 3, '3:4' => 0.75, '16:9' => 16 / 9, '9:16' => 9 / 16, '21:9' => 21 / 9, '5:4' => 1.25, '4:5' => 0.8];
        $aspect = collect($ratios)->sortBy(fn ($r) => abs($r - $ratio))->keys()->first();
        $root = preg_replace('#/v1(beta)?(/openai)?/?$#', '', rtrim((string) $provider->base_url, '/'));
        $model = preg_replace('#^models/#', '', (string) $provider->image_model);
        $request = Http::acceptJson()->timeout($timeout)->withHeaders(['x-goog-api-key' => (string) $provider->api_key]);
        $request = $retry ? $request->retry(2, 2000, throw: false) : $request;
        $parts = [];
        foreach ($styleImages as $uri) {
            if (preg_match('#^data:(image/[a-z+]+);base64,(.+)$#s', $uri, $m)) {
                $parts[] = ['inlineData' => ['mimeType' => $m[1], 'data' => $m[2]]];
            }
        }
        $text = mb_substr($prompt, 0, 3900);
        if ($parts !== []) {
            $text = 'The attached pictures are style references from this brand\'s existing website: make a NEW picture in the same visual style'
                .' (rendering, lighting, colour treatment, mood); do not copy their text, logos, people or layout. '.$text;
        }
        $body = ['contents' => [['parts' => [...$parts, ['text' => $text]]]], 'generationConfig' => ['responseModalities' => ['IMAGE'], 'imageConfig' => ['aspectRatio' => $aspect]]];
        $res = $request->post("{$root}/v1beta/models/{$model}:generateContent", $body);
        // Older image models take no imageConfig (or no pictures with the prompt): try once without them.
        if ($res->status() === 400 && ! str_contains(strtolower((string) $res->json('error.message')), 'location')) {
            unset($body['generationConfig']['imageConfig']);
            $body['contents'][0]['parts'] = [['text' => mb_substr($prompt, 0, 3900)]];
            $res = $request->post("{$root}/v1beta/models/{$model}:generateContent", $body);
        }
        $parts = (array) $res->throw()->json('candidates.0.content.parts');
        $data = collect($parts)->map(fn ($p) => $p['inlineData']['data'] ?? $p['inline_data']['data'] ?? null)->filter()->first();
        $binary = is_string($data) ? base64_decode($data, true) : false;
        if (! is_string($binary) || $binary === '' || ! @getimagesizefromstring($binary)) {
            throw new AiException('Gemini returned no picture'.(($why = $res->json('candidates.0.finishReason')) ? " ({$why})" : '').'.');
        }

        return $binary;
    }

    /** One picture from this provider's image model, as binary; throws when it fails. */
    protected function draw(AiProvider $provider, string $prompt, string $size = '1536x1024', int $timeout = 240, bool $retry = true, array $styleImages = []): string
    {
        if (self::geminiNative($provider)) {
            return $this->drawGemini($provider, $prompt, $size, $timeout, $retry, $styleImages);
        }
        $client = fn () => $retry ? $this->http($provider)->timeout($timeout) : $this->http($provider)->timeout($timeout)->retry(0);
        $payload = ['model' => $provider->image_model, 'prompt' => mb_substr($prompt, 0, 3900), 'n' => 1, 'size' => $size];
        // OpenAI-style /images/generations; some services (OpenRouter) take the same request at /images.
        $endpoint = $provider->options['image_endpoint'] ?? config('ai_providers.'.$provider->preset.'.image_endpoint') ?? '/images/generations';
        $res = $client()->post($endpoint, $payload);
        if (in_array($res->status(), [404, 405], true) && $endpoint === '/images/generations' && ! str_contains((string) $res->json('error.code'), 'model')) {
            $res = $client()->post($endpoint = '/images', $payload);
        }
        // Providers differ in the sizes they accept: fall back to their default.
        if ($res->status() === 400) {
            unset($payload['size']);
            $res = $client()->post($endpoint, $payload);
        }
        $data = $res->throw()->json('data.0') ?? [];
        $binary = isset($data['b64_json']) ? base64_decode((string) $data['b64_json'], true) : (isset($data['url']) ? Http::timeout(60)->get($data['url'])->throw()->body() : null);
        if (! is_string($binary) || $binary === '' || ! @getimagesizefromstring($binary)) {
            throw new AiException('The image API returned no picture.');
        }

        return $binary;
    }

    /**
     * Draw one small test picture with the given image model (a real, billed call).
     *
     * @return string "OK: …" or "FAIL: …"
     */
    public function testImage(AiProvider $provider, string $model): string
    {
        $provider = clone $provider;
        $provider->image_model = $model;
        try {
            // A test runs inside the admin request: one try, short enough for the web server's time limit.
            @set_time_limit(150);
            $info = @getimagesizefromstring($this->draw($provider, 'A small red apple on a white table, simple flat illustration, no text.', '1024x1024', 55, false));

            return 'OK: '.$model.' 可以生成图片（'.($info[0] ?? '?').'×'.($info[1] ?? '?').'）';
        } catch (Throwable $e) {
            return 'FAIL: '.$model.'：'.self::reason($e, '（接口地址或模型名不存在：检查图片模型名是否是这个接口开放的）');
        }
    }

    /** A short reason for a failed call: status and the provider's own message, not the HTTP headers. */
    public static function reason(Throwable $e, string $notFound = ''): string
    {
        if (! $e instanceof RequestException) {
            return trim($e->getMessage());
        }
        $status = $e->response->status();
        $hint = match (true) {
            $status === 404 => $notFound,
            $status === 401 || $status === 403 => '（Key 无效或没有权限）',
            $status === 429 => '（请求太频繁或额度不足）',
            $status >= 500 => '（服务商那边暂时出错，稍后重试；一直失败就换备用接口）',
            default => '',
        };
        $message = $e->response->json('error.message') ?? $e->response->json('0.error.message') ?? $e->response->json('message') ?? mb_substr($e->response->body(), 0, 200);
        // The provider refuses the server's country or region (Gemini and OpenAI do so for some regions).
        if (is_string($message) && preg_match('/location is not supported|unsupported_country|country,? region,? or territory not supported|not available in your (country|region)/i', $message)) {
            $hint = '（服务器所在国家或地区不在这家服务商的开放范围内：换一家接口，或经 OpenRouter 等聚合接口调用同一个模型）';
        }

        return trim('HTTP '.$status.$hint.' '.(is_string($message) ? $message : json_encode($message, JSON_UNESCAPED_UNICODE)));
    }

    /** Embedding vector for dedup, or null when no provider has an embedding model. */
    public function embed(string $text, ?Site $site = null): ?array
    {
        foreach ($this->candidates(AiPurpose::Embedding) as $provider) {
            try {
                $res = $this->http($provider)->post('/embeddings', [
                    'model' => $provider->embedding_model,
                    'input' => mb_substr($text, 0, 8000),
                ])->throw()->json();
                $this->log($provider, $site, 'embedding', (int) ($res['usage']['prompt_tokens'] ?? 0), 0);
                if ($vector = $res['data'][0]['embedding'] ?? null) {
                    return $vector;
                }
            } catch (Throwable) {
                // Try the backup provider.
            }
        }

        return null;
    }

    /**
     * Providers to try for a purpose, in order: the assigned main and backup
     * provider (with their models), or, while nothing is assigned,
     * every active provider with the default first. Providers that cannot do
     * the job (no vision, no image / embedding model) or are over budget are
     * left out.
     *
     * @return Collection<int, AiProvider>
     */
    public function candidates(AiPurpose $purpose, bool $vision = false): Collection
    {
        $field = $purpose->modelField();
        $route = (array) (Settings::get('ai_routes', [])[$purpose->value] ?? []);
        $assigned = collect([['primary', 'primary_model'], ['fallback', 'fallback_model']])
            ->map(function ($keys) use ($route, $field) {
                $provider = filled($route[$keys[0]] ?? null) ? AiProvider::where('is_active', true)->find($route[$keys[0]]) : null;
                // Chat models default to the provider's own; image and embedding models are set here only.
                if ($provider && (filled($route[$keys[1]] ?? null) || $field !== 'model')) {
                    $provider->{$field} = trim((string) ($route[$keys[1]] ?? ''));
                }

                return $provider;
            })
            ->filter()->unique(fn ($p) => $p->id.'|'.$p->{$field});

        $usable = fn (AiProvider $p) => filled($p->{$field})
            && ! ($vision && ! $p->supports_vision)
            && ! (in_array($purpose, [AiPurpose::Image, AiPurpose::Embedding], true) && $p->driver === 'anthropic')
            && ! ($purpose === AiPurpose::Embedding && $p->driver === 'azure');

        $list = $assigned->filter($usable);
        // Nothing assigned yet, or the assigned ones cannot read screenshots: any capable provider.
        if ($list->isEmpty() && ($assigned->isEmpty() || $vision)) {
            $list = AiProvider::where('is_active', true)->orderByDesc('is_default')->orderBy('id')->get()->filter($usable);
        }

        return $list->filter(function (AiProvider $p) {
            if (! $p->overBudget()) {
                return true;
            }
            Alert::raise('ai_budget', "AI 服务商 {$p->name} 本月预算已用完", null, 'danger');

            return false;
        })->values();
    }

    /** Model names that are image models, not chat models. */
    public const IMAGE_MODEL = '/image|dall-?e|imagen|flux|seedream|cogview|wanx|stable-?diffusion|sdxl|kolors|midjourney/i';

    public function test(AiProvider $provider): string
    {
        if (preg_match(self::IMAGE_MODEL, (string) $provider->model)) {
            // An image model: test it by drawing, and remind that this field is for the chat model.
            $result = $this->testImage($provider, (string) $provider->model).'。注意：「模型」应填对话模型，图片模型填在「AI 用途分配 → 图片生成」';
            if ($provider->exists) {
                $provider->update(['last_tested_at' => now(), 'last_test_result' => mb_substr($result, 0, 255)]);
            }

            return $result;
        }
        try {
            $res = $this->send($provider, [['role' => 'user', 'content' => 'Reply with OK']], [], false);
            $result = 'OK: '.mb_substr($res->text, 0, 50);
        } catch (Throwable $e) {
            $result = 'FAIL: '.self::reason($e, '（接口地址或模型名不存在：检查 Base URL 和模型名）');
        }
        if ($provider->exists) {
            $provider->update(['last_tested_at' => now(), 'last_test_result' => mb_substr($result, 0, 255)]);
        }

        return $result;
    }

    /**
     * Model names the provider offers for a purpose: its live /models list (cached an hour), else the
     * preset's suggestions. Image and embedding purposes keep the names that look like such models.
     *
     * @return array<int, string>
     */
    public function models(AiProvider $provider, AiPurpose $purpose): array
    {
        $live = Cache::remember('ai-models:'.$provider->id.':'.md5($provider->base_url.'|'.$provider->api_key), 3600, function () use ($provider) {
            try {
                $request = $this->http($provider)->timeout(15)->retry(0);
                if ($provider->driver === 'anthropic') {
                    $request = $request->withHeaders(['x-api-key' => (string) $provider->api_key, 'anthropic-version' => '2023-06-01']);
                }
                $res = $request->get($provider->driver === 'anthropic' ? '/v1/models' : '/models', $provider->driver === 'anthropic' ? ['limit' => 1000] : []);
                $rows = $res->successful() ? (array) ($res->json('data') ?? $res->json('models') ?? []) : [];

                return collect($rows)->map(fn ($m) => is_array($m) ? ($m['id'] ?? $m['name'] ?? null) : $m)
                    ->filter(fn ($id) => is_string($id) && $id !== '')->map(fn ($id) => preg_replace('#^models/#', '', $id))
                    ->unique()->sort()->values()->all();
            } catch (Throwable) {
                return [];
            }
        });

        $preset = AiProvider::presets()[$provider->preset] ?? [];
        $suggested = match ($purpose) {
            AiPurpose::Image => (array) ($preset['images'] ?? []),
            AiPurpose::Embedding => array_filter([(string) ($preset['embedding'] ?? '')]),
            default => (array) ($preset['models'] ?? []),
        };
        $kind = fn (string $id) => match (true) {
            (bool) preg_match(self::IMAGE_MODEL, $id) => AiPurpose::Image,
            (bool) preg_match('/embed|bge-|e5-|gte-/i', $id) => AiPurpose::Embedding,
            (bool) preg_match('/whisper|tts|audio|realtime|transcribe|moderation|rerank|sora|video|veo/i', $id) => null,
            default => AiPurpose::Site,
        };
        $want = in_array($purpose, [AiPurpose::Image, AiPurpose::Embedding], true) ? $purpose : AiPurpose::Site;
        $live = array_values(array_filter($live, fn ($id) => $kind($id) === $want));
        // Services with a separate image catalogue (OpenRouter: /images/models).
        if ($want === AiPurpose::Image && $live === []) {
            $live = Cache::remember('ai-image-models:'.$provider->id.':'.md5($provider->base_url.'|'.$provider->api_key), 3600, function () use ($provider) {
                try {
                    $res = $this->http($provider)->timeout(15)->retry(0)->get('/images/models');

                    return $res->successful() ? collect((array) $res->json('data'))->map(fn ($m) => is_array($m) ? ($m['id'] ?? null) : $m)->filter(fn ($id) => is_string($id) && $id !== '')->unique()->sort()->values()->all() : [];
                } catch (Throwable) {
                    return [];
                }
            });
        }

        // Suggested names first (the ones the provider really has, when it told us), then the rest.
        $first = $live === [] ? $suggested : array_values(array_intersect($suggested, $live));

        return array_values(array_unique([...$first, ...$live]));
    }

    protected function withSlot(AiProvider $provider, callable $callback): mixed
    {
        $slots = max(1, $provider->max_concurrency);
        $deadline = microtime(true) + 120;

        while (true) {
            for ($i = 0; $i < $slots; $i++) {
                $lock = Cache::lock("ai-slot:{$provider->id}:{$i}", 300);
                if ($lock->get()) {
                    try {
                        return $callback();
                    } finally {
                        $lock->release();
                    }
                }
            }
            if (microtime(true) > $deadline) {
                throw new AiException("Timed out waiting for a concurrency slot on {$provider->name}.");
            }
            usleep(500_000);
        }
    }

    protected function send(AiProvider $provider, array $messages, array $images, bool $json): AiResponse
    {
        return match ($provider->driver) {
            'anthropic' => $this->callAnthropic($provider, $messages, $images, $json),
            default => $this->callOpenAi($provider, $messages, $images, $json),
        };
    }

    protected function http(AiProvider $provider): PendingRequest
    {
        return $this->configure(Http::retry(2, 2000, throw: false), $provider);
    }

    protected function configure(PendingRequest $request, AiProvider $provider): PendingRequest
    {
        $request = $request->baseUrl(rtrim($provider->base_url, '/'))->acceptJson()->timeout(180);

        if ($provider->driver === 'azure') {
            return $request->withHeaders(['api-key' => (string) $provider->api_key])
                ->withQueryParameters(['api-version' => $provider->options['api_version'] ?? '2024-10-21']);
        }

        return filled($provider->api_key) ? $request->withToken($provider->api_key) : $request;
    }

    protected function callOpenAi(AiProvider $provider, array $messages, array $images, bool $json): AiResponse
    {
        // Codex and other newer OpenAI models only answer on the Responses API.
        if (($provider->options['api'] ?? null) === 'responses' || str_contains(strtolower((string) $provider->model), 'codex')) {
            return $this->callResponses($provider, $messages, $images, $json);
        }
        $original = $messages;
        if ($images !== []) {
            $last = array_pop($messages);
            $content = [['type' => 'text', 'text' => $last['content']]];
            foreach ($images as $url) {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => $url]];
            }
            $messages[] = ['role' => $last['role'], 'content' => $content];
        }

        // Long answers (design config with CSS) must not stop at a provider's small default limit.
        $payload = ['model' => $provider->model, 'messages' => $messages, 'max_tokens' => 16000];
        if ($json) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = $this->http($provider)->post('/chat/completions', $payload);
        if (in_array($response->status(), [400, 404], true) && str_contains(strtolower($response->body()), 'v1/responses')) {
            return $this->callResponses($provider, $original, $images, $json);
        }
        // Not every compatible provider accepts response_format or that many tokens; the prompts already ask for JSON.
        if ($response->status() === 400) {
            unset($payload['response_format'], $payload['max_tokens']);
            $response = $this->http($provider)->post('/chat/completions', $payload);
        }
        $res = $response->throw()->json();

        return new AiResponse(
            (string) ($res['choices'][0]['message']['content'] ?? ''),
            (int) ($res['usage']['prompt_tokens'] ?? 0),
            (int) ($res['usage']['completion_tokens'] ?? 0),
            truncated: ($res['choices'][0]['finish_reason'] ?? null) === 'length',
        );
    }

    /** OpenAI Responses API (/responses): instructions + input, text output items. */
    protected function callResponses(AiProvider $provider, array $messages, array $images, bool $json): AiResponse
    {
        $payload = self::responsesPayload($provider, $messages, $images, $json);
        $response = $this->http($provider)->timeout(300)->post('/responses', $payload);
        if ($response->status() === 400) {
            unset($payload['text'], $payload['max_output_tokens']);
            $response = $this->http($provider)->timeout(300)->post('/responses', $payload);
        }

        return self::responsesAnswer((array) $response->throw()->json());
    }

    protected static function responsesPayload(AiProvider $provider, array $messages, array $images, bool $json): array
    {
        $instructions = collect($messages)->where('role', 'system')->pluck('content')->implode("\n\n");
        $input = collect($messages)->where('role', '!=', 'system')->values()->map(fn ($m) => ['role' => $m['role'], 'content' => [['type' => $m['role'] === 'assistant' ? 'output_text' : 'input_text', 'text' => $m['content']]]])->all();
        if ($images !== [] && $input !== []) {
            foreach ($images as $url) {
                $input[count($input) - 1]['content'][] = ['type' => 'input_image', 'image_url' => $url];
            }
        }

        return array_filter([
            'model' => $provider->model,
            'instructions' => $instructions ?: null,
            'input' => $input,
            'max_output_tokens' => 16000,
            'text' => $json ? ['format' => ['type' => 'json_object']] : null,
        ]);
    }

    protected static function responsesAnswer(array $res): AiResponse
    {
        $text = collect($res['output'] ?? [])->where('type', 'message')->flatMap(fn ($item) => $item['content'] ?? [])
            ->where('type', 'output_text')->pluck('text')->implode('');

        return new AiResponse(
            $text !== '' ? $text : (string) ($res['output_text'] ?? ''),
            (int) ($res['usage']['input_tokens'] ?? 0),
            (int) ($res['usage']['output_tokens'] ?? 0),
            truncated: ($res['incomplete_details']['reason'] ?? null) === 'max_output_tokens',
        );
    }

    protected function callAnthropic(AiProvider $provider, array $messages, array $images, bool $json): AiResponse
    {
        $system = collect($messages)->where('role', 'system')->pluck('content')->implode("\n\n");
        $messages = collect($messages)->where('role', '!=', 'system')->values()->all();

        if ($images !== []) {
            $last = array_pop($messages);
            $content = [];
            foreach ($images as $url) {
                $content[] = str_starts_with($url, 'data:')
                    ? ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => substr($url, 5, strpos($url, ';') - 5), 'data' => substr($url, strpos($url, ',') + 1)]]
                    : ['type' => 'image', 'source' => ['type' => 'url', 'url' => $url]];
            }
            $content[] = ['type' => 'text', 'text' => $last['content']];
            $messages[] = ['role' => 'user', 'content' => $content];
        }

        if ($json) {
            $system = trim($system."\n\nRespond with a single valid JSON object only.");
        }

        $post = fn (int $maxTokens) => Http::baseUrl(preg_replace('#/v1$#', '', rtrim($provider->base_url, '/')))
            ->withHeaders(['x-api-key' => $provider->api_key, 'anthropic-version' => '2023-06-01'])
            ->acceptJson()
            ->timeout(300)
            ->post('/v1/messages', array_filter([
                'model' => $provider->model,
                'max_tokens' => $maxTokens,
                'system' => $system ?: null,
                'messages' => $messages,
            ]));
        $response = $post(16000);
        // Older models allow fewer output tokens.
        if ($response->status() === 400 && str_contains($response->body(), 'max_tokens')) {
            $response = $post(8192);
        }
        $res = $response->throw()->json();

        $text = collect($res['content'] ?? [])->where('type', 'text')->pluck('text')->implode('');

        return new AiResponse($text, (int) ($res['usage']['input_tokens'] ?? 0), (int) ($res['usage']['output_tokens'] ?? 0), truncated: ($res['stop_reason'] ?? null) === 'max_tokens');
    }

    protected function log(AiProvider $provider, ?Site $site, string $purpose, int $in, int $out, ?string $error = null): void
    {
        $cost = ($in * (float) $provider->input_price_per_million + $out * (float) $provider->output_price_per_million) / 1_000_000;

        AiUsageLog::create([
            'ai_provider_id' => $provider->id,
            'site_id' => $site?->id,
            'purpose' => $purpose,
            'input_tokens' => $in,
            'output_tokens' => $out,
            'cost' => $cost,
            'success' => $error === null,
            'error' => $error ? mb_substr($error, 0, 250) : null,
        ]);
    }
}
