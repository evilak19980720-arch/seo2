<?php

namespace App\Services\Registrars;

/**
 * The supported registrars and the fields their accounts need. Adding one is
 * a driver (implementing Registrar) plus an entry here; the admin pages read
 * the list.
 */
class Registrars
{
    /**
     * @var array<string, array{label: string, class: class-string<Registrar>, fields: array<string, array{label: string, secret?: bool, required?: bool, hint?: string}>, hint: string}>
     */
    public const PROVIDERS = [
        'namesilo' => [
            'label' => 'NameSilo', 'class' => NameSilo::class,
            'fields' => ['api_key' => ['label' => 'API Key', 'secret' => true]],
            'hint' => '在 NameSilo 后台 Account → API Manager 生成 API Key。若只允许指定 IP 调用，请把服务器公网 IP 加进去。',
        ],
        'namecom' => [
            'label' => 'Name.com', 'class' => NameCom::class,
            'fields' => ['username' => ['label' => '用户名'], 'token' => ['label' => 'API Token', 'secret' => true]],
            'hint' => '在 Name.com 的 Account → API Settings 生成正式环境（Production）的 Token。账户开了两步验证时要在同一页允许 API 访问。',
        ],
        'godaddy' => [
            'label' => 'GoDaddy', 'class' => GoDaddy::class,
            'fields' => ['api_key' => ['label' => 'API Key'], 'api_secret' => ['label' => 'API Secret', 'secret' => true]],
            'hint' => '在 developer.godaddy.com/keys 创建 Production 的 Key。GoDaddy 只向满足条件的账户开放域名 API，测试不通过多半是这个原因。',
        ],
        'porkbun' => [
            'label' => 'Porkbun', 'class' => Porkbun::class,
            'fields' => ['api_key' => ['label' => 'API Key'], 'secret_key' => ['label' => 'Secret API Key', 'secret' => true]],
            'hint' => '在 porkbun.com/account/api 生成 Key。每个域名还要在 Domain Management 里打开「API ACCESS」，否则改不了 NS。',
        ],
        'dynadot' => [
            'label' => 'Dynadot', 'class' => Dynadot::class,
            'fields' => ['api_key' => ['label' => 'API Key', 'secret' => true]],
            'hint' => '在 Dynadot 的 Tools → API 生成 Key。若设置了 IP 白名单，请把服务器公网 IP 加进去。',
        ],
        'spaceship' => [
            'label' => 'Spaceship', 'class' => Spaceship::class,
            'fields' => ['api_key' => ['label' => 'API Key'], 'api_secret' => ['label' => 'API Secret', 'secret' => true]],
            'hint' => '在 Spaceship 的 API Manager 创建 Key，并勾选域名的读取和写入权限。',
        ],
        'namecheap' => [
            'label' => 'Namecheap', 'class' => Namecheap::class,
            'fields' => [
                'api_user' => ['label' => 'API 用户名'],
                'api_key' => ['label' => 'API Key', 'secret' => true],
                'client_ip' => ['label' => '调用 IP', 'required' => false, 'hint' => '留空用全局配置里的服务器 IP'],
            ],
            'hint' => '在 Namecheap 的 Profile → Tools → API Access 打开 API（Namecheap 对账户余额或域名数量有要求），并把服务器公网 IP 加入白名单。',
        ],
    ];

    /** @return array<string, string> key => name */
    public static function options(): array
    {
        return array_map(fn ($p) => $p['label'], self::PROVIDERS);
    }

    public static function make(string $provider, array $credentials): Registrar
    {
        $class = self::PROVIDERS[$provider]['class'] ?? throw new \InvalidArgumentException("未知的域名商：{$provider}");

        return new $class($credentials);
    }
}
