<?php

namespace App\Services\Sites;

use App\Enums\PromptType;
use App\Models\Entry;
use App\Models\LibraryGame;
use App\Models\LibraryProvider;
use App\Models\Site;
use App\Services\Ai\AiManager;
use App\Services\Content\LanguageDetector;
use App\Support\Media;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * The shared game library (游戏库). Every site's reference games go in;
 * a site whose reference shows too few games draws more from it (its own
 * mix and order), and when the library is short too, the AI lists real
 * popular games for the site's market, which join the library for the
 * next sites.
 */
class GameLibrary
{
    /** Game data fields shared between sites (no copy, no site tags). */
    public const SHARED = ['provider', 'series', 'themes', 'mechanics', 'types', 'theme_keys', 'devices', 'rtp', 'volatility', 'max_win', 'paylines', 'reels', 'min_bet', 'max_bet', 'release_date'];

    /** Words shown on the site that a library game carries in the language it was collected in. */
    public const TEXT_FIELDS = ['themes', 'mechanics', 'series', 'volatility'];

    /** Rows the admin added (by hand or by an import): later collection never changes them. */
    public const PROTECTED = ['manual', 'import'];

    public function __construct(protected AiManager $ai, protected SiteDataGenerator $data) {}

    /**
     * Imports a catalogue file (games and providers with their pictures embedded as data URIs), e.g.
     * the one the gambl.com collector writes. Known games are updated; pictures are stored once.
     *
     * @return array{games: int, providers: int, pictures: int}
     */
    public function import(array $file): array
    {
        $count = ['games' => 0, 'providers' => 0, 'pictures' => 0];
        $picture = function (mixed $uri, string $name) use (&$count): ?string {
            // games:export --paths: pictures already in the shared OSS bucket, kept by path.
            if (is_string($uri) && preg_match('#^library/[\w.-]+\.(jpe?g|png|webp|gif|avif)$#', $uri)) {
                $count['pictures']++;

                return $uri;
            }
            if (! is_string($uri) || ! preg_match('#^data:image/(jpe?g|png|webp|gif|avif);base64,(.+)$#s', $uri, $m)) {
                return null;
            }
            $binary = base64_decode($m[2], true);
            if ($binary === false || @getimagesizefromstring($binary) === false) {
                return null;
            }
            $path = 'library/'.Str::limit(Str::slug($name), 60, '').'-'.substr(md5($binary), 0, 10).'.'.($m[1] === 'jpeg' ? 'jpg' : $m[1]);
            if (! Media::exists($path) && ! Media::put($path, $binary)) {
                return null;
            }
            $count['pictures']++;

            return $path;
        };
        $text = fn ($v, int $max = 120) => is_scalar($v) ? Str::limit(trim(strip_tags(str_replace(['™', '®'], '', (string) $v))), $max, '') : '';
        $list = fn ($v) => array_values(array_filter(array_map(fn ($x) => is_scalar($x) ? Str::limit(trim((string) $x), 40, '') : '', is_array($v) ? $v : preg_split('/[,，、]/u', (string) $v)), 'strlen'));

        foreach (array_filter((array) ($file['providers'] ?? []), 'is_array') as $item) {
            $name = $text($item['name'] ?? '', 80);
            $key = LibraryGame::keyFor($name);
            if (mb_strlen($key) < 2) {
                continue;
            }
            $row = LibraryProvider::firstOrNew(['key' => $key]);
            $data = array_filter(['founded' => preg_match('/\b(19|20)\d{2}\b/', (string) ($item['founded'] ?? ''), $y) ? $y[0] : null, 'owner' => $text($item['owner'] ?? '', 120) ?: null,
                'games' => is_numeric($item['games'] ?? null) ? (int) $item['games'] : null, 'source' => $text($file['source'] ?? '', 60) ?: null]);
            $row->fill(['name' => $name, 'logo' => $picture($item['logo'] ?? null, $name.'-logo') ?? $row->logo, 'data' => $data + (array) $row->data, 'source' => 'import'])->save();
            $count['providers']++;
        }

        foreach (array_filter((array) ($file['games'] ?? []), 'is_array') as $item) {
            $title = $text($item['title'] ?? '');
            $key = LibraryGame::keyFor($title);
            if (mb_strlen($key) < 3) {
                continue;
            }
            $shots = array_values(array_filter(array_map(fn ($uri) => $picture($uri, $title.'-shot'), array_slice((array) ($item['screenshots'] ?? []), 0, 4))));
            $data = array_filter([
                'provider' => $text($item['provider'] ?? '', 80) ?: null,
                'rtp' => filled($item['rtp'] ?? null) ? SiteDataGenerator::gameFigure('rtp', (string) $item['rtp']) : null,
                'reels' => filled($item['reels'] ?? null) ? SiteDataGenerator::gameFigure('reels', (string) $item['reels']) : null,
                'paylines' => filled($item['lines'] ?? null) ? SiteDataGenerator::gameFigure('paylines', (string) $item['lines']) : null,
                'rows' => is_numeric($item['rows'] ?? null) ? (string) (int) $item['rows'] : null,
                'themes' => $list($item['themes'] ?? []) ?: null,
                'mechanics' => $list($item['features'] ?? []) ?: null,
                'release_year' => preg_match('/\b(19|20)\d{2}\b/', (string) ($item['release_year'] ?? ''), $y) ? $y[0] : null,
                'plays' => $text($item['plays'] ?? '', 20) ?: null,
                // Background for the copy writer (any language); never shown as it is.
                'description' => $text($item['description'] ?? '', 1500) ?: null,
                'images' => $shots ?: null,
            ], fn ($v) => filled($v));
            // games:export files carry the stored data too (parameters, words, cached translations).
            $data += array_intersect_key((array) ($item['data'] ?? []), array_flip([...self::SHARED, ...self::TEXT_FIELDS, 'i18n', 'description', 'plays', 'release_year', 'rows']));
            $row = LibraryGame::firstOrNew(['key' => $key]);
            $row->fill(['title' => $title, 'provider' => $data['provider'] ?? $row->provider, 'data' => $data + (array) $row->data,
                'image' => $picture($item['cover'] ?? null, $title) ?? $row->image, 'source' => 'import', 'is_active' => $row->exists ? $row->is_active : true])->save();
            $count['games']++;
        }

        return $count;
    }

