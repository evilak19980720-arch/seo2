<?php

namespace Tests\Unit;

use App\Models\Domain;
use App\Models\Site;
use App\Services\Content\LanguageGuard;
use App\Services\Content\ReferenceScrubber;
use App\Services\Render\CssShaper;
use App\Services\Render\MarkupScrambler;
use App\Services\Render\ScriptShaper;
use Tests\TestCase;

class FootprintAndLanguageTest extends TestCase
{
    protected bool $seed = false;

    public function test_language_guard_finds_foreign_scripts_and_sentences_in_any_language(): void
    {
        $vi = new LanguageGuard('vi', ['w9bet', 'Lord of the Ocean Magic', 'Greentube', 'Sharky']);
        $this->assertSame(['老虎机'], $vi->problems('Sharky là trò chơi老虎机 của Greentube, ra mắt năm 2002.'));
        $this->assertNotEmpty($vi->problems('w9bet – Cassino online, slots e apostas esportivas em uma só plataforma'));
        $this->assertNotEmpty($vi->problems('A player holding a phone with a clean game lobby menu, categories arranged in a simple grid'));
        // Names in another language and short labels are fine.
        $this->assertTrue($vi->clean('Lord of the Ocean Magic là slot của Greentube với 10 dòng thanh toán.'));
        $this->assertTrue($vi->clean('Lord of the Ocean Magic'));
        $this->assertSame('Sharky là trò chơi của Greentube, ra mắt năm 2002.', $vi->strip('Sharky là trò chơi老虎机 của Greentube, ra mắt năm 2002.'));

        $pt = new LanguageGuard('pt-BR', ['Fortune Tiger', 'PG Soft']);
        $this->assertTrue($pt->clean('Fortune Tiger é um slot da PG Soft com multiplicadores.'));
        $this->assertNotEmpty($pt->problems('This game has a free spins feature and a bonus round.'));

        $en = new LanguageGuard('en');
        $this->assertNotEmpty($en->problems('Este site não oferece apostas com dinheiro real para todos.'));
        $this->assertTrue($en->clean('Play for fun and take breaks every single day.'));

        $th = new LanguageGuard('th', ['Fortune Tiger']);
        $this->assertSame(['老虎机'], $th->problems('Fortune Tiger เป็นสล็อตยอดนิยม 老虎机'));
    }

    public function test_css_shaper_keeps_rules_and_cascade_but_changes_the_shape(): void
    {
        $css = '.a{margin:0;margin-top:4px}.b,.c{color:#ffffff;padding:0.5rem;display:flex}@media (min-width:600px){.a{width:50%;height:2px}}';
        $one = (new CssShaper('one'))->shape($css);
        $two = (new CssShaper('two'))->shape($css);
        $this->assertNotSame($one, $two);
        foreach ([$one, $two] as $out) {
            // Shorthand before longhand stays in that order.
            $this->assertMatchesRegularExpression('/margin:\s*0;\s*margin-top:\s*4px/', $out);
            $this->assertStringContainsString('@media (min-width:600px)', $out);
            $this->assertSame(substr_count($out, '{'), substr_count($out, '}'));
        }
        // Something it cannot read comes back unchanged.
        $this->assertSame('.a{b{c:d}}', (new CssShaper('x'))->shape('.a{b{c:d}}'));
    }

    public function test_script_shaper_renames_locals_and_keeps_strings_and_properties(): void
    {
        $js = "(function(){var r=document.currentScript.parentNode,q=r.querySelector('[data-q]');function run(){var t=(q&&q.value||'').toLowerCase().replace(/[̀-ͯ]/g,'');r.hidden=!t}q.addEventListener('input',run);t={left:1}})();";
        $a = (new ScriptShaper('a'))->shape($js);
        $b = (new ScriptShaper('b'))->shape($js);
        $this->assertNotSame($a, $b);
        foreach ([$a, $b] as $out) {
            $this->assertStringContainsString('.querySelector(', $out);
            $this->assertStringContainsString('.addEventListener(', $out);
            $this->assertStringContainsString('{left:1}', $out);
            $this->assertStringContainsString('/[̀-ͯ]/g', $out);
            $this->assertMatchesRegularExpression('/[\'"]\[data-q\][\'"]/', $out);
        }
    }

