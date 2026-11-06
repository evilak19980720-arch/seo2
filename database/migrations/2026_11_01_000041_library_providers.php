<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Game providers of the shared game library (name, logo, facts); sites that draw library games get their providers too. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_providers', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('logo')->nullable();
            $table->json('data')->nullable();
            $table->string('source', 20)->default('import');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_providers');
    }
};