    /**
     * Provider entries for the providers of a site's games that the site lacks (name, logo, founded
     * year from the library), when the site has a provider collection.
     *
     * @return Collection<int, Entry>
     */
    public function fillProviders(Site $site): Collection
    {
        if (! SiteStructure::owner($site->typeConfig(), 'provider')) {
            return collect();
        }
        $have = $site->entries()->where('collection', 'provider')->pluck('title')->map(fn ($t) => LibraryGame::keyFor($t))->flip();
        $names = $site->entries()->where('collection', 'game')->get()->map(fn ($g) => $g->get('provider'))->filter(fn ($p) => is_string($p) && trim($p) !== '')->unique(fn ($p) => LibraryGame::keyFor($p));
        $added = collect();
        foreach ($names->values() as $i => $name) {
            $key = LibraryGame::keyFor($name);
            $slug = Str::limit(Str::slug($name), 100, '');
            if (isset($have[$key]) || $slug === '' || $site->entries()->where('collection', 'provider')->where('slug', $slug)->exists()) {
                continue;
            }
            $known = LibraryProvider::firstWhere('key', $key);
            $added->push($site->entries()->create([
                'collection' => 'provider', 'slug' => $slug, 'title' => $known->name ?? $name, 'summary' => null,
                'data' => array_filter(['founded' => $known->data['founded'] ?? null]), 'image' => $known?->logo,
                'sort' => 100 + $i, 'source' => 'library',
            ]));
        }

        return $added;
    }

    /** Adds a site's games to the library; known games only get the fields and cover they lack. Manual ones are left as they are. */
    public function collect(Site $site, Collection $games): int
    {
        $added = 0;
        foreach ($games as $game) {
            $key = LibraryGame::keyFor($game->title);
            if ($key === '' || mb_strlen($key) < 3) {
                continue;
            }
            $shared = array_intersect_key((array) $game->data, array_flip(self::SHARED));
            $row = LibraryGame::firstWhere('key', $key);
            if (! $row) {
                LibraryGame::create(['key' => $key, 'title' => $game->title, 'provider' => is_string($shared['provider'] ?? null) ? $shared['provider'] : null,
                    'data' => $shared, 'image' => $game->image, 'source' => 'reference', 'site_id' => $site->id, 'is_active' => true]);
                $added++;

                continue;
            }
            if (in_array($row->source, self::PROTECTED, true)) {
                continue;
            }
            $data = (array) $row->data;
            foreach ($shared as $field => $value) {
                if (blank($data[$field] ?? null)) {
                    $data[$field] = $value;
                }
            }
            $row->fill(['data' => $data, 'provider' => $row->provider ?: ($data['provider'] ?? null), 'image' => $row->image ?: $game->image]);
            if ($row->source === 'ai' && $game->image) {
                $row->source = 'reference';
            }
            $row->isDirty() && $row->save();
        }

        return $added;
    }

