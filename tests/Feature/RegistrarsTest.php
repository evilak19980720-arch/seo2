<?php

namespace Tests\Feature;

use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Filament\Resources\RegistrarAccounts\Pages\ManageRegistrarAccounts;
use App\Models\Domain;
use App\Models\DomainImport;
use App\Models\RegistrarAccount;
use App\Models\User;
use App\Services\Integrations\IntegrationException;
use App\Services\Registrars\Registrars;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class RegistrarsTest extends TestCase
{
    use RefreshDatabase;

    private const NS = ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'];

    public function test_name_com(): void
    {
        Http::fake([
            'api.name.com/v4/domains?*' => fn (Request $r) => Http::response($r['page'] == 1
                ? ['domains' => [['domainName' => 'Um.com']], 'nextPage' => 2]
                : ['domains' => [['domainName' => 'dois.com']]]),
            'api.name.com/v4/domains/um.com:setNameservers' => Http::response(['nameservers' => self::NS]),
            'api.name.com/v4/domains/um.com' => Http::response(['domainName' => 'um.com', 'nameservers' => ['NS1.NAME.COM', 'ns2.name.com']]),
        ]);
        $r = Registrars::make('namecom', ['username' => 'u', 'token' => 't']);

        $this->assertSame(['um.com', 'dois.com'], $r->listDomains());
        $this->assertSame(['ns1.name.com', 'ns2.name.com'], $r->nameServers('um.com'));
        $r->changeNameServers('um.com', self::NS);
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), ':setNameservers') && $q->method() === 'POST' && $q['nameservers'] === self::NS && $q->hasHeader('Authorization', 'Basic '.base64_encode('u:t')));
    }

    public function test_godaddy(): void
    {
        Http::fake([
            'api.godaddy.com/v1/domains?*' => Http::response([['domain' => 'um.com'], ['domain' => 'dois.com']]),
            'api.godaddy.com/v1/domains/um.com' => fn (Request $r) => $r->method() === 'GET' ? Http::response(['nameServers' => ['ns01.domaincontrol.com', 'ns02.domaincontrol.com']]) : Http::response(null, 204),
        ]);
        $r = Registrars::make('godaddy', ['api_key' => 'k', 'api_secret' => 's']);

        $this->assertSame(['um.com', 'dois.com'], $r->listDomains());
        $this->assertSame(['ns01.domaincontrol.com', 'ns02.domaincontrol.com'], $r->nameServers('um.com'));
        $r->changeNameServers('um.com', self::NS);
        Http::assertSent(fn (Request $q) => $q->method() === 'PATCH' && $q['nameServers'] === self::NS && $q->hasHeader('Authorization', 'sso-key k:s'));
    }

    public function test_godaddy_refusal_is_explained(): void
    {
        Http::fake(['api.godaddy.com/*' => Http::response(['code' => 'ACCESS_DENIED', 'message' => 'Authenticated user is not allowed access'], 403)]);
        $this->expectExceptionMessage('只向满足条件的账户开放');
        Registrars::make('godaddy', ['api_key' => 'k', 'api_secret' => 's'])->listDomains();
    }

    public function test_porkbun(): void
    {
        Http::fake([
            'api.porkbun.com/api/json/v3/domain/listAll' => Http::response(['status' => 'SUCCESS', 'domains' => [['domain' => 'um.com']]]),
            'api.porkbun.com/api/json/v3/domain/getNs/um.com' => Http::response(['status' => 'SUCCESS', 'ns' => ['curitiba.ns.porkbun.com', 'fortaleza.ns.porkbun.com']]),
            'api.porkbun.com/api/json/v3/domain/updateNs/um.com' => Http::response(['status' => 'SUCCESS']),
            'api.porkbun.com/api/json/v3/domain/updateNs/dois.com' => Http::response(['status' => 'ERROR', 'message' => 'Domain is not opted in to API access.'], 400),
        ]);
        $r = Registrars::make('porkbun', ['api_key' => 'pk', 'secret_key' => 'sk']);

        $this->assertSame(['um.com'], $r->listDomains());
        $this->assertSame(['curitiba.ns.porkbun.com', 'fortaleza.ns.porkbun.com'], $r->nameServers('um.com'));
        $r->changeNameServers('um.com', self::NS);
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'updateNs/um.com') && $q['ns'] === self::NS && $q['apikey'] === 'pk' && $q['secretapikey'] === 'sk');

        $this->expectExceptionMessage('API ACCESS');
        $r->changeNameServers('dois.com', self::NS);
    }

    public function test_dynadot(): void
    {
        Http::fake(['api.dynadot.com/api3.json*' => fn (Request $r) => Http::response(match ($r['command']) {
            'list_domain' => ['ListDomainInfoResponse' => ['ResponseCode' => 0, 'Status' => 'success', 'MainDomains' => [['Name' => 'um.com', 'NameServerSettings' => []], ['Name' => 'Dois.com']]]],
            'get_ns' => ['GetNsResponse' => ['ResponseCode' => '0', 'Status' => 'success', 'NsContent' => ['Host0' => 'ns1.dyna-ns.net', 'Host1' => 'ns2.dyna-ns.net', 'Host2' => '', 'NsName' => '']]],
            'set_ns' => $r['domain'] === 'um.com' ? ['SetNsResponse' => ['ResponseCode' => 0, 'Status' => 'success']] : ['SetNsResponse' => ['ResponseCode' => -1, 'Status' => 'error', 'Error' => 'invalid domain name']],
        })]);
        $r = Registrars::make('dynadot', ['api_key' => 'k']);

        $this->assertSame(['um.com', 'dois.com'], $r->listDomains());
        $this->assertSame(['ns1.dyna-ns.net', 'ns2.dyna-ns.net'], $r->nameServers('um.com'));
        $r->changeNameServers('um.com', self::NS);
        Http::assertSent(fn (Request $q) => $q['command'] === 'set_ns' && $q['ns0'] === self::NS[0] && $q['ns1'] === self::NS[1]);

        $this->expectExceptionMessage('invalid domain name');
        $r->changeNameServers('x.com', self::NS);
    }

    public function test_spaceship(): void
    {
        Http::fake([
            'spaceship.dev/api/v1/domains?*' => Http::response(['items' => [['name' => 'um.com']], 'total' => 1]),
            'spaceship.dev/api/v1/domains/um.com/nameservers' => Http::response(['provider' => 'custom', 'hosts' => self::NS]),
            'spaceship.dev/api/v1/domains/um.com' => Http::response(['name' => 'um.com', 'nameservers' => ['provider' => 'basic', 'hosts' => ['launch1.spaceship.net', 'launch2.spaceship.net']]]),
        ]);
        $r = Registrars::make('spaceship', ['api_key' => 'k', 'api_secret' => 's']);

        $this->assertSame(['um.com'], $r->listDomains());
        $this->assertSame(['launch1.spaceship.net', 'launch2.spaceship.net'], $r->nameServers('um.com'));
        $r->changeNameServers('um.com', self::NS);
        Http::assertSent(fn (Request $q) => $q->method() === 'PUT' && $q['provider'] === 'custom' && $q['hosts'] === self::NS && $q->hasHeader('X-API-Secret', 's'));
    }

    public function test_namecheap(): void
    {
        Settings::set('server_ip', '203.0.113.7');
        $ok = fn (string $inner) => '<?xml version="1.0" encoding="utf-8"?><ApiResponse Status="OK" xmlns="http://api.namecheap.com/xml.response"><Errors /><CommandResponse>'.$inner.'</CommandResponse></ApiResponse>';
        Http::fake(['api.namecheap.com/xml.response*' => fn (Request $r) => Http::response(match ($r['Command']) {
            'namecheap.domains.getList' => $ok('<DomainGetListResult><Domain ID="1" Name="um.com" /><Domain ID="2" Name="dois.co.uk" /></DomainGetListResult><Paging><TotalItems>2</TotalItems><CurrentPage>1</CurrentPage><PageSize>100</PageSize></Paging>'),
            'namecheap.domains.dns.getList' => $ok('<DomainDNSGetListResult Domain="um.com" IsUsingOurDNS="true"><Nameserver>dns1.registrar-servers.com</Nameserver><Nameserver>dns2.registrar-servers.com</Nameserver></DomainDNSGetListResult>'),
            'namecheap.domains.dns.setCustom' => $ok('<DomainDNSSetCustomResult Domain="dois.co.uk" Updated="true" />'),
        })]);
        $r = Registrars::make('namecheap', ['api_user' => 'eu', 'api_key' => 'k']);

        $this->assertSame(['um.com', 'dois.co.uk'], $r->listDomains());
        $this->assertSame(['dns1.registrar-servers.com', 'dns2.registrar-servers.com'], $r->nameServers('um.com'));
        $r->changeNameServers('dois.co.uk', self::NS);
        Http::assertSent(fn (Request $q) => $q['Command'] === 'namecheap.domains.dns.setCustom' && $q['SLD'] === 'dois' && $q['TLD'] === 'co.uk'
            && $q['Nameservers'] === implode(',', self::NS) && $q['ClientIp'] === '203.0.113.7' && $q['UserName'] === 'eu');
    }

    public function test_namecheap_whitelist_error_is_explained(): void
    {
        Http::fake(['api.namecheap.com/*' => Http::response('<?xml version="1.0"?><ApiResponse Status="ERROR" xmlns="http://api.namecheap.com/xml.response"><Errors><Error Number="1011150">Invalid request IP: 203.0.113.9</Error></Errors></ApiResponse>')]);
        $this->expectExceptionMessage('白名单');
        Registrars::make('namecheap', ['api_user' => 'eu', 'api_key' => 'k', 'client_ip' => '203.0.113.9'])->listDomains();
    }

    public function test_missing_credentials_are_named(): void
    {
        $this->expectException(IntegrationException::class);
        $this->expectExceptionMessage('secret_key');
        Registrars::make('porkbun', ['api_key' => 'pk'])->listDomains();
    }

    public function test_accounts_are_added_and_domains_connected_from_the_admin(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Settings::setMany(['cloudflare_api_token' => 't', 'cloudflare_account_id' => 'acc']);
        Http::fake([
            'api.porkbun.com/api/json/v3/domain/listAll' => Http::response(['status' => 'SUCCESS', 'domains' => [['domain' => 'um.com'], ['domain' => 'dois.com'], ['domain' => 'pronto.com']]]),
            'api.porkbun.com/api/json/v3/domain/getNs/*' => Http::response(['status' => 'SUCCESS', 'ns' => ['a.porkbun.com', 'b.porkbun.com']]),
            'api.porkbun.com/api/json/v3/domain/updateNs/*' => Http::response(['status' => 'SUCCESS']),
            'api.cloudflare.com/client/v4/zones' => fn (Request $r) => Http::response(['success' => true, 'result' => ['id' => 'z-'.$r['name'], 'name' => $r['name'], 'status' => 'pending', 'name_servers' => self::NS]]),
            'api.cloudflare.com/*' => Http::response(['success' => true, 'result' => []]),
        ]);

        Livewire::test(ManageRegistrarAccounts::class)
            ->callAction('create', ['provider' => 'porkbun', 'credentials_by' => ['porkbun' => ['api_key' => 'pk', 'secret_key' => 'sk']]])
            ->assertHasNoActionErrors();
        $account = RegistrarAccount::sole();
        $this->get('https://admin.test/admin/registrar-accounts')->assertOk()->assertSee('Porkbun');
        $this->get('https://admin.test/admin/domains')->assertOk()->assertSee('从域名商接入');
        $this->assertSame(['porkbun', 'Porkbun', ['api_key' => 'pk', 'secret_key' => 'sk']], [$account->provider, $account->name, $account->credentials]);

        Domain::create(['name' => 'pronto.com', 'cf_zone_id' => 'zp', 'cf_status' => 'active', 'name_servers' => self::NS]);
        Livewire::test(ListDomains::class)
            ->mountAction('registrar')
            ->assertSchemaStateSet(['account' => $account->id, 'domains' => ['dois.com', 'um.com']], 'mountedActionSchema0')
            ->set('mountedActions.0.data.provision', false)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(['dois.com', 'um.com'], Domain::where('registrar_account_id', $account->id)->orderBy('name')->pluck('name')->all());
        Http::assertSentCount(1 + 2 * 4 + 0); // list once (cached), then per domain: create zone, read NS, change NS, activation check
        $import = DomainImport::sole();
        $this->assertSame(['done', 2, 2, 2, []], [$import->status, $import->total, $import->done, count($import->ok), $import->failed], 'connected in the background with its progress saved');
        $this->get('https://admin.test/admin/domains')->assertOk()->assertSee('2 / 2（100%）', false)->assertSee('已完成');
    }

    public function test_many_domains_are_taken_all_at_once_and_connected_in_runs(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        Settings::setMany(['cloudflare_api_token' => 't', 'cloudflare_account_id' => 'acc']);
        $names = collect(range(1, DomainResource::LIST_LIMIT + 5))->map(fn ($i) => "site{$i}.com");
        Http::fake([
            'api.porkbun.com/api/json/v3/domain/listAll' => Http::response(['status' => 'SUCCESS', 'domains' => $names->map(fn ($d) => ['domain' => $d])->all()]),
            'api.porkbun.com/api/json/v3/domain/getNs/site7.com' => Http::response(['status' => 'ERROR', 'message' => 'Domain is locked'], 400),
            'api.porkbun.com/api/json/v3/domain/getNs/*' => Http::response(['status' => 'SUCCESS', 'ns' => self::NS]),
            'api.cloudflare.com/client/v4/zones' => fn (Request $r) => Http::response(['success' => true, 'result' => ['id' => 'z-'.$r['name'], 'name' => $r['name'], 'status' => 'pending', 'name_servers' => self::NS]]),
            'api.cloudflare.com/*' => Http::response(['success' => true, 'result' => []]),
        ]);
        $account = RegistrarAccount::create(['provider' => 'porkbun', 'name' => 'Porkbun', 'credentials' => ['api_key' => 'pk', 'secret_key' => 'sk'], 'is_active' => true]);

        Livewire::test(ListDomains::class)
            ->mountAction('registrar')
            ->assertSchemaStateSet(['all' => true], 'mountedActionSchema0')
            ->set('mountedActions.0.data.provision', false)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $import = DomainImport::sole();
        $this->assertSame(['done', $names->count(), $names->count(), $names->count() - 1], [$import->status, $import->total, $import->done, count($import->ok)]);
        $this->assertStringStartsWith('site7.com：', $import->failed[0]);
        $this->get('https://admin.test/admin/domains')->assertOk()->assertSee('失败 1')->assertSee('查看失败的域名');
    }
}
