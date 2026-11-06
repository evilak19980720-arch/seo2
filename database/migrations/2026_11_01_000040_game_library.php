<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Games shared by every site: collected from the reference sites, written by the AI or added by hand.
 * A site whose reference shows too few games draws its list from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_games', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('title');
            $table->string('provider')->nullable();
            $table->json('data')->nullable();
            $table->string('image')->nullable();
            $table->string('source', 20)->default('reference');
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_games');
    }
};
