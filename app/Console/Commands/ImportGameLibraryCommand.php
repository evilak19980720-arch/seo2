<?php

namespace App\Console\Commands;

use App\Services\Sites\GameLibrary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Imports game catalogue files (e.g. library.json from the gambl.com collector, or game packs) into the shared game library. */
class ImportGameLibraryCommand extends Command
{
    protected $signature = 'games:import
        {files* : JSON or .json.gz files, or http(s) addresses of them}
        {--only-new : only add games and providers the library does not have yet}';

    protected $description = '把游戏目录 JSON（游戏、厂商、图片）导入游戏库，可一次导入多个文件或网址';

    public function handle(GameLibrary $library): int
    {
        // An 80-100 MB file with its pictures embedded needs several times its size while decoded.
        @ini_set('memory_limit', '4096M');
        $failed = 0;
        foreach ((array) $this->argument('files') as $source) {
            $json = $this->read((string) $source);
            if (! is_array($json)) {
                $this->error('读不到文件，或不是有效的 JSON：'.$source);
                $failed++;

                continue;
            }
            $count = $library->import($json, (bool) $this->option('only-new'));
            $this->info(basename((string) $source)."：游戏 {$count['games']} 款，厂商 {$count['providers']} 家，图片 {$count['pictures']} 张");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    protected function read(string $source): ?array
    {
        try {
            $raw = preg_match('#^https?://#i', $source)
                ? Http::timeout(1800)->withOptions(['stream' => false])->get($source)->throw()->body()
                : (is_file($source) ? (string) file_get_contents($source) : null);
        } catch (Throwable $e) {
            $this->warn('  '.$e->getMessage());

            return null;
        }
        if ($raw === null || $raw === '') {
            return null;
        }
        // Gzip by its magic bytes, whatever the name says.
        if (str_starts_with($raw, "\x1f\x8b")) {
            $raw = (string) @gzdecode($raw);
        }
        $json = json_decode($raw, true);

        return is_array($json) ? $json : null;
    }
}
