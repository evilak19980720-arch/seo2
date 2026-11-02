<?php

use App\Support\Settings;
use Illuminate\Database\Migrations\Migration;

/** AI pictures cover the home first screen and every main column again: a 0/1 switch value becomes a count. */
return new class extends Migration
{
    public function up(): void
    {
        $value = Settings::get('ai_images_per_site');
        if ($value === true || $value === 1 || $value === '1') {
            Settings::set('ai_images_per_site', 20);
        }
    }

    public function down(): void {}
};
