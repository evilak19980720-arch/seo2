<?php

namespace App\Services\Sites;

use App\Enums\PromptType;
use App\Models\Site;
use App\Services\Ai\AiManager;
use App\Support\Settings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Spare URL words per language: for every page type, detail section, article
 * section and paging word, up to `url_words_per_page` (default 30) slugs, so
 * thousands of sites in one language rarely share a path. The hand-written
 * lists in config/url_slugs.php come first; the AI adds the rest once per
 * language (and writes whole lists for languages the config does not cover).
 * Stored in storage/app/url-words/{lang}.json and reused by every site.
 */
class UrlWords
{
    /** @var array<string, array<string, array<int, string>>> */
    protected static array $loaded = [];

    /** Keys asked per AI call. */
    protected const CHUNK = 8;

    public static function target(): int
    {
        return max(5, min(60, (int) Settings::get('url_words_per_page', 30)));
    }

    public static function file(string $lang): string
    {
        return storage_path('app/url-words/'.preg_replace('/[^a-z0-9_-]/i', '', $lang).'.json');
    }

    /** Every key a site draws a word for: "pages.about", "detail.game", "blog", "paging", "article". */
    public static function keys(): array
    {
        $config = config('url_slugs');
        $keys = array_map(fn ($t) => "pages.{$t}", array_keys((array) ($config['pages'] ?? [])));
        $keys = [...$keys, ...array_map(fn ($c) => "detail.{$c}", array_keys((array) ($config['detail'] ?? [])))];

        return [...$keys, 'blog', 'paging', 'article'];
    }

    /**
     * The words a site may draw for a key: the config list first, then the stored extra words.
     * null when the language has neither (the caller keeps its own default).
     *
     * @return array<int, string|null>|null
     */
    public static function pool(string $key, string $lang): ?array
    {
        $own = config("url_slugs.{$key}.{$lang}");
        $extra = self::stored($lang)[$key] ?? [];
        if (! is_array($own) && $extra === []) {
            return null;
        }
        $own = is_array($own) ? $own : [];
        $words = array_values(array_unique(array_filter([...$own, ...$extra], fn ($w) => is_string($w) && $w !== '')));
        if ($key === 'article') {
            // Most sites keep single articles under the article section; the null entries weigh that.
            $nulls = max(3, (int) round(count($words) * 0.6));

            return [...array_fill(0, $nulls, null), ...$words];
        }

        return $words === [] ? null : $words;
    }

    /** @return array<string, array<int, string>> */
    public static function stored(string $lang): array
    {
        if (! isset(self::$loaded[$lang])) {
            $data = is_file(self::file($lang)) ? json_decode((string) file_get_contents(self::file($lang)), true) : null;
            self::$loaded[$lang] = is_array($data) ? array_map(fn ($v) => array_values(array_filter((array) $v, 'is_string')), $data) : [];
        }

        return self::$loaded[$lang];
    }

    public static function forget(): void
    {
        self::$loaded = [];
    }

    /**
     * Makes sure the language has enough words for every key; asks the AI for the keys that are
     * short. Returns a note for the task log, or null when nothing was needed.
     */
    public static function ensure(string $lang, AiManager $ai, ?Site $site = null): ?string
    {
        $target = self::target();
        $todo = [];
        foreach (self::keys() as $key) {
            $have = array_filter((array) self::pool($key, $lang), 'is_string');
            // Paging words are few in any language; the others aim for the full target.
            $want = $key === 'paging' ? min(6, $target) : $target;
            if (count($have) < $want) {
                $todo[$key] = $want - count($have);
            }
        }
        if ($todo === []) {
            return null;
        }

        $stored = self::stored($lang);
        $added = 0;
        foreach (array_chunk($todo, self::CHUNK, true) as $chunk) {
            $pages = [];
            foreach ($chunk as $key => $_) {
                $pages[$key] = array_values(array_filter(Arr::wrap(config("url_slugs.{$key}.en")), 'is_string')) ?: [str_replace(['pages.', 'detail.', '_'], ['', '', '-'], $key)];
            }
            try {
                $vars = [
                    'pages' => json_encode($pages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'count' => (string) (max($chunk) + 5),
                ] + ($site ? [] : ['language' => self::languageName($lang), 'country' => 'the countries that speak it', 'product_name' => 'a brand', 'site_name' => 'a brand', 'site_type' => 'website']);
                $res = $ai->prompt(PromptType::SlugWords, $vars, $site)->json();
            } catch (Throwable) {
                continue;
            }
            foreach ($chunk as $key => $need) {
                $have = array_filter((array) self::pool($key, $lang), 'is_string');
                $new = [];
                foreach ((array) ($res[$key] ?? []) as $word) {
                    $word = self::clean($word);
                    if ($word !== null && ! in_array($word, $have, true) && ! in_array($word, $new, true)) {
                        $new[] = $word;
                    }
                }
                if ($new !== []) {
                    $stored[$key] = array_values(array_unique([...($stored[$key] ?? []), ...array_slice($new, 0, $need)]));
                    $added += min($need, count($new));
                }
            }
            self::save($lang, $stored);
        }

        return $added > 0 ? "URL 词库（{$lang}）：新增 {$added} 个备用 slug" : "URL 词库（{$lang}）：AI 没有返回可用的 slug，先用已有的词";
    }

    /** A usable slug: lower-case a-z / digits, 1-4 words joined by "-", not too long. */
    public static function clean(mixed $word): ?string
    {
        if (! is_string($word)) {
            return null;
        }
        $word = trim(strtolower($word), " /-\t\n");
        $word = preg_replace('/[\s_]+/', '-', $word);

        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+){0,3}$/', (string) $word) && strlen($word) <= 40 ? $word : null;
    }

    protected static function save(string $lang, array $stored): void
    {
        File::ensureDirectoryExists(dirname(self::file($lang)));
        file_put_contents(self::file($lang), json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        self::$loaded[$lang] = $stored;
    }

    protected static function languageName(string $lang): string
    {
        return \Locale::getDisplayLanguage($lang, 'en') ?: $lang;
    }
}
