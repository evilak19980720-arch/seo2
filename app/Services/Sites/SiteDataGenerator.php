<?php

namespace App\Services\Sites;

use App\Enums\PromptType;
use App\Models\Entry;
use App\Models\GoneUrl;
use App\Models\Site;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiResponse;
use App\Services\Content\LanguageDetector;
use App\Services\Content\LanguageFixer;
use App\Services\Content\SeoRules;
use App\Services\Render\HtmlSanitizer;
use App\Services\Render\SeoHead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fills a pool site's data (games, providers, promotions, events, notices,
 * news) from the reference site's pages and the brand profile: one call
 * lists the items with their facts, then detail copy is written in small
 * batches. Figures survive only when the sources state them; entries edited
 * by hand are never overwritten.
 */
class SiteDataGenerator
{
    /** Data fields kept per collection (anything else the model returns is dropped). */
    public const FIELDS = [
        'game' => ['provider', 'themes', 'mechanics', 'tags', 'types', 'theme_keys', 'devices', 'demo', 'rtp', 'volatility', 'max_win', 'paylines', 'reels', 'min_bet', 'max_bet', 'release_date', 'series'],
        'provider' => ['country', 'founded'],
        'promotion' => ['tags', 'reward', 'requirement', 'starts_at', 'ends_at', 'status'],
        'event' => ['tags', 'reward', 'requirement', 'starts_at', 'ends_at', 'status'],
        'notice' => ['date', 'tags'],
        'news' => ['date', 'tags'],
    ];

    public const TAGS = [
        'game' => ['hot', 'new', 'classic', 'featured', 'upcoming'],
        'promotion' => ['new_user', 'regular', 'festival', 'featured', 'anniversary', 'app', 'invite'],
        'event' => ['featured', 'launch', 'anniversary', 'festival', 'community', 'quiz', 'creative', 'collab', 'live', 'offline'],
        'notice' => ['maintenance', 'game_maintenance', 'rules', 'restored', 'new_game', 'removed', 'game_update', 'policy', 'channels'],
        'news' => ['brand', 'new_games', 'features', 'updates', 'partners', 'editorial', 'monthly', 'community'],
    ];

    /** Fields that are figures: kept only when every number in them appears in the sources. */
    public const FIGURES = ['rtp', 'max_win', 'paylines', 'reels', 'min_bet', 'max_bet', 'reward', 'requirement', 'founded'];

    public const DATES = ['release_date', 'starts_at', 'ends_at', 'date'];

    /** Game parameters the AI may fill from what is known about the game when the sources give none. */
    public const GAME_FIGURES = ['rtp', 'volatility', 'max_win', 'paylines', 'reels', 'min_bet', 'max_bet'];

    /** Game fields a detail page should show; missing ones are asked for again while the copy is written. */
    public const GAME_DETAILS = ['provider', 'rtp', 'volatility', 'max_win', 'paylines', 'reels', 'min_bet', 'max_bet', 'devices', 'mechanics', 'release_date'];

    /** A plausible game parameter in a tidy form, or null (an RTP of 120 % or 12 reels is a mistake, not a fact). */
    public static function gameFigure(string $field, string $value): ?string
    {
        $value = trim($value);
        $number = preg_match('/\d+(?:[.,]\d+)?/', $value, $m) ? (float) str_replace(',', '.', $m[0]) : null;

        return match ($field) {
            'rtp' => $number !== null && $number >= 80 && $number <= 99.9 ? rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.').'%' : null,
            'reels' => $number !== null && $number >= 1 && $number <= 8 && $number == (int) $number ? $value : null,
            'paylines' => $number !== null && $number >= 1 && $number <= 200000 ? $value : null,
            'max_win', 'min_bet', 'max_bet' => $number !== null && $number > 0 ? $value : null,
            'volatility' => mb_strlen($value) <= 30 && ! preg_match('/^(n\/?a|unknown|none|-)$/i', $value) ? $value : null,
            default => $value,
        };
    }

    public const MAX_ITEMS = ['game' => 30, 'provider' => 12, 'promotion' => 12, 'event' => 12, 'notice' => 12, 'news' => 12];

    /** @var array<int, string> what happened, for the task log */
    public array $notes = [];

