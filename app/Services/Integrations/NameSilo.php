<?php

namespace App\Services\Integrations;

use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;
use Throwable;

/**
 * NameSilo registrar API (https://www.namesilo.com/api-reference): list the
 * account's domains, read and change their name servers. Every call is a GET
 * with the API key; reply code 300 means success (301/302: done with a note).
 */
class NameSilo
{
    public const BASE = 'https://www.namesilo.com/api/';

    public function __construct(protected ?string $key = null)
    {
        $this->key = trim((string) ($key ?? Settings::get('namesilo_api_key')));
    }

    public function configured(): bool
    {
        return $this->key !== '';
    }

    /** The reply element (code 300–302), else an IntegrationException in plain words. */
    protected function call(string $operation, array $params = []): SimpleXMLElement
    {
        if (! $this->configured()) {
            throw new IntegrationException('请先在全局配置填写 NameSilo API Key');
        }
        try {
            $res = Http::timeout(30)->retry(2, 1000, throw: false)->get(self::BASE.$operation, ['version' => 1, 'type' => 'xml', 'key' => $this->key] + $params);
        } catch (Throwable $e) {
            throw new IntegrationException("NameSilo {$operation}：连接失败（{$e->getMessage()}）");
        }
        $xml = @simplexml_load_string((string) $res->body());
        if (! $xml instanceof SimpleXMLElement || ! isset($xml->reply)) {
            throw new IntegrationException("NameSilo {$operation}：返回格式无法识别（HTTP {$res->status()}）");
        }
        $code = (int) $xml->reply->code;
        if (! in_array($code, [300, 301, 302], true)) {
            throw new IntegrationException("NameSilo {$operation}：".self::explain($code, trim((string) $xml->reply->detail)));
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

    /** @return array<int, string> the account's domain names */
    public function listDomains(): array
    {
        return self::texts($this->call('listDomains')->xpath('.//domains/domain') ?: []);
    }

    /** @return array<int, string> the domain's current name servers */
    public function nameServers(string $domain): array
    {
        return self::texts($this->call('getDomainInfo', ['domain' => $domain])->xpath('.//nameservers/nameserver') ?: []);
    }

    /** @return array<int, string> lower-case texts of the elements (their attributes are ignored) */
    protected static function texts(array $nodes): array
    {
        return array_values(array_filter(array_map(fn ($n) => strtolower(trim((string) $n)), $nodes)));
    }

    /** @param  array<int, string>  $nameServers  2 to 13 host names */
    public function changeNameServers(string $domain, array $nameServers): void
    {
        $nameServers = array_values(array_unique(array_filter(array_map(fn ($n) => strtolower(trim($n)), $nameServers))));
        if (count($nameServers) < 2) {
            throw new IntegrationException("{$domain}：至少需要 2 个 NS");
        }
        $params = ['domain' => $domain];
        foreach (array_slice($nameServers, 0, 13) as $i => $ns) {
            $params['ns'.($i + 1)] = $ns;
        }
        $this->call('changeNameServers', $params);
    }
}