    /**
     * Games for a site that has fewer than it should: from the library first (the site's own draw,
     * pictured games first), then listed by the AI. Each becomes an entry of the site.
     *
     * @return Collection<int, Entry> the entries added
     */
    public function fill(Site $site, int $need): Collection
    {
        if ($need <= 0) {
            return collect();
        }
        $have = $site->entries()->where('collection', 'game')->pluck('title')->map(fn ($t) => LibraryGame::keyFor($t))->flip();
        $seed = (string) ($site->domain_id ?: $site->id);
        // Weighted random draw (each game's key = u^(1/weight)): popular, pictured games turn up on many
        // sites, the rest spread out, and every site gets its own mix and order.
        $pool = LibraryGame::where('is_active', true)->get()->reject(fn ($g) => isset($have[$g->key]))
            ->sortByDesc(fn ($g) => (hexdec(substr(md5($seed.'|'.$g->key), 0, 12)) / 0xFFFFFFFFFFFF + 1e-12) ** (1 / self::weight($g)))->values();
        $picked = $pool->take($need);
        if ($picked->count() < $need) {
            $picked = $picked->merge($this->listByAi($site, $need - $picked->count(), $have->keys()->merge($picked->pluck('key'))->all()));
        }

        $added = collect();
        $sort = (int) $site->entries()->where('collection', 'game')->max('sort') + 1;
        foreach ($picked->values() as $i => $game) {
            $slug = Str::limit(Str::slug($game->title), 100, '');
            if ($slug === '' || $site->entries()->where('collection', 'game')->where('slug', $slug)->exists()) {
                continue;
            }
            $added->push($site->entries()->create([
                'collection' => 'game', 'slug' => $slug, 'title' => $game->title, 'summary' => null,
                'data' => array_filter((array) $game->data + ['tags' => $this->tags($seed, $game->key, $i)], fn ($v) => filled($v)),
                'image' => $game->image, 'sort' => $sort + $i, 'source' => 'library',
            ]));
        }

        return $added;
    }

