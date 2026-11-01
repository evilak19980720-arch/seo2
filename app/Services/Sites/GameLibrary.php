<?php

namespace App\Services\Sites;

use App\Enums\PromptType;
use App\Models\Entry;
use App\Models\LibraryGame;
use App\Models\Site;
use App\Services\Ai\AiManager;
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

    public function __construct(protected AiManager $ai, protected SiteDataGenerator $data) {}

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
            if ($row->source === 'manual') {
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
        $pool = LibraryGame::where('is_active', true)->get()->reject(fn ($g) => isset($have[$g->key]))
            ->sortBy(fn ($g) => [$g->image ? 0 : 1, md5($seed.'|'.$g->key)])->values();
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
