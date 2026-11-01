<?php

namespace App\Services\Registrars;

use Illuminate\Http\Client\Response;

/** Name.com API v4 (https://docs.name.com): HTTP Basic auth with the user name and an API token. */
class NameCom extends HttpRegistrar
{
    public const LABEL = 'Name.com';

    public const BASE = 'https://api.name.com/v4';

    protected function call(string $method, string $path, array $data = []): array
    {
        $user = $this->credential('username');
        $token = $this->credential('token');
        $res = $this->send($path, fn ($http) => $http->withBasicAuth($user, $token)
            ->send($method, self::BASE.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]));
        if (! $res->successful()) {
            $this->fail($path, $this->explain($res));
        }

        return (array) $res->json();
    }

    protected function explain(Response $res): string
    {
        return match ($res->status()) {
            401 => '用户名或 API Token 错误（要用正式环境的 Token，不是 Test 环境的）',
            403 => '没有权限（账户开了两步验证时，要在 Name.com 的 API 设置里允许 API 访问）',
            404 => '这个域名不在你的 Name.com 账户里',
            default => self::message($res),
        };
    }

    public function listDomains(): array
    {
        $names = [];
        $page = 1;
        do {
            $json = $this->call('GET', '/domains', ['page' => $page, 'perPage' => 1000]);
            foreach ((array) ($json['domains'] ?? []) as $d) {
                $names[] = $d['domainName'] ?? '';
            }
            $page = (int) ($json['nextPage'] ?? 0);
        } while ($page > 1 && $page < 100);

        return self::hosts($names);
    }

    public function nameServers(string $domain): array
    {
        return self::hosts((array) ($this->call('GET', '/domains/'.rawurlencode($domain))['nameservers'] ?? []));
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $this->call('POST', '/domains/'.rawurlencode($domain).':setNameservers', ['nameservers' => self::target($domain, $nameServers)]);
    }
}
