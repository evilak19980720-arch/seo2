<?php

namespace App\Services\Registrars;

use App\Support\Settings;
use SimpleXMLElement;

/**
 * Namecheap XML API (https://www.namecheap.com/support/api/intro/). Each call
 * names the calling IP (ClientIp), which must be on the account's API whitelist.
 */
class Namecheap extends HttpRegistrar
{
    public const LABEL = 'Namecheap';

    public const BASE = 'https://api.namecheap.com/xml.response';

    protected function call(string $command, array $params = []): SimpleXMLElement
    {
        $user = $this->credential('api_user');
        $ip = (string) (($this->credentials['client_ip'] ?? '') ?: (Settings::get('server_ip') ?: config('platform.server_ip')));
        if ($ip === '') {
            $this->fail($command, '需要服务器公网 IP：在账户里填写「调用 IP」，或在全局配置填写服务器 IP');
        }
        $query = ['ApiUser' => $user, 'ApiKey' => $this->credential('api_key'), 'UserName' => ($this->credentials['username'] ?? '') ?: $user, 'ClientIp' => $ip, 'Command' => $command] + $params;
        $res = $this->send($command, fn ($http) => $http->accept('application/xml')->get(self::BASE, $query));
        // Drop the default namespace so plain XPath works.
        $xml = @simplexml_load_string(preg_replace('/\sxmlns="[^"]*"/', '', (string) $res->body(), 1));
        if (! $xml instanceof SimpleXMLElement) {
            $this->fail($command, "返回格式无法识别（HTTP {$res->status()}）");
        }
        if (strtoupper((string) $xml['Status']) !== 'OK') {
            $error = $xml->xpath('.//Errors/Error')[0] ?? null;
            $number = (string) ($error['Number'] ?? '');
            $text = trim((string) $error);
            $this->fail($command, match (true) {
                in_array($number, ['1011150', '1011102'], true) || str_contains(strtolower($text), 'ip') => "IP {$ip} 不在白名单：在 Namecheap 的 Profile → Tools → API Access 里打开 API 并把这个 IP 加入白名单。（{$text}）",
                in_array($number, ['1011101', '1010101', '1010102'], true) => "API 用户名或 API Key 错误（{$text}）",
                default => trim("{$text} {$number}") ?: '未知错误',
            });
        }

        return $xml;
    }

    /** @return array{SLD: string, TLD: string} "example.co.uk" → example / co.uk */
    protected static function split(string $domain): array
    {
        [$sld, $tld] = array_pad(explode('.', $domain, 2), 2, '');

        return ['SLD' => $sld, 'TLD' => $tld];
    }

    public function listDomains(): array
    {
        $names = [];
        $page = 1;
        do {
            $xml = $this->call('namecheap.domains.getList', ['PageSize' => 100, 'Page' => $page]);
            foreach ($xml->xpath('.//DomainGetListResult/Domain') ?: [] as $d) {
                $names[] = (string) $d['Name'];
            }
            $total = (int) ($xml->xpath('.//Paging/TotalItems')[0] ?? 0);
        } while ($page++ * 100 < $total && $page < 1000);

        return self::hosts($names);
    }

    public function nameServers(string $domain): array
    {
        return self::hosts(array_map('strval', $this->call('namecheap.domains.dns.getList', self::split($domain))->xpath('.//DomainDNSGetListResult/Nameserver') ?: []));
    }

    public function changeNameServers(string $domain, array $nameServers): void
    {
        $this->call('namecheap.domains.dns.setCustom', self::split($domain) + ['Nameservers' => implode(',', self::target($domain, $nameServers, 12))]);
    }
}
