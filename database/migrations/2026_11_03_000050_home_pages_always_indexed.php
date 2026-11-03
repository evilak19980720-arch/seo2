<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Home pages saved as noindex (a thin first answer) are indexed again; the next build writes the robots tag. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('pages')->where('type', 'home')->where('noindex', true)->update(['noindex' => false]);
    }

    public function down(): void {}
};
