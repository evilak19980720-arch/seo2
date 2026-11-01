<?php

use Database\Seeders\PromptSeeder;
use Illuminate\Database\Migrations\Migration;

/** Detail-page prompt v5: also writes a summary for items without one, in the site language whatever the data's language. */
return new class extends Migration
{
    public function up(): void
    {
        (new PromptSeeder)->run();
    }
};