    public function test_markup_scrambler_renames_consistently_across_html_css_and_scripts(): void
    {
        $site = new Site;
        $site->id = 7;
        $s = new MarkupScrambler($site);
        $css = $s->css('.lobby{color:#fff}[data-tab]{gap:1px}#cookie{top:0}:root{--c-bg:#000}.x{background:var(--c-bg)}');
        $html = $s->html('<div class="lobby" data-tab="all" id="cookie" style="--c-bg:red"><a href="#cookie">x</a><script>(function(){var b=document.getElementById(\'cookie\');b.classList.add(\'lobby\');b.querySelectorAll(\'[data-tab]\')})();</script></div>');
        preg_match('/class="([^"]+)"/', $html, $class);
        preg_match('/\sid="([^"]+)"/', $html, $id);
        preg_match('/\sdata-([\w-]+)="all"/', $html, $data);
        $this->assertNotSame('lobby', $class[1]);
        $this->assertStringContainsString('.'.$class[1], $css);
        $this->assertStringContainsString('#'.$id[1], $css);
        $this->assertStringContainsString('[data-'.$data[1].']', $css);
        $this->assertStringContainsString('href="#'.$id[1].'"', $html);
        $this->assertStringContainsString("getElementById('{$id[1]}')", str_replace('"', "'", $html));
        $this->assertStringContainsString("classList.add('{$class[1]}')", str_replace('"', "'", $html));
        $this->assertStringNotContainsString('--c-bg', $css.$html);
        $this->assertStringContainsString('#fff', strtolower($css), 'colours are not ids');

        // A BEM modifier ("--centered") is part of the class name, not a custom property.
        $bem = $s->css('.hero--centered{text-align:center}');
        $tag = $s->html('<section class="hero--centered"></section>');
        preg_match('/class="([^"]+)"/', $tag, $alias);
        $this->assertStringContainsString('.'.$alias[1], $bem);
    }

    public function test_reference_brand_and_addresses_are_replaced_by_the_sites_own(): void
    {
        $site = new Site(['name' => 'Lucky Star', 'product_name' => 'Lucky Star', 'reference_url' => 'https://www.w9bet.com/vi/']);
        $site->setRelation('domain', new Domain(['name' => 'luckystar.sbs']));
        $s = new ReferenceScrubber($site, ['Slither.io', 'PG Soft']);

        $this->assertSame('Truy cập luckystar.sbs để chơi Lucky Star.', $s->text('Truy cập W9bet.com để chơi W9bet.'));
        $this->assertSame('Tra cứu tại luckystar.sbs', $s->text('Tra cứu tại https://vipwin-tracuutenmien.com/check'));
        $this->assertSame('Lucky Star', $s->text('Lucky Star'));
        $this->assertSame('Email: hoặc help@luckystar.sbs', $s->text('Email: cskh@w9bet.com hoặc help@luckystar.sbs'), "the reference's contact address goes");
        // Own names, platforms, e-mail addresses, numbers and file names stay.
        foreach (['Chơi Slither.io và game của pgsoft.com', 'Theo dõi trên t.me/luckystar hoặc facebook.com', 'Tỷ lệ 1.5x, ảnh banner.png', 'Ghé luckystar.sbs/khuyen-mai'] as $keep) {
            $this->assertSame($keep, $s->text($keep));
        }
        $this->assertSame('<p>Xem trang chính và <a href="https://facebook.com/x">FB</a></p>', $s->links('<p>Xem <a href="https://w9bet.com/home" rel="nofollow">trang chính</a> và <a href="https://facebook.com/x">FB</a></p>'));

        // A plain-word reference label is only replaced as an address, never as a word.
        $plain = new Site(['name' => 'Lucky Star', 'reference_url' => 'https://jogos.com.br/']);
        $plain->setRelation('domain', new Domain(['name' => 'luckystar.com.br']));
        $this->assertSame('Os melhores jogos em luckystar.com.br', (new ReferenceScrubber($plain))->text('Os melhores jogos em jogos.com.br'));

        // A reference that shares the site's own name is left alone.
        $same = new Site(['name' => 'W9bet', 'reference_url' => 'https://w9bet.com/']);
        $same->setRelation('domain', new Domain(['name' => 'w9bet.sbs']));
        $this->assertSame('W9bet là thương hiệu', (new ReferenceScrubber($same))->text('W9bet là thương hiệu'));
    }
}
