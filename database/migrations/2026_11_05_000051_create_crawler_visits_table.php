<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each Googlebot / Bingbot request from the access log (kept 30 days), behind the dashboard's crawl counts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crawler_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('bot', 20);
            $table->boolean('verified')->default(true);
            $table->string('ip', 45);
            $table->string('method', 10)->nullable();
            $table->string('path', 1000);
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('bytes')->default(0);
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('visited_at')->index();
            $table->index(['site_id', 'bot', 'visited_at']);
            $table->index(['bot', 'visited_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crawler_visits');
    }
};
