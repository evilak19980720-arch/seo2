<?php

use Database\Seeders\PromptSeeder;
use Illuminate\Database\Migrations\Migration;

/** Prompt for translating library games' words (themes, mechanics…) into each site's language. */
return new class extends Migration
{
    public function up(): void
    {
        (new PromptSeeder)->run();
    }
};