    public function __construct(protected AiManager $ai, protected ReferenceImageImporter $images) {}

    /**
     * The reference as one text for the model: each page's text, then the
     * image tiles, numbered (#id | name | text next to the picture). The
     * tiles have their own share of the room so a long page text never cuts
     * them off; the model names a tile by its number, never by URL.
     *
     * @param  array<int, array>  $pages  home first, then the crawled inner pages
     * @param  Collection|null  $tiles  numbered tiles (self::tiles); the pages' own cards otherwise
     */
    public static function digest(array $pages, int $limit = 24_000, ?Collection $tiles = null): string
    {
        if ($pages === [] && ! $tiles?->isNotEmpty()) {
            return 'none';
        }
        $tiles ??= self::tiles(collect($pages)->flatMap(fn ($p) => $p['cards'] ?? []));
        $list = $tiles->isNotEmpty()
            ? "### TILES (#id | name | text next to the picture)\n".Str::limit($tiles->map(fn ($c, $i) => '#'.($i + 1).' | '.$c['name'].(empty($c['text']) ? '' : ' | '.Str::limit(preg_replace('/\s+/u', ' ', $c['text']), 120)))->implode("\n"), (int) ($limit * 0.4), '')
            : '';
        $out = '';
        $room = $limit - mb_strlen($list) - 10;
        $share = $pages === [] ? 0 : (int) max(1200, $room / count($pages));
        foreach ($pages as $page) {
            $text = trim((string) ($page['content'] ?? ''));
            if ($text === '') {
                continue;
            }
            $out .= '### '.trim(($page['label'] ?? '').' – '.($page['title'] ?? ''), ' –').' ('.$page['url'].")\n".Str::limit($text, $share)."\n\n";
        }

        return trim(Str::limit(trim($out), max(0, $room))."\n\n".$list) ?: 'none';
    }

    /**
     * Tiles with a picture, one per name, in a fixed order: the number the
     * model gives back (#1, #2…) is the position here plus one.
     *
     * @return Collection<int, array>
     */
    public static function tiles(Collection $cards): Collection
    {
        return $cards->filter(fn ($c) => filled($c['name'] ?? null) && filled($c['image'] ?? null))
            ->unique(fn ($c) => SeoRules::normalize((string) $c['name']))->take(150)->values();
    }

    /**
     * @param  array<int, array>  $pages  reference pages (home first) or []
     * @return int entries saved
     */
    public function generate(Site $site, string $facts, array $pages, string $features): int
    {
        $this->usedImages = [];
        $this->notes = [];
        $type = $site->typeConfig();
        $collections = array_values(array_filter(SiteStructure::collections($type), fn ($c) => SiteStructure::owner($type, $c) !== null));
        if ($collections === []) {
            return 0;
        }

        // Cards collected with their stored pictures (ReferenceLibrary) first; the crawl's own cards otherwise.
        $library = ReferenceLibrary::cards($site);
        $tiles = self::tiles($library->isNotEmpty() ? $library : collect($pages)->flatMap(fn ($p) => $p['cards'] ?? []));
        // Games always come from the admin's game library, never from the reference site.
        $hasGames = in_array('game', $collections, true);
        $collections = array_values(array_diff($collections, ['game']));
        if ($collections === []) {
            $added = $this->topUpGames($site);
            $this->writeSections($site, $this->needingCopy($site, $added), $facts, $pages, $features);
            $this->finishGames($site, $hasGames);

            return $added->count();
        }

        try {
            $res = $this->ai->prompt(PromptType::SiteData, [
                'brand' => $site->brandProfile?->toPromptContext() ?? "Product: {$site->product_name}",
                'reference_url' => $site->reference_url ?: 'none',
                'reference' => self::digest($pages, 24_000, $tiles),
                'collections' => implode(', ', $collections),
                'max_items' => max(self::MAX_ITEMS),
                'site_features' => $features,
                'game_types' => self::vocabulary('game_types'),
                'game_themes' => self::vocabulary('game_themes'),
            ], $site)->json();
        } catch (Throwable $e) {
            $this->notes[] = '站点数据生成失败：'.Str::limit($e->getMessage(), 150);
            // The site's games still come from the game library (or the AI list) rather than an empty game centre.
            $added = $hasGames ? $this->topUpGames($site) : collect();
            $this->writeSections($site, $this->needingCopy($site, $added), $facts, $pages, $features);
            $this->finishGames($site, $hasGames);

            return $added->count();
        }

        $known = $tiles->pluck('image')->merge(collect($pages)->flatMap(fn ($p) => array_column($p['images'] ?? [], 'url')))->filter()->flip();
        $saved = collect();
        foreach ($collections as $collection) {
            $items = is_array($res[$collection] ?? null) ? $res[$collection] : [];
            $kept = $this->saveCollection($site, $collection, $items, $facts, $tiles, $known);
            $saved = $saved->merge($kept);
            $this->notes[] = ($type['collections'][$collection]['label'] ?? $collection).'：'.$kept->count().' 条';
        }

        if ($hasGames) {
            $saved = $saved->merge($this->topUpGames($site));
        }

        $this->writeSections($site, $this->needingCopy($site, $saved), $facts, $pages, $features);
        $this->finishGames($site, $hasGames);

        return $saved->count();
    }

