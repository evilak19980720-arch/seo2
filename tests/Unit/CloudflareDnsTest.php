<?php

namespace Tests\Unit;

use App\Services\Integrations\Cloudflare;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudflareDnsTest extends TestCase
{
    private function fakeZone(array $records): void
    {
        Http::fake(function (Request $r) use ($records) {
            return $r->method() === 'GET'
                ? Http::response(['success' => true, 'result' => $records, 'result_info' => ['total_pages' => 1]])
                : Http::response(['success' => true, 'result' => ['id' => 'new']]);
        });
    }

    public function test_pointing_apex_replaces_old_address_records(): void
    {
        $this->fakeZone([
            ['id' => 'old-a', 'type' => 'A', 'name' => 'ai-token.sbs', 'content' => '52.199.249.206'],
            ['id' => 'old-a2', 'type' => 'A', 'name' => 'ai-token.sbs', 'content' => '1.1.1.1'],
            ['id' => 'old-aaaa', 'type' => 'AAAA', 'name' => 'ai-token.sbs', 'content' => '::1'],
            ['id' => 'mx', 'type' => 'MX', 'name' => 'ai-token.sbs', 'content' => 'mail.x'],
            ['id' => 'www', 'type' => 'CNAME', 'name' => 'www.ai-token.sbs', 'content' => 'ai-token.sbs'],
        ]);

        (new Cloudflare('t'))->upsertRecord('z', 'A', 'ai-token.sbs', '43.107.44.216', proxied: true);

        $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH));
        $this->assertContains('PUT /client/v4/zones/z/dns_records/old-a', $sent);
        $this->assertContains('DELETE /client/v4/zones/z/dns_records/old-a2', $sent);
        $this->assertContains('DELETE /client/v4/zones/z/dns_records/old-aaaa', $sent);
        $this->assertNotContains('DELETE /client/v4/zones/z/dns_records/mx', $sent);
        $this->assertNotContains('DELETE /client/v4/zones/z/dns_records/www', $sent);
        $this->assertFalse($sent->contains(fn ($s) => str_starts_with($s, 'POST')));
    }

    public function test_cname_replaces_a_record_on_same_name(): void
    {
        $this->fakeZone([['id' => 'old-a', 'type' => 'A', 'name' => 'www.jogo.com', 'content' => '9.9.9.9']]);

        (new Cloudflare('t'))->upsertRecord('z', 'CNAME', 'www.jogo.com', 'jogo.com', proxied: true);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/old-a'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['type'] === 'CNAME');
    }

    public function test_existing_txt_value_is_not_duplicated(): void
    {
        $this->fakeZone([['id' => 't1', 'type' => 'TXT', 'name' => 'jogo.com', 'content' => '"google-site-verification=abc"']]);

        (new Cloudflare('t'))->upsertRecord('z', 'TXT', 'jogo.com', 'google-site-verification=abc');

        Http::assertSentCount(1);
    }

    public function test_page_cache_rule_is_added_once_and_other_rules_are_kept(): void
    {
        $existing = [
            ['id' => 'r1', 'description' => 'owner rule', 'expression' => 'true', 'action' => 'set_cache_settings', 'action_parameters' => ['cache' => false], 'enabled' => true, 'version' => '3'],
            ['id' => 'r2', 'description' => Cloudflare::HTML_CACHE_RULE, 'expression' => 'old', 'action' => 'set_cache_settings', 'action_parameters' => ['cache' => true]],
        ];
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['success' => true, 'result' => ['rules' => $existing]])
            : Http::response(['success' => true, 'result' => []]));

        (new Cloudflare('t'))->cacheHtml('z', 'galaxy.com.br');

        $put = collect(Http::recorded())->first(fn ($pair) => $pair[0]->method() === 'PUT')[0];
        $this->assertStringEndsWith('/zones/z/rulesets/phases/http_request_cache_settings/entrypoint', parse_url($put->url(), PHP_URL_PATH));
        $rules = $put->data()['rules'];
        $this->assertCount(2, $rules, 'the old platform rule is replaced, not added again');
        $this->assertSame(['description' => 'owner rule', 'expression' => 'true', 'action' => 'set_cache_settings', 'action_parameters' => ['cache' => false], 'enabled' => true], $rules[0]);
        $this->assertSame('(http.host in {"galaxy.com.br" "www.galaxy.com.br"} and http.request.method eq "GET")', $rules[1]['expression']);
        $this->assertSame(['cache' => true, 'edge_ttl' => ['mode' => 'respect_origin'], 'browser_ttl' => ['mode' => 'respect_origin']], $rules[1]['action_parameters']);
    }

    public function test_page_cache_rule_creates_the_first_rule_of_a_zone(): void
    {
        Http::fake(fn (Request $r) => $r->method() === 'GET'
            ? Http::response(['success' => false, 'errors' => [['code' => 10003, 'message' => 'could not find entrypoint ruleset in the http_request_cache_settings phase']]], 404)
            : Http::response(['success' => true, 'result' => []]));

        (new Cloudflare('t'))->cacheHtml('z', 'galaxy.com.br');

        $put = collect(Http::recorded())->first(fn ($pair) => $pair[0]->method() === 'PUT')[0];
        $this->assertCount(1, $put->data()['rules']);
    }
}
