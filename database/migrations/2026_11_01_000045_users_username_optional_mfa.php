<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Admin accounts log in with a plain account name instead of an e-mail address
 * (existing users get the part before "@"), and two-step login is optional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 60)->nullable()->after('name');
            $table->string('email')->nullable()->change();
        });
        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'email', 'name']) as $user) {
            $base = Str::limit(preg_replace('/[^A-Za-z0-9_.-]/', '', Str::before((string) $user->email, '@')) ?: 'admin'.$user->id, 50, '');
            $name = $base;
            for ($i = 2; isset($taken[strtolower($name)]); $i++) {
                $name = $base.$i;
            }
            $taken[strtolower($name)] = true;
            DB::table('users')->where('id', $user->id)->update(['username' => $name]);
        }
        Schema::table('users', function (Blueprint $table) {
            $table->unique('username');
        });

        DB::table('settings')->where('key', 'mfa_required')->update(['value' => 'false']);
        Cache::forget('platform.settings');
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