    /**
     * After the copy is written (its answers may add game words): words still in the library's language are
     * translated once more, and anything left that is not in the site's language is removed.
     */
    protected function finishGames(Site $site, bool $hasGames): void
    {
        if (! $hasGames) {
            return;
        }
        $library = app(GameLibrary::class);
        $library->localize($site);
        $library->scrub($site);
    }

    /**
     * Entries to write copy for: the ones just saved, plus library games kept from an earlier
     * generation that still have no summary or no sections (a failed or skipped write).
     *
     * @return Collection<int, Entry>
     */
    protected function needingCopy(Site $site, Collection $saved): Collection
    {
        $kept = $site->entries()->where('source', 'library')->where('collection', 'game')->get()
            ->filter(fn (Entry $e) => blank($e->summary) || empty($e->sections));

        return $saved->merge($kept)->filter(fn (Entry $e) => $e->source !== 'manual')->unique('id')->values();
    }

    /**
     * The site's games, drawn from the admin's game library (each site its own number, 20–40 by
     * default, and its own mix). Reference-site games are not used and do not join the library.
     *
     * @return Collection<int, Entry> games and providers added
     */
    protected function topUpGames(Site $site): Collection
    {
        $library = app(GameLibrary::class);
        $count = $site->entries()->where('collection', 'game')->count();
        $target = GameLibrary::siteCount($site);
        if ($count >= $target) {
            $library->localize($site);

            return collect();
        }
        $added = $library->fill($site, $target - $count);
        $providers = $library->fillProviders($site);
        $library->localize($site);
        $this->notes[] = '从游戏库抽取游戏 '.$added->count().' 款'.($providers->isNotEmpty() ? '，厂商 '.$providers->count().' 家' : '')
            .($count + $added->count() < $target ? '（游戏库可用的游戏不够 '.$target.' 款，请在「游戏库」补充）' : '');

        return $added->merge($providers);
    }