    /**
     * Library games carry their words (themes, mechanics, series, volatility) in the language they
     * were collected in. Each site shows them in its own language: translated once per language and
     * kept on the library row (data.i18n.<lang>), so the next site in that language costs nothing.
     *
     * @return int games now in the site's language
     */
    public function localize(Site $site): int
    {
        $lang = $site->language();
        $entries = $site->entries()->where('collection', 'game')->where('source', 'library')->get()
            ->filter(fn (Entry $e) => ($e->data['_lang'] ?? null) !== $lang);
        if ($entries->isEmpty()) {
            return 0;
        }
        $rows = LibraryGame::whereIn('key', $entries->map(fn ($e) => LibraryGame::keyFor($e->title))->unique()->values())->get()->keyBy('key');
        $done = 0;
        $todo = [];
        foreach ($entries as $entry) {
            $row = $rows[LibraryGame::keyFor($entry->title)] ?? null;
            $source = array_filter(array_intersect_key($row ? (array) $row->data : (array) $entry->data, array_flip(self::TEXT_FIELDS)), fn ($v) => filled($v));
            $cached = $row ? ($row->data['i18n'][$lang] ?? null) : null;
            if ($source === [] || is_array($cached)) {
                $this->applyWords($entry, $source, (array) $cached, $lang);
                $done++;
            } else {
                $todo[$entry->slug] = ['entry' => $entry, 'row' => $row, 'source' => $source];
            }
        }
        foreach (array_chunk($todo, 25, true) as $chunk) {
            try {
                $res = (array) $this->ai->prompt(PromptType::GameTranslate, [
                    'games' => json_encode(array_map(fn ($t) => ['title' => $t['entry']->title] + $t['source'], $chunk), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ], $site)->json();
            } catch (Throwable) {
                $res = [];
            }
            foreach ($chunk as $slug => $t) {
                $words = $this->cleanWords($t['source'], (array) ($res[$slug] ?? []), $lang);
                if ($words === null) {
                    // Not translated this time: hide the foreign words until the next run translates them.
                    $this->applyWords($t['entry'], $t['source'], [], $lang, final: false);

                    continue;
                }
                if ($t['row']) {
                    $data = (array) $t['row']->data;
                    $data['i18n'][$lang] = $words;
                    $t['row']->update(['data' => $data]);
                }
                $this->applyWords($t['entry'], $t['source'], $words, $lang);
                $done++;
            }
        }

        return $done;
    }

    /**
     * The translated words when every field came back in the site's language, else null.
     *
     * @return array<string, mixed>|null
     */
    protected function cleanWords(array $source, array $answer, string $lang): ?array
    {
        $out = [];
        foreach ($source as $field => $value) {
            $got = $answer[$field] ?? null;
            if (is_array($value)) {
                $got = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? Str::limit(trim(strip_tags((string) $v)), 40, '') : '', (array) $got), 'strlen'));
                $text = implode(' ', $got);
            } else {
                $got = is_scalar($got) ? Str::limit(trim(strip_tags((string) $got)), 60, '') : '';
                $text = $got;
            }
            if ($got === '' || $got === [] || ! LanguageDetector::matches($text, $lang)) {
                return null;
            }
            $out[$field] = $got;
        }

        return $out;
    }

    /** Puts the site-language words on the entry; source words that are not in the site's language are left out. */
    protected function applyWords(Entry $entry, array $source, array $words, string $lang, bool $final = true): void
    {
        $data = (array) $entry->data;
        foreach (self::TEXT_FIELDS as $field) {
            $value = $words[$field] ?? $source[$field] ?? null;
            $text = is_array($value) ? implode(' ', array_filter($value, 'is_scalar')) : (string) $value;
            if (blank($value) || ! LanguageDetector::matches($text, $lang)) {
                unset($data[$field]);
            } else {
                $data[$field] = $value;
            }
        }
        if ($final) {
            $data['_lang'] = $lang;
        } else {
            unset($data['_lang']);
        }
        if ($data !== (array) $entry->data) {
            $entry->update(['data' => $data]);
        }
    }

    /**
     * Real games popular in the site's market, listed by the AI (names, providers, parameters), kept
     * in the library for the next sites.
     *
     * @param  array<int, string>  $exclude  library keys the site already has
     * @return Collection<int, LibraryGame>
     */
    public function listByAi(Site $site, int $count, array $exclude = []): Collection
    {
        try {
            $res = $this->ai->prompt(PromptType::GameCatalog, [
                'count' => min(40, $count + 6),
                'exclude' => implode(', ', array_slice(LibraryGame::whereIn('key', $exclude)->pluck('title')->all(), 0, 80)) ?: 'none',
                'game_types' => SiteDataGenerator::vocabulary('game_types'),
                'game_themes' => SiteDataGenerator::vocabulary('game_themes'),
            ], $site)->json();
        } catch (Throwable $e) {
            return collect();
        }
        $exclude = array_flip($exclude);
        $out = collect();
        foreach (array_filter((array) ($res['games'] ?? []), 'is_array') as $item) {
            $title = Str::limit(trim(strip_tags((string) ($item['title'] ?? ''))), 120, '');
            $key = LibraryGame::keyFor($title);
            if ($title === '' || mb_strlen($key) < 3 || isset($exclude[$key]) || $out->contains('key', $key)) {
                continue;
            }
            $data = array_intersect_key($this->data->cleanData('game', $item, ''), array_flip(self::SHARED));
            $row = LibraryGame::firstOrCreate(['key' => $key], ['title' => $title, 'provider' => $data['provider'] ?? null, 'data' => $data, 'source' => 'ai', 'site_id' => $site->id, 'is_active' => true]);
            if ($row->is_active) {
                $out->push($row);
            }
            if ($out->count() >= $count) {
                break;
            }
        }

        return $out;
    }

    /** How many games a library-only site lists: its own number within config game_site.library_games. */
    public static function siteCount(Site $site): int
    {
        [$min, $max] = (array) config('game_site.library_games', [20, 40]) + [20, 40];

        return $min + hexdec(substr(md5('games|'.($site->domain_id ?: $site->id)), 0, 8)) % max(1, $max - $min + 1);
    }

    /** Draw weight: plays ("42.1K", "1.2M") count most, then a cover and parameters. */
    public static function weight(LibraryGame $game): float
    {
        $plays = (string) ($game->data['plays'] ?? '');
        $n = preg_match('/([\d.,]+)\s*([kKmM万]?)/u', $plays, $m) ? (float) str_replace(',', '', $m[1]) * (['k' => 1e3, 'K' => 1e3, 'm' => 1e6, 'M' => 1e6, '万' => 1e4][$m[2]] ?? 1) : 0;

        return 1 + log10(1 + $n) + ($game->image ? 2 : 0) + (filled($game->data['rtp'] ?? null) ? 0.5 : 0);
    }

    /** Site tags for a drawn game, so the hot / new / featured lists of the site are not empty. */
    protected function tags(string $seed, string $key, int $index): array
    {
        $roll = hexdec(substr(md5($seed.'|tag|'.$key), 0, 4)) % 100;

        return array_values(array_filter([
            $index < 6 || $roll < 25 ? 'hot' : null,
            $roll >= 25 && $roll < 45 ? 'new' : null,
            $roll >= 45 && $roll < 60 ? 'featured' : null,
            $roll >= 60 && $roll < 75 ? 'classic' : null,
        ]));
    }
}
