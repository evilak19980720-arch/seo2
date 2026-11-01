<?php

namespace App\Services\Registrars;

/**
 * A domain registrar account: list its domains, read and change their name
 * servers. One driver per registrar (see Registrars::PROVIDERS).
 */
interface Registrar
{
    /** @return array<int, string> the account's domain names, lower case */
    public function listDomains(): array;

    /** @return array<int, string> the domain's current name servers, lower case */
    public function nameServers(string $domain): array;

    /** @param  array<int, string>  $nameServers  at least 2 host names */
    public function changeNameServers(string $domain, array $nameServers): void;
}
