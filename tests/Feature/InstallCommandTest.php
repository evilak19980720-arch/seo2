<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class InstallCommandTest extends TestCase
{
    public function test_server_config_prints_nginx_for_the_admin_domain(): void
    {
        config(['platform.admin_domain' => 'painel.example.com']);

        $this->assertSame(0, Artisan::call('app:server-config', ['type' => 'nginx']));
        $nginx = Artisan::output();
        $this->assertStringContainsString('server_name painel.example.com;', $nginx);
        $this->assertStringContainsString('fastcgi_pass unix:/run/php/php8.5-fpm.sock;', $nginx);
        // AI image tests and reference reading run longer than Nginx's default 60 s.
        $this->assertStringContainsString('fastcgi_read_timeout 300s;', $nginx);
        // Nginx rejects an unquoted regex containing {n}.
        $this->assertStringContainsString('location ~ "^/(_t|x[0-9a-f]{6})/ad$"', $nginx);
        $this->assertStringNotContainsString('listen 443 ssl;', $nginx, 'no admin HTTPS until the domain has a certificate');

        // Right after install the panel runs on the server IP over plain HTTP.
        config(['platform.admin_domain' => '203.0.113.7', 'platform.server_ip' => '203.0.113.7']);
        Artisan::call('app:server-config', ['type' => 'nginx']);
        $this->assertStringContainsString("listen 80;\n    server_name 203.0.113.7;", Artisan::output());

        $this->artisan('app:server-config cron')->expectsOutputToContain('schedule:run')->assertSuccessful();
        $this->artisan('app:server-config apache')->assertFailed();
    }

    public function test_unattended_install_rejects_an_incomplete_config_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'install');
        file_put_contents($file, json_encode(['db' => []]));

        $this->artisan('app:install', ['--force' => true, '--config' => $file])
            ->expectsOutputToContain('配置文件无效')
            ->assertFailed();

        unlink($file);
    }
}
