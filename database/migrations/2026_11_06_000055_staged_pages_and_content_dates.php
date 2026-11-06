<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pages of a new site go live in batches (publish_at), and every page and
 * entry remembers when its visible content last really changed
 * (content_changed_at), which is what sitemaps and dateModified show.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pages', function (Blueprint $table) {
            $table->timestamp('publish_at')->nullable()->after('noindex');
            $table->timestamp('content_changed_at')->nullable()->after('publish_at');
        });
        Schema::table('entries', function (Blueprint $table) {
            $table->timestamp('content_changed_at')->nullable();
        });
        DB::table('pages')->update(['content_changed_at' => DB::raw('updated_at')]);
        DB::table('entries')->update(['content_changed_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('pages', fn (Blueprint $table) => $table->dropColumn(['publish_at', 'content_changed_at']));
        Schema::table('entries', fn (Blueprint $table) => $table->dropColumn('content_changed_at'));
    }
};
