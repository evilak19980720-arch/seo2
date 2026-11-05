<?php

use App\Support\Settings;
use Illuminate\Database\Migrations\Migration;

/**
 * Menu names (user 2026-11-05): 游戏 → 游戏素材, 游戏库 → 游戏列表, 厂商库 → 厂商列表, 域名商账户 → 域名账户,
 * 告警 → 系统提醒, and 系统用户 at the very bottom. Names typed earlier on 菜单管理 would hide the new
 * defaults, so those entries give way.
 */
return new class extends Migration
{
    public function up(): void
    {
        $menu = (array) Settings::get('admin_menu', []);
        if ($menu === []) {
            return;
        }
        $classes = [
            'App\\Filament\\Resources\\LibraryGames\\LibraryGameResource', 'App\\Filament\\Resources\\LibraryProviders\\LibraryProviderResource',
            'App\\Filament\\Resources\\RegistrarAccounts\\RegistrarAccountResource', 'App\\Filament\\Resources\\Alerts\\AlertResource',
        ];
        foreach ($classes as $class) {
            unset($menu['items'][$class]['label']);
        }
        unset($menu['items']['App\\Filament\\Resources\\Users\\UserResource']['sort'], $menu['items']['App\\Filament\\Resources\\Users\\UserResource']['group']);
        if (($menu['groups']['游戏'] ?? null) === '游戏') {
            unset($menu['groups']['游戏']);
        }
        Settings::set('admin_menu', $menu);
    }

    public function down(): void {}
};
