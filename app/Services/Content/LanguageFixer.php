<?php

namespace App\Services\Content;

use App\Enums\PromptType;
use App\Models\Site;
use App\Services\Ai\AiManager;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Makes texts read in the site's language before anything is published:
 * a text with foreign words or sentences (see LanguageGuard) is rewritten by
 * the AI in the site's language; when that fails or still is not clean, the
 * foreign parts are cut out. Answers are kept per language, so the same text
 * on the next build or another site costs no new call.
 */
class LanguageFixer
{
    /** @var array<string, array<string, string>> lang => md5(text) => fixed text */
    protected static array $memory = [];

    /** At most this many texts per AI call. */
    protected const CHUNK = 40;

    public function __construct(protected ?AiManager $ai = null) {}

    public static function guard(Site $site, array $extraNames = []): LanguageGuard
    {
        return new LanguageGuard($site->language(), [...self::names($site), ...array_filter($extraNames, 'is_string')]);
    }

    /**
     * The site's own names: brand, product, domain, its games and their providers.
     *
     * @return array<int, string>
     */
    public static function names(Site $site): array
    {
        $site->loadMissing('brandProfile');
        $names = [$site->name, $site->product_name, $site->domain?->name];
        $names = [...$names, ...$site->entries()->whereIn('collection', ['game', 'provider'])->pluck('title')->all()];
        foreach ($site->entries()->where('collection', 'game')->pluck('data') as $data) {
            $names[] = is_array($data) ? ($data['provider'] ?? null) : null;
        }

        return array_values(array_filter($names, 'is_string'));
    }

    /**
     * @param  array<array-key, string>  $texts
     * @return array<array-key, string> same keys; texts that were clean come back unchanged
     */
    public function fix(Site $site, array $texts, ?LanguageGuard $guard = null): array
    {
        $guard ??= self::guard($site);
        $lang = $site->language();
        $this->loadMemory($lang);
        $out = $texts;
        $todo = [];
        foreach ($texts as $key => $text) {
            if (! is_string($text) || trim($text) === '' || $guard->clean($text)) {
                continue;
            }
            $hash = md5($text);
            if (isset(self::$memory[$lang][$hash]) && $guard->clean(self::$memory[$lang][$hash])) {
                $out[$key] = self::$memory[$lang][$hash];

                continue;
            }
            $todo[$key] = $text;
        }
        if ($todo === []) {
            return $out;
        }

        $answers = [];
        $ai = $this->ai ?? rescue(fn () => app(AiManager::class), null, false);
        if ($ai) {
            foreach (array_chunk($todo, self::CHUNK, true) as $chunk) {
                $send = [];
                foreach ($chunk as $key => $text) {
                    $send['t'.count($send)] = ['text' => $text, 'foreign' => $guard->problems($text)];
                }
                $keys = array_keys($chunk);
                try {
                    $res = $ai->prompt(PromptType::LanguageFix, ['texts' => json_encode($send, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], $site)->json();
                } catch (Throwable) {
                    continue;
                }
                foreach (array_keys($send) as $i => $id) {
                    $value = $res[$id] ?? null;
                    if (is_string($value) && trim($value) !== '') {
                        $answers[$keys[$i]] = trim(strip_tags($value));
                    }
                }
            }
        }

        $changed = false;
        foreach ($todo as $key => $text) {
            $fixed = $answers[$key] ?? null;
            if ($fixed === null || ! $guard->clean($fixed)) {
                // No usable answer: cut the foreign parts out rather than publish them.
                $fixed = $guard->strip($fixed ?? $text);
            }
            if ($guard->clean($fixed)) {
                self::$memory[$lang][md5($text)] = $fixed;
                $changed = true;
            }
            $out[$key] = $fixed;
        }
        if ($changed) {
            $this->saveMemory($lang);
        }

        return $out;
    }

    public static function file(string $lang): string
    {
        return storage_path('app/language-fix/'.preg_replace('/[^a-z0-9_-]/i', '', $lang).'.json');
    }

    protected function loadMemory(string $lang): void
    {
        if (isset(self::$memory[$lang])) {
            return;
        }
        $data = is_file(self::file($lang)) ? json_decode((string) file_get_contents(self::file($lang)), true) : null;
        self::$memory[$lang] = is_array($data) ? array_filter($data, 'is_string') : [];
    }

    protected function saveMemory(string $lang): void
    {
        // Keep the store from growing without bound: the newest answers win.
        $data = array_slice(self::$memory[$lang], -20000, null, true);
        File::ensureDirectoryExists(dirname(self::file($lang)));
        file_put_contents(self::file($lang), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Tests and long-running workers start from what is on disk. */
    public static function forget(): void
    {
        self::$memory = [];
    }
}
