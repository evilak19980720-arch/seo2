<?php

namespace Tests\Feature;

use App\Models\AiProvider;
use App\Models\Alert;
use App\Models\GenerationTask;
use App\Services\Content\SeoRules;
use App\Services\Render\MarkupScrambler;
use App\Services\Render\SchemaValidator;
use App\Services\Render\SeoHead;
use App\Services\Render\SiteRenderer;
use App\Services\Render\StaticSiteBuilder;
use App\Services\Render\ThemeContext;
use App\Services\Sites\SiteGenerator;
use App\Services\Stats\SearchConsoleSync;
use App\Services\Theme\DesignConfigValidator;
use App\Services\Theme\Variants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SeoOptimizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rules_detect_weak_meta_seasons_claims_and_account_labels(): void
    {
        $this->assertTrue(SeoRules::weakTitle('55BMW', '55BMW'));
        $this->assertTrue(SeoRules::weakTitle(' 55bmw ', '55BMW'));
        $this->assertFalse(SeoRules::weakTitle('55BMW – free online card and slot games', '55BMW'));
        $this->assertTrue(SeoRules::weakDescription('55BMW', '55BMW'));

        $this->assertTrue(SeoRules::seasonal('Welcome Spring with 55BMW!'));
        $this->assertTrue(SeoRules::seasonal('Promoção de Natal'));
        $this->assertFalse(SeoRules::seasonal('Galaxy Run: corrida espacial'));

        $facts = 'Product: Galaxy Run. Free to play. Specs: 3 game modes';
        $this->assertNotEmpty(SeoRules::unsupportedClaims('First deposit bonus 198 get 198!', $facts));
        $this->assertNotEmpty(SeoRules::unsupportedClaims('Withdrawals in 3 minutes.', $facts));
        $this->assertNotEmpty(SeoRules::unsupportedClaims("Asia's leading gaming house.", $facts));
        $this->assertNotEmpty(SeoRules::unsupportedClaims('O melhor jogo do Brasil.', $facts));
        $this->assertSame([], SeoRules::unsupportedClaims('Choose between 3 game modes.', $facts), 'figures from the profile are fine');
        $this->assertSame('Race between planets.', SeoRules::stripClaims('Race between planets. Win a 10 million jackpot today!', $facts));
        $html = SeoRules::stripClaimsHtml('<h2>Why</h2><p>Fast races.</p><ul><li>Guaranteed 100% cashback</li><li>Online mode</li></ul>', $facts);
        $this->assertStringNotContainsString('cashback', $html);
        $this->assertStringContainsString('<li>Online mode</li>', $html);

        $this->assertSame('About 55BMW', SeoRules::navLabel('About 55BMW - Your Ultimate Gaming Destination'));
        $this->assertSame('FAQ', SeoRules::navLabel('FAQ'));
        foreach (['Sign Up Now', 'Login', 'Cadastre-se', 'Regístrate', 'Đăng ký', '注册'] as $label) {
            $this->assertTrue(SeoRules::accountLabel($label), $label);
        }
        $this->assertFalse(SeoRules::accountLabel('Baixar grátis'));
    }

    public function test_admin_title_and_description_are_kept_exactly(): void
    {
        $this->fakeAi();
        $site = $this->makeSite(['title' => 'Galaxy Run', 'description' => 'Galaxy Run']);

        app(SiteGenerator::class)->ensureMeta($site);

        $this->assertSame('Galaxy Run', $site->fresh()->title, 'what the admin typed is never rewritten');
        $this->assertSame('Galaxy Run', $site->fresh()->description);
    }

    public function test_empty_admin_title_is_filled_without_joins(): void
    {
        $this->fakeAi();
        $site = $this->makeSite(['title' => null, 'description' => null]);

        app(SiteGenerator::class)->ensureMeta($site);

        $this->assertSame('Galaxy Run: jogo de corrida espacial grátis', $site->fresh()->title);
        $this->assertSame('Baixe Galaxy Run e corra entre planetas.', $site->fresh()->description, 'an empty description is written by the AI');

        // Admin title kept, description left empty: only the description is filled.
        $site->forceFill(['title' => 'Meu título', 'description' => null])->save();
        app(SiteGenerator::class)->ensureMeta($site->fresh());
        $this->assertSame('Meu título', $site->fresh()->title);
        $this->assertSame('Baixe Galaxy Run e corra entre planetas.', $site->fresh()->description);
    }

    public function test_home_uses_the_admin_meta_and_columns_use_their_own_name(): void
    {
        $long = 'Galaxy Run — o jogo de corrida espacial mais divertido para jogar no celular, grátis e sem cadastro';
        $site = $this->makeSite(['title' => $long, 'description' => 'Galaxy Run', 'status' => 'live']);
        $site->pages()->create(['type' => 'home', 'slug' => '', 'title' => 'Galaxy Run', 'meta_title' => 'Outra coisa', 'meta_description' => 'Outra descrição', 'content' => []]);
        $site->pages()->create(['type' => 'about', 'slug' => 'sobre', 'title' => 'Sobre', 'content' => []]);

        app(StaticSiteBuilder::class)->buildAll($site->fresh());
        $dir = StaticSiteBuilder::dirFor($site);
        $html = file_get_contents($dir.'/index.html');

        preg_match('#<title>(.*?)</title>#', $html, $title);
        preg_match('#<meta name="description" content="([^"]*)"#', $html, $description);
        $this->assertSame($long, html_entity_decode($title[1]), 'no brand, tagline or truncation');
        $this->assertSame('Galaxy Run', html_entity_decode($description[1]));

        preg_match('#<title>(.*?)</title>#', file_get_contents($dir.'/sobre/index.html'), $about);
        $this->assertSame('Sobre', html_entity_decode($about[1]));
    }

    public function test_the_reference_sites_brand_and_address_never_reach_the_pages(): void
    {
        $site = $this->makeSite(['domain' => 'galaxy-run.com.br', 'status' => 'live', 'reference_url' => 'https://www.w9bet.com/']);
        $site->pages()->create(['type' => 'home', 'slug' => '', 'title' => 'Galaxy Run', 'content' => []]);
        $site->pages()->create(['type' => 'about', 'slug' => 'sobre', 'title' => 'Sobre', 'meta_description' => 'Conheça o W9bet e jogue em W9bet.com com segurança e diversão todos os dias.', 'content' => [
            'prose' => ['html' => '<p>Acesse <a href="https://w9bet.com/cadastro">W9bet.com</a> ou fale com cskh@w9bet.com.</p>'],
        ]]);

        app(StaticSiteBuilder::class)->buildAll($site->fresh());
        $html = file_get_contents(StaticSiteBuilder::dirFor($site).'/sobre/index.html');

        $this->assertStringNotContainsStringIgnoringCase('w9bet', $html);
        $this->assertStringContainsString('Conheça o Galaxy Run e jogue em galaxy-run.com.br', html_entity_decode($html));
    }

    public function test_inner_pages_never_repeat_the_home_description_or_each_other(): void
    {
        $home = 'Galaxy Run é o jogo de corrida espacial para celular: desvie de asteroides, colete estrelas e suba no ranking.';
        $site = $this->makeSite(['description' => $home, 'status' => 'live']);
        $site->pages()->create(['type' => 'home', 'slug' => '', 'title' => 'Galaxy Run', 'content' => []]);
        // Weak or missing own descriptions, and two pages that would fall back to the same text.
        $site->pages()->create(['type' => 'about', 'slug' => 'sobre', 'title' => 'Sobre', 'meta_description' => 'Sobre', 'content' => []]);
        $site->pages()->create(['type' => 'contact', 'slug' => 'contato', 'title' => 'Contato', 'content' => []]);
        $site->pages()->create(['type' => 'faq', 'slug' => 'faq', 'title' => 'FAQ', 'content' => ['faq' => ['items' => [['question' => 'É grátis?', 'answer' => 'Sim, Galaxy Run é gratuito para baixar e jogar, com itens opcionais que nunca são obrigatórios para avançar.']]]]]);

        app(StaticSiteBuilder::class)->buildAll($site->fresh());
        $dir = StaticSiteBuilder::dirFor($site);
        $descriptions = [];
        foreach (['', 'sobre/', 'contato/', 'faq/'] as $path) {
            preg_match('#<meta name="description" content="([^"]*)"#', file_get_contents("{$dir}/{$path}index.html"), $m);
            $descriptions[$path] = html_entity_decode($m[1]);
        }

        $this->assertSame($home, $descriptions['']);
        $this->assertCount(4, array_unique($descriptions), 'every page has a description of its own');
        $this->assertStringStartsWith('Sim, Galaxy Run é gratuito', $descriptions['faq/'], 'taken from the page\'s own copy');
        $this->assertStringStartsWith('Sobre', $descriptions['sobre/'], 'a page with no copy leads with its own title');
    }

    public function test_excerpts_end_on_a_word_or_a_sentence(): void
    {
        $this->assertSame('Bonus paid on the 7th.', SeoHead::limit('Bonus paid on the 7th. The next one is on the 27th of each month.', 34));
        $this->assertSame('Member Day Mystery Bonus distribution…', SeoHead::limit('Member Day Mystery Bonus distribution and Reward Center claim', 40));
    }

    public function test_writing_traces_never_reach_visitors(): void
    {
        $this->assertSame('Jili makes slots.', SeoRules::stripTraces("The brand profile does not include Jili's founding date or licence. Jili makes slots."));
        $this->assertSame('It has wilds.', SeoRules::stripTraces('Based on the provided information, the game is fun. It has wilds.'));
        $this->assertSame('O jogo é divertido.', SeoRules::stripTraces('O perfil da marca não informa a data de fundação. O jogo é divertido.'));
        $this->assertSame('Boa sorte.', SeoRules::stripTraces('Jogue [brand] agora. Boa sorte.'));
        $this->assertSame('Our games load fast. Players love the profile page.', SeoRules::stripTraces('Our games load fast. Players love the profile page.'));
        $this->assertSame('<h2>Note</h2><p>Real copy.</p>', SeoRules::stripTracesHtml('<h2>Note</h2><p>The company information does not mention a founder.</p><p>Real copy.</p>'));
        $this->assertSame('', SeoRules::stripClaims('No data: not provided in the brand profile.', ''), 'claim filters drop traces too');
    }

    public function test_joined_brand_is_taken_off_column_names(): void
    {
        $this->assertSame('Jogos', SeoRules::bareTitle('Jogos – Galaxy Run', ['Galaxy Run']));
        $this->assertSame('Jogos', SeoRules::bareTitle('Galaxy Run | Jogos', ['Galaxy Run']));
        $this->assertSame('Jogos', SeoRules::bareTitle('Jogos: Galaxy Run', ['galaxy run']));
        $this->assertSame('Sobre', SeoRules::bareTitle('Sobre o Galaxy Run', ['Galaxy Run']));
        $this->assertSame('', SeoRules::bareTitle('Galaxy Run', ['Galaxy Run']), 'only the brand: the caller takes the default name');
        $this->assertSame('Games', SeoRules::bareTitle('Games at Galaxy Run', ['Galaxy Run']));
        $this->assertSame('Game Lobby', SeoRules::bareTitle('Galaxy Run Game Lobby', ['Galaxy Run']));
        $this->assertSame('News', SeoRules::bareTitle("Galaxy Run's News", ['Galaxy Run']));
        $this->assertSame('Juegos', SeoRules::bareTitle('Juegos de Galaxy Run', ['Galaxy Run']));
        $this->assertSame('游戏大厅', SeoRules::bareTitle('Galaxy Run游戏大厅', ['Galaxy Run']));
        $this->assertSame('Galaxy Runner tips', SeoRules::bareTitle('Galaxy Runner tips', ['Galaxy Run']), 'a longer word is not the brand');
        $this->assertSame('Dicas – Truques', SeoRules::bareTitle('Dicas – Truques', ['Galaxy Run']));
    }

    public function test_empty_lists_are_noindexed_and_left_out_of_menus_and_sitemap(): void
    {
        $this->fakeAi();
        $site = $this->makeSite();
        app(SiteGenerator::class)->run(GenerationTask::create(['site_id' => $site->id, 'type' => 'full']));
        $dir = StaticSiteBuilder::dirFor($site);

        $blog = file_get_contents("{$dir}/blog/index.html");
        $this->assertStringNotContainsString('noindex', $blog, 'no page carries a noindex tag (user 2026-11-03)');
        $this->assertStringContainsString('Novidades, guias e dicas sobre Galaxy Run', $blog);
        $updates = file_get_contents("{$dir}/novidades/index.html");
        $this->assertStringNotContainsString('noindex', $updates);

        $home = file_get_contents("{$dir}/index.html");
        $this->assertStringNotContainsString('href="/blog/"', $home);
        $this->assertStringNotContainsString('href="/novidades/"', $home);
        $sitemap = file_get_contents("{$dir}/sitemap.xml");
        $this->assertStringNotContainsString('/blog/', $sitemap);
        $this->assertStringNotContainsString('/novidades/', $sitemap);
    }

    public function test_images_are_not_repeated_and_ctas_never_point_to_the_page_itself(): void
    {
        Storage::fake('public');
        $png = imagecreatetruecolor(800, 500);
        ob_start();
        imagepng($png);
        Storage::disk('public')->put('brand/one.png', ob_get_clean());

        $site = $this->makeSite(['status' => 'live', 'domain' => 'cta.com.br'], [
            'media' => [['type' => 'image', 'path' => 'brand/one.png', 'alt' => 'Tela inicial do jogo']],
            'cta_links' => [['label' => 'Sign Up Now', 'url' => 'https://cta.com.br/']],
        ]);
        $site->update(['design_config' => ['pages' => ['home' => [['block' => 'hero', 'variant' => 'split'], ['block' => 'card_grid', 'variant' => 'grid'], ['block' => 'gallery', 'variant' => 'grid'], ['block' => 'cta', 'variant' => 'band']]]]]);
        $site->pages()->create(['type' => 'home', 'slug' => '', 'title' => 'Galaxy Run', 'content' => [
            'card_grid' => ['items' => [['title' => 'JILI Slot'], ['title' => 'PG Slot'], ['title' => 'Live Casino']]],
        ]]);
        $site->pages()->create(['type' => 'product', 'slug' => 'sobre-o-jogo', 'title' => 'Sobre o jogo', 'content' => []]);

        app(StaticSiteBuilder::class)->buildAll($site->fresh());
        $html = file_get_contents(StaticSiteBuilder::dirFor($site).'/index.html');

        $main = substr($html, strpos($html, '<main'), strpos($html, '</main>') - strpos($html, '<main'));
        preg_match_all('#<img [^>]*src="(/media/[^"]+)"#', $main, $imgs);
        $this->assertSame(1, count(array_unique(array_map(fn ($s) => preg_replace('/-\d+\.\w+$/', '', $s), $imgs[1]))));
        $this->assertSame(1, substr_count($main, 'alt="Tela inicial do jogo"'));
        $this->assertStringNotContainsString('alt="JILI Slot"', $main);

        $this->assertStringNotContainsString('href="https://cta.com.br/"', substr($html, strpos($html, '<body')));
        $this->assertStringNotContainsString('Sign Up', $html);
        $this->assertStringContainsString('href="/sobre-o-jogo/"', $main, 'the CTA falls back to an inner page');
    }

    public function test_market_locale_faq_schema_robots_and_tracking_path(): void
    {
        $site = $this->makeSite(['locale' => 'en-US', 'target_country' => 'PH', 'status' => 'live']);
        $site->update(['design_config' => ['pages' => ['faq' => [['block' => 'faq', 'variant' => 'list']]]]]);
        $site->pages()->create(['type' => 'home', 'slug' => '', 'title' => 'Galaxy Run', 'content' => []]);
        $site->pages()->create(['type' => 'faq', 'slug' => 'faq', 'title' => 'FAQ', 'content' => ['faq' => ['items' => [['question' => 'Is it free?', 'answer' => 'Yes.']]]]]);
        $site->ads()->create(['name' => 'a', 'position' => 'top', 'code' => '<div class="hero">ad</div>', 'is_active' => true]);

        app(StaticSiteBuilder::class)->buildAll($site->fresh());
        $dir = StaticSiteBuilder::dirFor($site);
        $faq = file_get_contents("{$dir}/faq/index.html");

        $this->assertStringContainsString('<html lang="en-PH">', $faq);
        $this->assertStringContainsString('content="en_PH"', $faq);
        $this->assertStringContainsString('"@type":"FAQPage"', $faq);
        $this->assertStringContainsString('"@type":"WebPage"', $faq);
        $this->assertSame([], SchemaValidator::check($faq));

        $robots = file_get_contents("{$dir}/robots.txt");
        // Each site writes "allow all" its own way ("Allow: /" or an empty "Disallow:"), and may leave
        // AI search bots to the "*" group; either way they may crawl.
        $allowAll = '(?:Allow: \/|Disallow:[ \t]*(?:\n|$))';
        if (str_contains($robots, 'OAI-SearchBot')) {
            $this->assertMatchesRegularExpression("/User-agent: OAI-SearchBot\n(?:User-agent: [^\n]+\n)*{$allowAll}/", $robots);
        } else {
            $this->assertMatchesRegularExpression("/User-agent: \\*\n{$allowAll}/", $robots);
        }
        $this->assertMatchesRegularExpression('/User-agent: GPTBot.*?Disallow: \/\n/s', $robots);
        $prefix = SiteRenderer::trackingPrefix($site);
        $this->assertStringNotContainsString("/{$prefix}/", $robots, 'the tracking path is not named in robots.txt (a shared footprint)');
        $this->assertStringContainsString("/{$prefix}/ad", file_get_contents("{$dir}/index.html"));
        $this->assertStringNotContainsString('/_t/', file_get_contents("{$dir}/index.html"));
        $this->call('POST', "https://{$site->domain->name}/{$prefix}/ad", [], [], [], [], 'ad=1&site='.$site->id.'&e=imp')->assertNoContent();
    }

    public function test_each_site_gets_its_own_class_names_and_assets(): void
    {
        config(['platform.randomize_markup' => true]);
        $a = $this->makeSite(['status' => 'live']);
        $b = $this->makeSite(['status' => 'live']);
        foreach ([$a, $b] as $site) {
            $site->pages()->create(['type' => 'home', 'slug' => '', 'title' => 'Galaxy Run', 'content' => []]);
            $site->ads()->create(['name' => 'a', 'position' => 'top', 'code' => '<div class="hero">third-party</div>', 'is_active' => true]);
            app(StaticSiteBuilder::class)->buildAll($site->fresh());
        }
        $htmlA = file_get_contents(StaticSiteBuilder::dirFor($a).'/index.html');
        $htmlB = file_get_contents(StaticSiteBuilder::dirFor($b).'/index.html');

        $this->assertStringNotContainsString('class="hero ', $htmlA);
        $this->assertStringNotContainsString('/_theme/', $htmlA);
        $this->assertStringContainsString('<div class="hero">third-party</div>', $htmlA, 'ad code is untouched');
        // Inline scripts are renamed with the markup, so no class or data name of the theme shows through.
        $this->assertStringNotContainsString('banner__track', $htmlA);
        $this->assertStringNotContainsString('data-tab', $htmlA);

        preg_match('#href="/assets/(s[0-9a-f]+\.css)"#', $htmlA, $css);
        $this->assertNotEmpty($css);
        $stylesheet = file_get_contents(StaticSiteBuilder::dirFor($a).'/assets/'.$css[1]);
        preg_match_all('#\sclass="([^"]*)"#', preg_replace('#<template.*?</template>#s', '', $htmlA), $classes);
        $vocabulary = MarkupScrambler::vocabulary();
        foreach (array_unique(preg_split('/\s+/', implode(' ', $classes[1]))) as $class) {
            $this->assertNotContains($class, $vocabulary, "theme class {$class} was not renamed");
        }
        $this->assertStringNotContainsString('.hero__lead', $stylesheet);

        preg_match('#<header class="([^" ]+)#', $htmlA, $navA);
        preg_match('#<header class="([^" ]+)#', $htmlB, $navB);
        $this->assertNotSame($navA[1], $navB[1], 'two sites do not share class names');
    }

    public function test_thin_pages_are_rewritten_three_times_then_kept_out_of_menus(): void
    {
        config(['platform.page_min_words' => 400]);
        $this->fakeAi();
        $site = $this->makeSite();
        $generator = app(SiteGenerator::class);
        $generator->generateDesign($site);
        $generator->generatePages($site->fresh());

        $product = $site->pages()->where('type', 'product')->first();
        $this->assertTrue($product->noindex, 'the fake AI only returns a few words');
        $this->assertFalse($site->pages()->where('type', 'contact')->first()->noindex, 'contact pages have no length rule');
        $calls = collect(Http::recorded())->filter(fn ($r) => str_contains((string) $r[0]->body(), 'Write the core pages'));
        $this->assertCount(4, $calls, 'a thin page is rewritten three times with feedback');
        $this->assertStringContainsString('feedback', (string) $calls->last()[0]->body());
        $this->assertStringContainsString('write it yourself from the brand profile', (string) $calls->last()[0]->body(), 'the last rewrite works from the positioning when the reference has nothing');

        $renderer = new SiteRenderer($site->fresh(), $this->tmp);
        $html = $renderer->renderPage($site->pages()->where('type', 'home')->first());
        $header = substr($html, 0, strpos($html, '<main'));
        $visible = collect($renderer->ctx->design['menu'] ?? [])->diff($renderer->ctx->hidden)->count();
        if ($visible >= ThemeContext::MIN_MENU) {
            $this->assertStringNotContainsString('href="/sobre-o-jogo/"', $header, 'noindexed pages are not in the menu');
        } else {
            // A menu that would be left with fewer than four entries keeps its thin pages (hi79bet.top had one entry).
            $this->assertStringContainsString('href="/sobre-o-jogo/"', $header, 'a short menu keeps its thin pages');
        }
    }

    public function test_the_home_page_is_never_noindexed(): void
    {
        config(['platform.page_min_words' => 400]);
        $this->fakeAi();
        $site = $this->makeSite();
        $generator = app(SiteGenerator::class);
        $generator->generateDesign($site);
        $generator->generatePages($site->fresh());
        $home = $site->pages()->where('type', 'home')->first();

        $this->assertFalse($home->noindex, 'a thin home page is retried but stays indexed');
        $home->update(['noindex' => true]); // saved by an older version
        $html = (new SiteRenderer($site->fresh(), $this->tmp))->renderPage($home->fresh());
        $this->assertStringContainsString('<meta name="robots" content="index, follow', $html);
    }

    public function test_home_heading_drops_seasonal_headlines_and_unbacked_claims(): void
    {
        AiProvider::create(['name' => 'fake', 'driver' => 'openai', 'base_url' => 'https://ai.test/v1', 'api_key' => 'k', 'model' => 'm', 'is_default' => true, 'is_active' => true]);
        Http::fake(['ai.test/*' => fn ($request) => Http::response(['choices' => [['message' => ['content' => json_encode(['pages' => [
            'home' => ['title' => 'Início', 'blocks' => ['hero' => ['heading' => 'Bem-vindo à primavera!', 'subheading' => 'Corra entre planetas. Saque em 3 minutos garantido!', 'cta_label' => 'Cadastre-se']]],
        ]])]]], 'usage' => []])]);
        $site = $this->makeSite(['title' => 'Galaxy Run: jogo de corrida espacial grátis', 'description' => str_repeat('Galaxy Run corrida espacial. ', 4)]);

        app(SiteGenerator::class)->generatePages($site);
        $hero = $site->pages()->where('type', 'home')->first()->content['hero'];

        $this->assertSame('Galaxy Run: jogo de corrida espacial grátis', $hero['heading']);
        $this->assertSame('Bem-vindo à primavera!', $hero['eyebrow']);
        $this->assertSame('Corra entre planetas.', $hero['subheading']);
        $this->assertArrayNotHasKey('cta_label', $hero);
    }

    public function test_coverage_alert_after_many_unindexed_urls(): void
    {
        $site = $this->makeSite(['status' => 'live']);
        $site->forceFill(['launched_at' => now()->subDays(30)])->save();

        app(SearchConsoleSync::class)->alertCoverage($site, 20, ['Crawled - currently not indexed' => 9, 'Discovered - currently not indexed' => 3]);

        $alert = Alert::where('type', 'index_coverage')->first();
        $this->assertNotNull($alert);
        $this->assertStringContainsString('Crawled - currently not indexed ×9', $alert->message);
    }

    public function test_theme_css_only_selects_classes_by_name_so_scrambled_sites_keep_working(): void
    {
        // Every site gets its own class names; [class*="nav--mm-"] would never match ".c3f9a1".
        $css = file_get_contents(resource_path('theme/base.css')).file_get_contents(resource_path('theme/critical.css')).Variants::allCss();
        $this->assertDoesNotMatchRegularExpression('/\[class\s*[*^$|~]?=/', $css);
        foreach (array_diff(DesignConfigValidator::MOBILE['mobile_menu'], ['dropdown']) as $menu) {
            $this->assertStringContainsString(".nav--mm-{$menu}", $css, "{$menu} opens");
        }
    }
}
