<?php

namespace App\Console\Commands;

use App\Services\Sites\GameLibrary;
use Illuminate\Console\Command;

/** Imports a game catalogue JSON (e.g. library.json from the gambl.com collector) into the shared game library. */
class ImportGameLibraryCommand extends Command
{
    protected $signature = 'games:import {file : path of the JSON file}';

    protected $description = '把游戏目录 JSON（游戏、厂商、图片）导入游戏库';

    public function handle(GameLibrary $library): int
    {
        // An 80-100 MB file with its pictures embedded needs several times its size while decoded.
        @ini_set('memory_limit', '2048M');
        $path = (string) $this->argument('file');
        $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($json)) {
            $this->error('读不到文件，或不是有效的 JSON：'.$path);

            return self::FAILURE;
        }
        $count = $library->import($json);
        $this->info("导入完成：游戏 {$count['games']} 款，厂商 {$count['providers']} 家，图片 {$count['pictures']} 张");

        return self::SUCCESS;
    }
}
