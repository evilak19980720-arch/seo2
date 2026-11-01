<?php

namespace App\Services\Registrars;

use Illuminate\Http\Client\Response;

/** Spaceship API (https://docs.spaceship.dev): X-API-Key and X-API-Secret headers. */
class Spaceship extends HttpRegistrar
{
    public const LABEL = 'Spaceship';

    public const BASE = 'https://spaceship.dev/api/v1';

    protected function call(string $method, string $path, array $data = []): array
    {
        $headers = ['X-API-Key' => $this->credential('api_key'), 'X-API-Secret' => $this->credential('api_secret')];
        $res = $this->send($path, fn ($http) => $http->withHeaders($headers)
            ->send($method, self::BASE.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]));
        if (! $res->successful()) {
            $this->fail($path, $this->explain($res));
        }

        return (array) $res->json();
    }

    protected function explain(Response $res): string
    {
        return match ($res->status()) {
            401 => 'API Key 或 Secret 错误',
            403 => 'API Key 没有权限：在 Spaceship 的 API Manager 里给这个 Key 勾选域名的读取和写入权限（domains:read / domains:write）',
            404 => '这个域名不在你的 Spaceship 账户里',
            default => self::message($res),
        };
    }

    public function listDomains(): array
    {
        $names = [];
        $skip = 0;
        do {
            $json = $this->call('GET', '/domains', ['take' => 100, 'skip' => $skip]);
            $batch = array_map(fn ($d) => $d['name'] ?? '', (array) ($json['items'] ?? []));
            $names = array_merge($names, $batch);
            $skip += 100;
        } while (count($batch) === 100 && $skip < (int) ($json['total'] ?? PHP_INT_MAX) && $skip < 100000);

        return self::hosts($names);
    }

    public function nameServers(string $domain): array
    {
        return self::hosts((array) ($this->call('GET', '/domains/'.rawurlencode($domain))['nameservers']['hosts'] ?? []));
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $this->call('PUT', '/domains/'.rawurlencode($domain).'/nameservers', ['provider' => 'custom', 'hosts' => self::target($domain, $nameServers, 12)]);
    }
}
