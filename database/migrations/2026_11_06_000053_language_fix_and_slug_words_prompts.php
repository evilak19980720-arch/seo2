<?php

use Database\Seeders\PromptSeeder;
use Illuminate\Database\Migrations\Migration;

/** Prompts for the pre-publish language check and for each language's URL word lists. */
return new class extends Migration
{
    public function up(): void
    {
        (new PromptSeeder)->run();
    }
};
