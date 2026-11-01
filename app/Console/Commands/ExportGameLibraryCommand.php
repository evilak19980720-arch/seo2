<?php

namespace App\Console\Commands;

use App\Models\LibraryGame;
use App\Models\LibraryProvider;
use App\Support\Media;
use Illuminate\Console\Command;

/**
 * Writes the game library (games, providers, pictures as WebP data URIs or, with
 * --paths, as their OSS paths, cached translations) in the games:import format, e.g. as database/data/game-library.json.gz
 * so fresh installs start with it.
 */
class ExportGameLibraryCommand extends Command
{
    protected $signature = 'games:export
        {file=database/data/game-library.json.gz : output path (.gz is compressed)}
        {--max-width=720 : pictures wider than this are scaled down}
        {--quality=78 : WebP quality}
        {--paths : keep pictures as their storage paths (installs that share the same OSS bucket) instead of embedding them}';

    protected $description = '把游戏库（游戏、厂商、图片、已翻译的词）导出为可导入的 JSON';

    public function handle(): int
    {
        @ini_set('memory_limit', '2048M');
        $pictures = 0;
        $picture = function (?string $path) use (&$pictures): ?string {
            if ($path && $this->option('paths')) {
                $pictures++;

                return $path;
            }
            $binary = $path ? Media::get($path) : null;
            if (! $binary) {
                return null;
            }
            $pictures++;

            return $this->shrink($binary);
        };

        $providers = LibraryProvider::orderBy('name')->get()->map(fn (LibraryProvider $p) => array_filter([
            'name' => $p->name,
            'founded' => $p->data['founded'] ?? null,
            'owner' => $p->data['owner'] ?? null,
            'games' => $p->data['games'] ?? null,
            'logo' => $picture($p->logo),
        ]))->values();

        $games = LibraryGame::where('is_active', true)->orderBy('title')->get()->map(function (LibraryGame $g) use ($picture) {
            $data = (array) $g->data;

            return array_filter([
                'title' => $g->title,
                'provider' => $g->provider,
                'cover' => $picture($g->image),
                'screenshots' => array_values(array_filter(array_map($picture, array_slice((array) ($data['images'] ?? []), 0, 4)))) ?: null,
                // Everything else (parameters, words, translations) as stored.
                'data' => array_diff_key($data, ['images' => true]) ?: null,
            ]);
        })->values();

        $json = json_encode(['source' => 'export', 'exported_at' => now()->toIso8601String(), 'providers' => $providers, 'games' => $games],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file = (string) $this->argument('file');
        $file = str_starts_with($file, '/') ? $file : base_path($file);
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, str_ends_with($file, '.gz') ? gzencode($json, 9) : $json);

        $this->info(sprintf('导出完成：游戏 %d 款，厂商 %d 家，图片 %d 张 → %s（%.1f MB）', $games->count(), $providers->count(), $pictures, $file, filesize($file) / 1048576));

        return self::SUCCESS;
    }

    /** WebP data URI, scaled down to --max-width; the original when GD can't re-encode it. */
    protected function shrink(string $binary): string
    {
        $info = @getimagesizefromstring($binary);
        $image = function_exists('imagewebp') && $info ? @imagecreatefromstring($binary) : false;
        if (! $image) {
            return 'data:'.($info['mime'] ?? 'image/jpeg').';base64,'.base64_encode($binary);
        }
        $max = (int) $this->option('max-width');
        if (imagesx($image) > $max) {
            $image = imagescale($image, $max);
        }
        imagepalettetotruecolor($image);
        imagesavealpha($image, true);
        ob_start();
        imagewebp($image, null, (int) $this->option('quality'));

        return 'data:image/webp;base64,'.base64_encode((string) ob_get_clean());
    }
}
