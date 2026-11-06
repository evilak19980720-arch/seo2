<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Models\RegistrarAccount;
use App\Services\Integrations\Cloudflare;
use App\Services\Integrations\IntegrationException;
use App\Services\Registrars\Registrar;
use App\Services\Sites\SiteProvisioner;
use Illuminate\Support\Facades\DB;

/** Mirrors the Cloudflare zone list into the domains table. */
class DomainSync
{
    public function __construct(protected ?Cloudflare $cf = null)
    {
        $this->cf ??= new Cloudflare;
    }

    /** @return array{added: int, updated: int, missing: int} */
    public function pull(): array
    {
        $zones = $this->cf->listZones();
        $added = $updated = 0;

        DB::transaction(function () use ($zones, &$added, &$updated) {
            foreach ($zones as $zone) {
                $domain = Domain::firstOrNew(['name' => Domain::normalize($zone['name'])]);
                $domain->exists ? $updated++ : $added++;
                $domain->fill(self::attributes($zone))->save();
            }
        });

        // Zones removed in Cloudflare stay listed (a site may still use them) but can't be picked.
        $missing = Domain::whereNotNull('cf_zone_id')->whereNotIn('cf_zone_id', array_column($zones, 'id'))
            ->update(['cf_status' => 'missing', 'cf_synced_at' => now()]);

        return compact('added', 'updated', 'missing');
    }

    /** Add a domain as a new Cloudflare zone and store it. */
    public function add(string $name): Domain
    {
        $name = Domain::normalize($name);
        if (! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $name)) {
            throw new \InvalidArgumentException("域名格式不正确：{$name}");
        }

        return Domain::updateOrCreate(['name' => $name], self::attributes($this->cf->createZone($name)));
    }

    /**
     * One step for a domain at a registrar: add it to Cloudflare (or reuse its zone when it is
     * already there), then point its name servers at the registrar to the zone's Cloudflare name servers.
     *
     * @return array{domain: Domain, changed: bool} changed = false when the NS already pointed there
     */
    public function connectFromRegistrar(string $name, Registrar|RegistrarAccount $account): array
    {
        $registrar = $account instanceof RegistrarAccount ? $account->registrar() : $account;
        $name = Domain::normalize($name);
        if (! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $name)) {
            throw new \InvalidArgumentException("域名格式不正确：{$name}");
        }
        $domain = Domain::firstWhere('name', $name);
        if (! $domain?->cf_zone_id || $domain->cf_status === 'missing' || count((array) $domain->name_servers) < 2) {
            try {
                $zone = $this->cf->createZone($name);
            } catch (IntegrationException $e) {
                // Already in this Cloudflare account: use its zone.
                $zone = collect($this->cf->listZones())->first(fn ($z) => Domain::normalize($z['name']) === $name) ?? throw $e;
            }
            $domain = Domain::updateOrCreate(['name' => $name], self::attributes($zone));
        }
        if ($account instanceof RegistrarAccount && $domain->registrar_account_id !== $account->id) {
            $domain->update(['registrar_account_id' => $account->id]);
        }
        $target = array_map('strtolower', (array) $domain->name_servers);
        $current = $registrar->nameServers($name);
        sort($target);
        sort($current);
        if ($current === $target) {
            return ['domain' => $domain, 'changed' => false];
        }
        $registrar->changeNameServers($name, $target);
        try {
            $this->cf->activationCheck($domain->cf_zone_id);
        } catch (\Throwable) {
            // Cloudflare checks on its own schedule anyway.
        }

        return ['domain' => $domain, 'changed' => true];
    }

    /**
     * Refresh zones still waiting for their name servers; once a zone is active,
     * finish its server setup (Origin CA certificate) if it was provisioned before.
     *
     * @return array<int, string> log lines
     */
    public function activatePending(SiteProvisioner $provisioner): array
    {
        $log = [];
        foreach (Domain::whereIn('cf_status', ['pending', 'initializing'])->whereNotNull('cf_zone_id')->get() as $domain) {
            try {
                $zone = $this->cf->zone($domain->cf_zone_id);
                $domain->update(self::attributes($zone));
                if ($zone['status'] === 'active' && $domain->cf_proxied) {
                    $provisioner->cloudflare($domain);
                    $log[] = "{$domain->name}: 已生效，证书已签发";
                }
            } catch (\Throwable $e) {
                $domain->recordError($e->getMessage());
                $log[] = "{$domain->name}: {$e->getMessage()}";
            }
        }

        return $log;
    }

    /** Remove locally; optionally delete the zone in Cloudflare too. Bound domains are refused. */
    public function remove(Domain $domain, bool $deleteZone = false): void
    {
        if ($domain->site()->exists()) {
            throw new \RuntimeException("{$domain->name} 已绑定网站「{$domain->site->name}」，请先删除网站");
        }
        if ($deleteZone && $domain->cf_zone_id && $domain->cf_status !== 'missing') {
            $this->cf->deleteZone($domain->cf_zone_id);
        }
        $domain->delete();
    }

    protected static function attributes(array $zone): array
    {
        return ['cf_zone_id' => $zone['id'], 'cf_status' => $zone['status'], 'name_servers' => $zone['name_servers'], 'cf_synced_at' => now()];
    }
}