    /** @return Collection<int, Entry> */
    protected function saveCollection(Site $site, string $collection, array $items, string $facts, Collection $tiles, Collection $known): Collection
    {
        $factsLower = mb_strtolower($facts);
        $kept = collect();
        $slugs = [];
        $items = array_values(array_slice(array_filter($items, 'is_array'), 0, self::MAX_ITEMS[$collection]));
        // Game and provider titles are names; every other title (promotions, events, notices, news) is
        // copy and must be in the site's language, and so must its address.
        $retitled = [];
        if (! in_array($collection, ['game', 'provider'], true) && $items !== []) {
            $titles = array_map(fn ($item) => Str::limit(trim(strip_tags((string) ($item['title'] ?? ''))), 120, ''), $items);
            $fixed = app(LanguageFixer::class)->fix($site, $titles);
            foreach ($fixed as $i => $title) {
                if ($title !== $titles[$i] && trim($title) !== '') {
                    $items[$i]['title'] = $title;
                    $retitled[$i] = true;
                }
            }
        }
        foreach ($items as $i => $item) {
            $title = Str::limit(trim(strip_tags((string) ($item['title'] ?? ''))), 120, '');
            $slug = (isset($retitled[$i]) ? '' : Str::slug((string) ($item['slug'] ?? ''))) ?: Str::slug($title);
            if ($title === '' || $slug === '' || isset($slugs[$slug])) {
                continue;
            }
            $slugs[$slug] = true;
            $slug = Str::limit($slug, 100, '');

            $existing = $site->entries()->where('collection', $collection)->where('slug', $slug)->first();
            if ($existing?->source === 'manual') {
                $kept->push($existing);

                continue;
            }

            // Titles are names and may stay as they are; copy in another language is dropped.
            $summary = SeoHead::limit(SeoRules::stripClaims(trim(strip_tags((string) ($item['summary'] ?? ''))), $facts), 300);
            $entry = $site->entries()->updateOrCreate(['collection' => $collection, 'slug' => $slug], [
                'title' => $title,
                'summary' => $summary !== '' && LanguageDetector::matches($summary, $site->language()) ? $summary : null,
                'data' => $this->cleanData($collection, $item, $factsLower),
                // With reference pictures on, a picture that no longer proves to match is dropped rather than kept.
                'image' => $site->reference_import_images ? $this->image($site, $title, (string) ($item['image'] ?? ''), $tiles, $known, $item['tile'] ?? null) : $existing?->image,
                'sort' => $i,
                'source' => 'ai',
            ]);
            $kept->push($entry);
        }

        // Items the new data no longer has: removed (a launched site answers 410 for their pages).
        $stale = $site->entries()->where('collection', $collection)->where('source', 'ai')->whereNotIn('id', $kept->pluck('id'))->get();
        foreach ($stale as $old) {
            if ($site->launched_at && ($owner = SiteStructure::owner($site->typeConfig(), $collection)) && ($page = $site->pages()->where('type', $owner)->first())) {
                GoneUrl::firstOrCreate(['host' => $site->domain->name, 'path' => UrlScheme::entryPath($site, $collection, (string) $page->slug, $old->slug)]);
            }
            $old->delete();
        }

        return $kept;
    }

    /**
     * The reference picture of an item: same name, one name inside the other
     * ("Bônus de boas-vindas" / "Bônus de boas-vindas 100%"), or most words in
     * common (names and the text next to the picture both count).
     */
    public function matchTile(string $title, Collection $tiles): ?array
    {
        $norm = SeoRules::normalize($title);
        $words = fn (string $s) => collect(preg_split('/[^\p{L}\p{N}]+/u', SeoRules::normalize($s)))->filter(fn ($w) => mb_strlen($w) >= 3)->unique();
        $mine = $words($title);
        $best = null;
        $bestScore = 0.0;
        foreach ($tiles as $tile) {
            if (empty($tile['image'])) {
                continue;
            }
            $name = SeoRules::normalize((string) $tile['name']);
            if ($name === $norm) {
                return $tile;
            }
            $score = mb_strlen($norm) >= 4 && mb_strlen($name) >= 4 && (str_contains($name, $norm) || str_contains($norm, $name)) ? 0.9 : 0.0;
            if ($mine->isNotEmpty()) {
                $theirs = $words($tile['name'].' '.($tile['text'] ?? ''));
                $score = max($score, $mine->intersect($theirs)->count() / $mine->count() * 0.85);
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$tile, $score];
            }
        }

