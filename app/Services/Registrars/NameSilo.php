<?php

namespace App\Services\Registrars;

use SimpleXMLElement;

/**
 * NameSilo (https://www.namesilo.com/api-reference). Every call is a GET with
 * the API key; reply code 300 means success (301/302: done with a note).
 */
class NameSilo extends HttpRegistrar
{
    public const LABEL = 'NameSilo';

    public const BASE = 'https://www.namesilo.com/api/';

    /** The reply element (code 300–302), else an IntegrationException in plain words. */
    protected function call(string $operation, array $params = []): SimpleXMLElement
    {
        $key = $this->credential('api_key');
        $res = $this->send($operation, fn ($http) => $http->accept('application/xml')->get(self::BASE.$operation, ['version' => 1, 'type' => 'xml', 'key' => $key] + $params));
        $xml = @simplexml_load_string((string) $res->body());
        if (! $xml instanceof SimpleXMLElement || ! isset($xml->reply)) {
            $this->fail($operation, "返回格式无法识别（HTTP {$res->status()}）");
        }
        $code = (int) $xml->reply->code;
        if (! in_array($code, [300, 301, 302], true)) {
            $this->fail($operation, self::explain($code, trim((string) $xml->reply->detail)));
        }

        return $xml->reply;
    }

    /** Common reply codes in plain words. */
    protected static function explain(int $code, string $detail): string
    {
        return match ($code) {
            110 => 'API Key 无效',
            111 => '这个 IP 没有被允许调用 API（在 NameSilo 的 API Manager 里把服务器 IP 加入白名单，或不限制 IP）',
            112, 113 => 'API Key 无效或没有权限',
            200 => '这个域名不在你的 NameSilo 账号里',
            default => "错误 {$code}".($detail !== '' ? "：{$detail}" : ''),
        };
    }

    public function listDomains(): array
    {
        return self::hosts(array_map('strval', $this->call('listDomains')->xpath('.//domains/domain') ?: []));
    }

    public function nameServers(string $domain): array
    {
        return self::hosts(array_map('strval', $this->call('getDomainInfo', ['domain' => $domain])->xpath('.//nameservers/nameserver') ?: []));
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $params = ['domain' => $domain];
        foreach (self::target($domain, $nameServers) as $i => $ns) {
            $params['ns'.($i + 1)] = $ns;
        }
        $this->call('changeNameServers', $params);
    }
}
