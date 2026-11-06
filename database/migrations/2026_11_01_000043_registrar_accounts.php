<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Registrar accounts (NameSilo, GoDaddy, ...); the old single NameSilo key becomes the first account. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrar_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->nullable();
            $table->string('provider', 30);
            $table->text('credentials')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('domain_count')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        Schema::table('domains', function (Blueprint $table) {
            $table->foreignId('registrar_account_id')->nullable()->after('name')->constrained('registrar_accounts')->nullOnDelete();
        });

        $row = DB::table('settings')->where('key', 'namesilo_api_key')->first();
        if ($row && $row->value !== null) {
            try {
                $key = json_decode($row->encrypted ? Crypt::decryptString($row->value) : $row->value, true);
            } catch (Throwable) {
                $key = null;
            }
            if (is_string($key) && trim($key) !== '') {
                DB::table('registrar_accounts')->insert([
                    'name' => 'NameSilo', 'provider' => 'namesilo', 'is_active' => true,
                    'credentials' => Crypt::encryptString(json_encode(['api_key' => trim($key)])),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropConstrainedForeignId('registrar_account_id');
        });
        Schema::dropIfExists('registrar_accounts');
    }
};
