<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One row per 「从域名商接入」 run: the domains are connected in the background and the list page shows the progress. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registrar_account_id')->nullable()->constrained()->nullOnDelete();
            $table->json('names');
            $table->boolean('provision')->default(false);
            $table->string('status', 20)->default('queued'); // queued | running | done | failed
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('done')->default(0);
            $table->json('ok')->nullable();
            $table->json('failed')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_imports');
    }
};
