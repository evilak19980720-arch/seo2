<?php

namespace App\Services\Registrars;

/** Porkbun API v3 (https://porkbun.com/api/json/v3/documentation): JSON POSTs carrying the two keys. */
class Porkbun extends HttpRegistrar
{
    public const LABEL = 'Porkbun';

    public const BASE = 'https://api.porkbun.com/api/json/v3';

    protected function call(string $path, array $data = []): array
    {
        $keys = ['apikey' => $this->credential('api_key'), 'secretapikey' => $this->credential('secret_key')];
        $res = $this->send($path, fn ($http) => $http->post(self::BASE.$path, $keys + $data));
        $json = (array) $res->json();
        if (! $res->successful() || strtoupper((string) ($json['status'] ?? '')) !== 'SUCCESS') {
            $message = (string) ($json['message'] ?? '');
            $this->fail($path, match (true) {
                str_contains(strtolower($message), 'api access') || str_contains(strtolower($message), 'not opted in') => '这个域名没有打开 API 访问：在 Porkbun 的 Domain Management 里给域名打开「API ACCESS」。（'.$message.'）',
                str_contains(strtolower($message), 'invalid api key') => 'API Key 或 Secret Key 错误',
                default => $message !== '' ? $message : self::message($res),
            });
        }

        return $json;
    }

    public function listDomains(): array
    {
        $names = [];
        $start = 0;
        do {
            $batch = array_map(fn ($d) => $d['domain'] ?? '', (array) ($this->call('/domain/listAll', ['start' => $start])['domains'] ?? []));
            $names = array_merge($names, $batch);
            $start += 1000;
        } while (count($batch) >= 1000 && $start < 100000);

        return self::hosts($names);
    }

    public function nameServers(string $domain): array
    {
        return self::hosts((array) ($this->call('/domain/getNs/'.rawurlencode($domain))['ns'] ?? []));
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $this->call('/domain/updateNs/'.rawurlencode($domain), ['ns' => self::target($domain, $nameServers)]);
    }
}
