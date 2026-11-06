<?php

namespace Database\Seeders;

use App\Models\LibraryGame;
use App\Services\Sites\GameLibrary;
use App\Support\Settings;
use Illuminate\Database\Seeder;

/**
 * Default game library: the game packs shipped in database/data (game-library.json.gz and every
 * .json / .json.gz file in database/data/game-library/). Runs on install and on every update
 * (sitectl update). Each pack is imported once per content: an empty library takes everything,
 * a library in use only gets the games and providers it does not have yet, so admin edits stay
 * and a changed or new pack never overwrites them.
 */
class GameLibrarySeeder extends Seeder
{
    /** Tests point this at their own pack file. */
    public static string $path = '';

    public const SETTING = 'game_packs_imported';

    public function run(GameLibrary $library): void
    {
        // Tests seed every case; they only import the file they point at.
        if (self::$path === '' && app()->runningUnitTests()) {
            return;
        }
        $packs = self::$path !== '' ? [self::$path] : self::packs();
        $done = (array) Settings::get(self::SETTING, []);
        $fresh = ! LibraryGame::exists();
        // Servers seeded before packs were tracked already hold the first pack: record it as imported,
        // so games the admin deleted since do not come back.
        if (! $fresh && $done === [] && is_file($first = database_path('data/game-library.json.gz'))) {
            $done[basename($first)] = sha1_file($first);
        }

        @ini_set('memory_limit', '2048M');
        foreach ($packs as $path) {
            $hash = sha1_file($path);
            if (($done[basename($path)] ?? null) === $hash) {
                continue;
            }
            $raw = (string) file_get_contents($path);
            $json = json_decode(str_ends_with($path, '.gz') ? (string) gzdecode($raw) : $raw, true);
            if (! is_array($json)) {
                $this->command?->warn('游戏资料包无法读取，已跳过：'.basename($path));

                continue;
            }
            $count = $library->import($json, onlyNew: ! $fresh);
            $done[basename($path)] = $hash;
            $this->command?->info('游戏资料包 '.basename($path)."：新增游戏 {$count['games']} 款，厂商 {$count['providers']} 家，图片 {$count['pictures']} 张");
        }
        Settings::set(self::SETTING, $done);
    }

    /** @return list<string> the shipped packs, the first one first, then the folder in name order */
    public static function packs(): array
    {
        $folder = glob(database_path('data/game-library/*.{json,json.gz}'), GLOB_BRACE) ?: [];
        sort($folder);

        return array_values(array_filter([database_path('data/game-library.json.gz'), ...$folder], 'is_file'));
    }
}
