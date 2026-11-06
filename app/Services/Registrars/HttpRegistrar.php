<?php

namespace App\Services\Registrars;

use App\Services\Integrations\IntegrationException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Shared helpers for the registrar drivers. */
abstract class HttpRegistrar implements Registrar
{
    /** Shown in error messages. */
    public const LABEL = '';

    /** @param  array<string, mixed>  $credentials  the account's fields (Registrars::PROVIDERS[...]['fields']) */
    public function __construct(protected array $credentials = [])
    {
        $this->credentials = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $credentials);
    }

    protected function credential(string $key): string
    {
        $value = (string) ($this->credentials[$key] ?? '');
        if ($value === '') {
            throw new IntegrationException(static::LABEL.'：账户缺少 '.$key.'，请在「域名商账户」里补全');
        }

        return $value;
    }

    protected function http(): PendingRequest
    {
        return Http::timeout(30)->retry(2, 1000, throw: false)->acceptJson();
    }

    /** Runs the request; a connection failure becomes an IntegrationException. */
    protected function send(string $what, callable $request): Response
    {
        try {
            return $request($this->http());
        } catch (IntegrationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new IntegrationException(static::LABEL." {$what}：连接失败（{$e->getMessage()}）");
        }
    }

    protected function fail(string $what, string $message): never
    {
        throw new IntegrationException(static::LABEL." {$what}：{$message}");
    }

    /** @return array<int, string> clean, unique, lower-case host names */
    protected static function hosts(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($n) => rtrim(strtolower(trim((string) $n)), '.'), $names))));
    }

    /** @return array<int, string> the name servers to set, checked */
    protected static function target(string $domain, array $nameServers, int $max = 13): array
    {
        $hosts = self::hosts($nameServers);
        if (count($hosts) < 2) {
            throw new IntegrationException("{$domain}：至少需要 2 个 NS");
        }

        return array_slice($hosts, 0, $max);
    }

    /** The error text of a JSON reply (common field names), else the status. */
    protected static function message(Response $res): string
    {
        $json = $res->json();
        $text = is_array($json) ? ($json['message'] ?? $json['detail'] ?? $json['error'] ?? $json['errors'][0]['message'] ?? $json['errors'][0]['detail'] ?? null) : null;
        if (is_array($text)) {
            $text = $text['message'] ?? json_encode($text, JSON_UNESCAPED_UNICODE);
        }
        $text = trim((string) ($text ?? ''));

        return $text !== '' ? "{$text}（HTTP {$res->status()}）" : "HTTP {$res->status()}";
    }
}
