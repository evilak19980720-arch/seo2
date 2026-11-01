<?php

namespace Database\Seeders;

use App\Models\LibraryGame;
use App\Services\Sites\GameLibrary;
use Illuminate\Database\Seeder;

/**
 * Default game library: the collected games and providers (with their pictures)
 * shipped in database/data. Only fills an empty library, so re-seeding never
 * overwrites what the admin has edited or imported since.
 */
class GameLibrarySeeder extends Seeder
{
    public static string $path = '';

    public function run(GameLibrary $library): void
    {
        // Tests seed every case; they only import the file they point at.
        if (self::$path === '' && app()->runningUnitTests()) {
            return;
        }
        $path = self::$path ?: database_path('data/game-library.json.gz');
        if (! is_file($path) || LibraryGame::exists()) {
            return;
        }

        @ini_set('memory_limit', '2048M');
        $raw = (string) file_get_contents($path);
        $json = json_decode(str_ends_with($path, '.gz') ? (string) gzdecode($raw) : $raw, true);
        if (is_array($json)) {
            $count = $library->import($json);
            $this->command?->info("默认游戏库：游戏 {$count['games']} 款，厂商 {$count['providers']} 家，图片 {$count['pictures']} 张");
        }
    }
}
