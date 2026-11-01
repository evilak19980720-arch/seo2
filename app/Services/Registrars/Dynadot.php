<?php

namespace App\Services\Registrars;

/**
 * Dynadot API3 (https://www.dynadot.com/domain/api3.html), JSON replies:
 * {"<Command>Response": {"ResponseCode": 0, "Status": "success", ...}}.
 */
class Dynadot extends HttpRegistrar
{
    public const LABEL = 'Dynadot';

    public const BASE = 'https://api.dynadot.com/api3.json';

    protected function call(string $command, array $params = []): array
    {
        $key = $this->credential('api_key');
        $res = $this->send($command, fn ($http) => $http->get(self::BASE, ['key' => $key, 'command' => $command] + $params));
        $json = (array) $res->json();
        $reply = (array) (reset($json) ?: []);
        $code = $reply['ResponseCode'] ?? $reply['SuccessCode'] ?? null;
        $ok = $res->successful() && ((string) $code === '0' || strtolower((string) ($reply['Status'] ?? '')) === 'success');
        if (! $ok) {
            $error = (string) ($reply['Error'] ?? $reply['Status'] ?? '');
            $this->fail($command, match (true) {
                str_contains(strtolower($error), 'ip') => 'IP 没有被允许：在 Dynadot 的 API 设置里把服务器 IP 加入白名单。（'.$error.'）',
                str_contains(strtolower($error), 'key') => 'API Key 无效（'.$error.'）',
                default => $error !== '' ? $error : self::message($res),
            });
        }

        return $reply;
    }

    public function listDomains(): array
    {
        $reply = $this->call('list_domain');
        $names = [];
        foreach ((array) ($reply['MainDomains'] ?? $reply['DomainInfoList'] ?? []) as $item) {
            $item = (array) $item;
            $names[] = $item['Name'] ?? ($item['DomainInfo']['Name'] ?? '');
        }

        return self::hosts($names);
    }

    public function nameServers(string $domain): array
    {
        $content = (array) ($this->call('get_ns', ['domain' => $domain])['NsContent'] ?? []);
        $hosts = [];
        foreach ($content as $key => $value) {
            if (preg_match('/^Host\d+$/i', (string) $key) && is_string($value)) {
                $hosts[] = $value;
            }
        }

        return self::hosts($hosts);
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $params = ['domain' => $domain];
        foreach (self::target($domain, $nameServers) as $i => $ns) {
            $params['ns'.$i] = $ns;
        }
        $this->call('set_ns', $params);
    }
}
