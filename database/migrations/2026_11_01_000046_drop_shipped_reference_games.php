<?php

use App\Models\LibraryGame;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The first shipped game library also carried 14 rows read from one reference site
 * (category names such as "Slots" or "Ao Vivo", and games without provider or cover).
 * Remove them from installs that seeded that version; games with a cover or provider stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        $titles = ['Slots', 'Minijogos', 'Pescaria', 'Cartas', 'Ao Vivo', 'Esporte', 'Lucky Jaguar 500', 'Fortune Rabbit', 'Fortune Tiger',
            'Fortune Rabbit 2', 'Treasure Bowl X-Huge', 'Big Bass Splash', 'Tigre Sortudo', 'Dragon Hatch'];
        DB::table('library_games')->where('source', 'import')->whereNull('image')->whereNull('provider')
            ->whereIn('key', array_map(fn ($t) => LibraryGame::keyFor($t), $titles))->delete();
    }

    public function down(): void {}
};