        return $bestScore >= 0.6 ? $best : null;
    }

    public function cleanData(string $collection, array $item, string $factsLower): array
    {
        $data = [];
        foreach (self::FIELDS[$collection] ?? [] as $field) {
            $value = $item[$field] ?? null;
            if ($field === 'demo') {
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    $data['demo'] = true;
                }

                continue;
            }
            if (in_array($field, ['tags', 'themes', 'mechanics', 'types', 'theme_keys', 'devices'], true)) {
                $list = collect(is_array($value) ? $value : explode(',', (string) $value))
                    ->filter(fn ($v) => is_string($v))->map(fn ($v) => Str::limit(trim(strip_tags($v)), 30, ''))->filter()->unique();
                // Category keys come from fixed vocabularies so lists and filters can match them.
                $allowed = match ($field) {
                    'tags' => self::TAGS[$collection] ?? [],
                    'types' => array_keys((array) config('game_site.game_types')),
                    'theme_keys' => array_keys((array) config('game_site.game_themes')),
                    'devices' => ['mobile', 'desktop', 'tablet'],
                    default => null,
                };
                if ($allowed !== null) {
                    $list = $list->map(fn ($v) => Str::snake(mb_strtolower($v)))->intersect($allowed);
                }
                if ($list->isNotEmpty()) {
                    $data[$field] = $list->take(6)->values()->all();
                }

                continue;
            }
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $value = Str::limit(trim(strip_tags((string) $value)), 80, '');
            if (in_array($field, self::DATES, true)) {
                // A bare year ("2013") would parse as today's date at 20:13: it is the release year instead.
                if (preg_match('/^\s*((?:19|20)\d{2})\s*$/', $value, $year)) {
                    if ($field === 'release_date' && (int) $year[1] <= now()->year + 1) {
                        $data['release_year'] = $year[1];
                    }

                    continue;
                }
                if (! preg_match('/\d{1,4}[-\/.年]\s*\d{1,2}|[a-z]{3,}\.?\s+\d{1,2}|\d{1,2}\s+[a-z]{3,}/iu', $value)) {
                    continue;
                }
                $date = rescue(fn () => Carbon::parse($value), null, false);
                if ($date && $date->year >= 1990 && $date->year <= now()->year + 2) {
                    $data[$field] = $date->toDateString();
                }

                continue;
            }
            if ($field === 'status') {
                if (in_array($value, ['upcoming', 'ongoing', 'ended'], true)) {
                    $data[$field] = $value;
                }

                continue;
            }
            // Game parameters may come from what is publicly known about the game (or the AI's best reading of
            // it) when the sources say nothing; they only have to be plausible. Other figures (offer amounts,
            // requirements…) are kept only when the sources state each of their numbers.
            if ($collection === 'game' && in_array($field, self::GAME_FIGURES, true)) {
                if (($value = self::gameFigure($field, $value)) !== null) {
                    $data[$field] = $value;
                }

                continue;
            }
            if (in_array($field, self::FIGURES, true) && preg_match_all('/\d+(?:[.,]\d+)?/', $value, $m)
                && collect($m[0])->contains(fn ($n) => ! str_contains($factsLower, $n) && ! str_contains($factsLower, strtr($n, '.,', ',.')))) {
                continue;
            }
            $data[$field] = $value;
        }
        if (! empty($item['featured']) && $collection === 'promotion') {
            $data['featured'] = true;
        }

        return $data;
    }

    /** Picture URLs already given to an item of this run: one picture never stands for two items. */
    protected array $usedImages = [];

    /**
     * The item's picture, only when it provably shows this item: the tile
     * the model numbered when its name matches the item, then the reference
     * tile with the same name; the URL the model picked only
     * when its tile carries a matching name, or its file name spells the
     * item's name. Otherwise none (a picture of another game is worse than
     * none).
     */
    protected function image(Site $site, string $title, string $url, Collection $tiles, Collection $known, mixed $tile = null): ?string
    {
        if (! $site->reference_import_images) {
            return null;
        }
        $free = $tiles->reject(fn ($t) => isset($this->usedImages[$t['image'] ?? '']));
        $id = is_numeric(ltrim((string) $tile, '#')) ? (int) ltrim((string) $tile, '#') : 0;
        // "Bônus Galaxy" for the reference's "Bônus RefCasino": the brand swapped in is no part of the item's name.
        $plain = trim(preg_replace('/\s+/u', ' ', str_ireplace((string) $site->product_name, '', $title)), " \t-–:|");
        $names = array_unique(array_filter([$title, mb_strlen($plain) >= 4 ? $plain : null]));
        $match = function (Collection $among) use ($names) {
            foreach ($names as $name) {
                if ($tile = $this->matchTile($name, $among)) {
                    return $tile;
                }
            }

            return null;
        };
        $byName = ($id > 0 && $free->has($id - 1) ? $match(collect([$free->get($id - 1)])) : null) ?? $match($free);
        if ($byName) {
            $url = (string) $byName['image'];
        } elseif ($url === '' || ! $known->has($url) || isset($this->usedImages[$url]) || ! $this->urlShows($url, $title, $tiles)) {
            return null;
        }
        $this->usedImages[$url] = true;
        // Already uploaded with its card: no second download.
        $stored = $tiles->firstWhere('image', $url)['path'] ?? null;

        return $stored ?: rescue(fn () => $this->images->store($site, $url), null, false);
    }

    /** Whether a picture URL belongs to the item: its tile is named like the item, or its file name spells the name. */
    public function urlShows(string $url, string $title, Collection $tiles): bool
    {
        $owners = $tiles->where('image', $url);
        if ($owners->isNotEmpty()) {
            return $this->matchTile($title, $owners) !== null;
        }
        $file = Str::slug(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME));
        $name = Str::slug($title);

        return mb_strlen($name) >= 4 && str_contains(str_replace('-', '', $file), str_replace('-', '', $name));
    }

    /**
     * Detail copy, six items per call, with the reference text that mentions
     * each item. Items that come back thin (a detail page of a heading and a
     * line) are asked once more, told to use the reference to fill them.
     */
    protected function writeSections(Site $site, Collection $entries, string $facts, array $pages, string $features): void
    {
        // All batches go out at the same time (up to the provider's concurrency limit), not one after another.
        [$written, $thin] = $this->writeBatches($site, $entries->chunk(6)->all(), $facts, $pages, $features);
        $batches = $thin->chunk(6)->all();
        $before = $thin->mapWithKeys(fn ($e) => [$e->slug => SeoRules::wordCount((array) $e->sections)])->all();
        [$filled] = $batches === [] ? [0] : $this->writeBatches($site, $batches, $facts, $pages, $features, $before);
        $this->notes[] = "详情页文案：{$written} 条".($thin->isNotEmpty() ? "，{$thin->count()} 条偏短已补写 {$filled} 条" : '');
    }

    /**
     * One call per batch, all sent together. With $words (slug => words so far) the items are
     * a second attempt: the feedback asks for full sections, and an answer
     * only replaces the first one when it is longer.
     *
     * @param  array<int, Collection>  $batches
     * @return array{0: int, 1: Collection} items written, items still thin
     */
    protected function writeBatches(Site $site, array $batches, string $facts, array $pages, string $features, ?array $words = null): array
    {
        $vars = array_map(fn (Collection $batch) => $this->batchVars($site, $batch, $pages, $features, $words), $batches);
        $answers = $vars === [] ? [] : $this->ai->promptMany(PromptType::EntryContent, $vars, $site);
        $written = 0;
        $thin = collect();
        foreach ($batches as $i => $batch) {
            $answer = $answers[$i] ?? null;
            if (! $answer instanceof AiResponse) {
                $thin = $thin->merge($words === null ? $batch : collect());

                continue;
            }
            try {
                $res = (array) ($answer->json()['items'] ?? []);
            } catch (Throwable) {
                $thin = $thin->merge($words === null ? $batch : collect());

                continue;
            }
            [$done, $short] = $this->applyBatch($site, $batch, $res, $facts, $words);
            $written += $done;
            $thin = $thin->merge($short);
        }

        return [$written, $thin];
    }

    /** The prompt variables for one batch of entries. */
    protected function batchVars(Site $site, Collection $batch, array $pages, string $features, ?array $words): array
    {
        $definitions = $site->typeConfig()['collections'] ?? [];
        $items = [];
        $reference = '';
        foreach ($batch as $entry) {
            $items[$entry->slug] = array_filter([
                'collection' => $entry->collection,
                'title' => $entry->title,
                'summary' => $entry->summary,
                // Pictures and stored translations are of no use to the writer; a library game's long description is background.
                'data' => array_diff_key((array) $entry->data, array_flip(['images', 'i18n', '_lang', 'description', 'plays'])) ?: null,
                'background' => is_string($entry->get('description')) ? Str::limit($entry->get('description'), 800) : null,
                'sections' => collect($definitions[$entry->collection]['sections'] ?? [])->mapWithKeys(fn ($s) => [$s['key'] => $s['topic'].(empty($s['source']) ? '' : ' [sources only]')])->all(),
                // Missing game details are written with the copy: what is known about the game, else the best reading of it.
                'missing_data' => $entry->collection === 'game' ? (array_values(array_filter(self::GAME_DETAILS, fn ($f) => blank($entry->get($f)) && ! ($f === 'release_date' && filled($entry->get('release_year'))))) ?: null) : null,
                'feedback' => $words !== null ? 'The first answer was too thin ('.($words[$entry->slug] ?? 0).' words). Write every section you can support, 80-220 words each, using the reference text, the item data and the brand profile for real details; at least '.SeoRules::THIN_WORDS.' words in all.' : null,
            ]);
            $reference .= self::mentions($pages, $entry->title);
        }

        return [
            'brand' => $site->brandProfile?->toPromptContext() ?? "Product: {$site->product_name}",
            'reference' => Str::limit($reference, 8000) ?: 'none',
            'items' => json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'site_features' => $features,
        ];
    }

    /**
     * Saves one batch's answer.
     *
     * @return array{0: int, 1: Collection} items written, items still thin
     */
    protected function applyBatch(Site $site, Collection $batch, array $res, string $facts, ?array $words = null): array
    {
        $definitions = $site->typeConfig()['collections'] ?? [];
        $written = 0;
        $thin = collect();
        foreach ($batch as $entry) {
            $sections = [];
            foreach ($definitions[$entry->collection]['sections'] ?? [] as $def) {
                $section = $res[$entry->slug][$def['key']] ?? null;
                if (! is_array($section) || ! is_string($section['html'] ?? null)) {
                    continue;
                }
                $html = SeoRules::stripClaimsHtml(HtmlSanitizer::clean($section['html']), $facts);
                $heading = Str::limit(trim(strip_tags((string) ($section['heading'] ?? ''))), 120, '');
                if (trim(strip_tags($html)) !== '' && LanguageDetector::matches($heading.' '.strip_tags($html), $site->language())) {
                    $sections[$def['key']] = ['heading' => $heading ?: null, 'html' => $html];
                }
            }
            $summary = Str::limit(trim(strip_tags((string) ($res[$entry->slug]['_summary'] ?? ''))), 220, '');
            if (blank($entry->summary) && $summary !== '' && LanguageDetector::matches($summary, $site->language())) {
                $entry->update(['summary' => SeoRules::stripClaims($summary, $facts)]);
            }
            if ($entry->collection === 'game' && is_array($res[$entry->slug]['_data'] ?? null)) {
                $this->fillGameData($entry, $res[$entry->slug]['_data']);
            }
            $count = SeoRules::wordCount($sections);
            if ($sections !== [] && ($words === null || $count > ($words[$entry->slug] ?? 0))) {
                $entry->update(['sections' => $sections]);
                $written++;
            }
            if ($count < SeoRules::THIN_WORDS && ! empty($definitions[$entry->collection]['sections'])) {
                $thin->push($entry);
            }
        }

        return [$written, $thin];
    }

    /** Adds the game details the copy call returned for fields still empty (data from the sources always wins). */
    protected function fillGameData(Entry $entry, array $answer): void
    {
        $data = (array) $entry->data;
        $clean = $this->cleanData('game', array_intersect_key($answer, array_flip(self::GAME_DETAILS)), '');
        foreach ($clean as $field => $value) {
            if (blank($data[$field] ?? null)) {
                $data[$field] = $value;
            }
        }
        if ($data !== (array) $entry->data) {
            $entry->update(['data' => $data]);
        }
    }

    /** "key = label" list of a game vocabulary for the prompt. */
    public static function vocabulary(string $name): string
    {
        return collect((array) config("game_site.{$name}"))->map(fn ($label, $key) => "{$key} = {$label}")->implode('; ');
    }

    /** Lines of the reference pages around mentions of a name. */
    public static function mentions(array $pages, string $name): string
    {
        $out = '';
        foreach ($pages as $page) {
            $text = (string) ($page['content'] ?? '');
            $pos = mb_stripos($text, $name);
            if ($pos !== false) {
                $out .= '['.$page['url'].'] '.mb_substr($text, max(0, $pos - 200), 1200)."\n";
            }
        }

        return $out;
    }
}
