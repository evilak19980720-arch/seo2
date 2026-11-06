<?php

namespace App\Services\Registrars;

use Illuminate\Http\Client\Response;

/** GoDaddy Domains API v1 (https://developer.godaddy.com): "sso-key KEY:SECRET" authorization. */
class GoDaddy extends HttpRegistrar
{
    public const LABEL = 'GoDaddy';

    public const BASE = 'https://api.godaddy.com/v1';

    protected function call(string $method, string $path, array $data = []): array
    {
        $auth = 'sso-key '.$this->credential('api_key').':'.$this->credential('api_secret');
        $res = $this->send($path, fn ($http) => $http->withHeaders(['Authorization' => $auth])
            ->send($method, self::BASE.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]));
        if (! $res->successful()) {
            $this->fail($path, $this->explain($res));
        }

        return (array) $res->json();
    }

    protected function explain(Response $res): string
    {
        return match ($res->status()) {
            401 => 'API Key 或 Secret 错误（要用 Production 的 Key，不是 OTE 测试环境的）',
            403 => 'GoDaddy 拒绝了 API 调用。GoDaddy 只向满足条件的账户开放域名 API（对账户里的域名数量等有要求），详见 developer.godaddy.com。'.self::message($res),
            404 => '这个域名不在你的 GoDaddy 账户里',
            default => self::message($res),
        };
    }

    public function listDomains(): array
    {
        $names = [];
        $marker = null;
        do {
            $page = $this->call('GET', '/domains', array_filter(['statuses' => 'ACTIVE', 'limit' => 1000, 'marker' => $marker]));
            $batch = array_values(array_filter(array_map(fn ($d) => $d['domain'] ?? null, $page)));
            $names = array_merge($names, $batch);
            $marker = end($batch) ?: null;
        } while (count($batch) === 1000 && count($names) < 100000);

        return self::hosts($names);
    }

    public function nameServers(string $domain): array
    {
        return self::hosts((array) ($this->call('GET', '/domains/'.rawurlencode($domain))['nameServers'] ?? []));
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $this->call('PATCH', '/domains/'.rawurlencode($domain), ['nameServers' => self::target($domain, $nameServers)]);
    }
}
