<?php

namespace Tests\Unit;

use App\Services\Ai\AiResponse;
use App\Services\Content\LanguageDetector;
use App\Services\Content\Similarity;
use App\Services\Render\HtmlSanitizer;
use App\Services\Render\InternalLinker;
use App\Services\Render\SeoHead;
use App\Services\Sites\SiteDataGenerator;
use App\Services\Theme\BarIcons;
use App\Services\Theme\Color;
use App\Services\Theme\CustomCssValidator;
use App\Services\Theme\MenuIcons;
use Tests\TestCase;

class ThemeAndContentTest extends TestCase
{
    public function test_custom_css_rules(): void
    {
        $this->assertSame([], CustomCssValidator::errors('.btn{background:linear-gradient(90deg,var(--c-primary),var(--c-accent))}'));
        $this->assertNotEmpty(CustomCssValidator::errors('@import url("x.css");'));
        $this->assertNotEmpty(CustomCssValidator::errors('.hero{background:url(https://cdn.evil.test/a.png)}'));
        $this->assertNotEmpty(CustomCssValidator::errors('main p{display:none}'));
        $this->assertNotEmpty(CustomCssValidator::errors('.prose{font-size:0}'));
        $this->assertNotEmpty(CustomCssValidator::errors(str_repeat('a{}', 6000)));
        $this->assertSame([], CustomCssValidator::errors('.cookie{display:none}'), 'non-content elements may be hidden');
    }

    public function test_contrast_repair(): void
    {
        $fixed = Color::ensureContrast('#cccccc', '#ffffff');
        $this->assertGreaterThanOrEqual(4.5, Color::contrast($fixed, '#ffffff'));
    }

    public function test_sanitizer_strips_dangerous_markup(): void
    {
        $html = HtmlSanitizer::clean('<h1>T</h1><p onclick="x()">Oi <a href="javascript:alert(1)">l</a></p><iframe src="x"></iframe><div><p>ok</p></div>');
        $this->assertSame('<h2>T</h2><p>Oi <a>l</a></p><p>ok</p>', $html);
    }

    public function test_internal_linker_links_first_occurrence_outside_headings(): void
    {
        [$html, $linked] = InternalLinker::link('<h2>como jogar</h2><p>Veja como jogar bem. Depois, como jogar de novo.</p>', ['como jogar' => '/guia/']);
        $this->assertSame(['/guia/'], $linked);
        $this->assertSame(1, substr_count($html, '<a href="/guia/">'));
        $this->assertStringContainsString('<h2>como jogar</h2>', $html);
    }

    public function test_language_detection_and_similarity(): void
    {
        $pt = strip_tags(self::portugueseArticle(3));
        $this->assertSame('pt', LanguageDetector::detect($pt));
        $this->assertFalse(LanguageDetector::matches(str_repeat('This is the game and you can play it with the friends that are online. ', 10), 'pt'));

        $a = Similarity::fingerprint($pt);
        $b = Similarity::fingerprint(strip_tags(self::portugueseArticle(5)));
        $c = Similarity::fingerprint('Receita de bolo de chocolate com cobertura de brigadeiro e granulado para festas de aniversário infantis.');
        $this->assertGreaterThan(0.8, Similarity::compare($a, $b));
        $this->assertLessThan(0.2, Similarity::compare($a, $c));
    }

    public function test_meta_limits(): void
    {
        $this->assertLessThanOrEqual(60, mb_strlen(SeoHead::limit(str_repeat('palavra ', 20), 60)));
        $this->assertSame('Curto', SeoHead::limit('Curto', 60));
    }

    public function test_custom_css_is_kept_phone_safe(): void
    {
        $this->assertNotEmpty(CustomCssValidator::errors('.nav{width:1200px}'));
        $this->assertSame([], CustomCssValidator::errors('@media (min-width:960px){.nav{width:1200px}} .a{max-width:1400px;width:320px}'));

        $fixed = CustomCssValidator::mobileSafe('.a{width:1200px;min-width:480px}.b{width:300px}@media (min-width:900px){.c{width:1100px}}');
        $this->assertSame('.a{width:min(1200px,100%);min-width:min(480px,100%)}.b{width:300px}@media (min-width:900px){.c{width:1100px}}', $fixed);
        $this->assertSame([], CustomCssValidator::errors($fixed));
    }

    public function test_broken_or_cut_off_ai_json_is_repaired(): void
    {
        $json = fn (string $text, bool $cut = false) => (new AiResponse($text, truncated: $cut))->json();

        $this->assertSame(['css' => ".a{\n color:red }"], $json("{\"css\":\".a{\n color:red }\"}"));
        $this->assertSame(['a' => [1, 2], 'b' => ['c' => 3]], $json('{"a":[1,2,],"b":{"c":3,}}'));
        $this->assertSame(['design' => ['colors' => ['primary' => '#b01010', 'surface' => '#3a']]], $json('{"design":{"colors":{"primary":"#b01010","surface":"#3a', true));
        $this->assertSame(['design' => ['nav' => 'bar']], $json('{"design":{"nav":"bar","footer":', true));
        $this->assertSame(['ok' => true], $json("Here you go:\n```json\n{\"ok\":true}\n```"));
    }

    public function test_ai_css_backgrounds_carry_readable_text_and_cannot_move_theme_parts(): void
    {
        $colors = ['primary' => '#2563eb', 'on_primary' => '#ffffff', 'secondary' => '#0f172a', 'on_secondary' => '#ffffff', 'accent' => '#f59e0b', 'background' => '#ffffff', 'surface' => '#f8fafc', 'text' => '#111827', 'muted' => '#4b5563', 'link' => '#2563eb'];
        $css = CustomCssValidator::themeSafe(
            '.nav{background:var(--c-secondary);position:fixed} .nav__links a{color:#1f2937;background:#0b1020} .hero::before{position:absolute;background:var(--c-primary)}'
            .' @media (min-width:900px){.card{background:#fde047;float:left}} .nav__menu{display:block;background:#fff;transform:none} .box{background:color-mix(in srgb,var(--c-primary) 20%,transparent)}',
            $colors,
        );

        $this->assertStringContainsString('.nav{background:var(--c-secondary);color:#ffffff;--c-text:#ffffff', $css, 'dark header gets white text and tokens');
        $this->assertStringNotContainsString('fixed', $css);
        $this->assertMatchesRegularExpression('/\.nav__links a\{color:#[0-9a-f]{6};background:#0b1020/', $css);
        $this->assertStringNotContainsString('color:#1f2937', $css, 'dark text on a dark background is lightened');
        $this->assertStringContainsString('.hero::before{position:absolute;background:var(--c-primary)}', $css, 'decorations keep their position');
        $this->assertStringContainsString('@media (min-width:900px){.card{background:#fde047;color:#111827', $css);
        $this->assertStringNotContainsString('float', $css);
        $this->assertStringContainsString('.nav__menu{background:#fff;color:#111827', $css, 'the phone menu keeps its show/hide mechanics');
        $this->assertStringNotContainsString('display:block', $css);
        $this->assertStringContainsString('.box{background:color-mix(in srgb,var(--c-primary) 20%,transparent)}', $css, 'see-through backgrounds are left alone');

        // A footer painted dark with the muted colour as text: every token is a real colour, light enough to read.
        $footer = CustomCssValidator::themeSafe(':root{--c-text:#000;--c-surface:#fff} .footer{background:#15171a;color:var(--c-muted);--c-muted:#0c0506}', $colors + ['muted' => '#a9aeb8']);
        $this->assertStringNotContainsString('--c-text:#000', $footer, 'AI CSS cannot redefine the palette');
        $this->assertStringNotContainsString('var(--c-muted)', $footer);
        $this->assertStringNotContainsString('#0c0506', $footer);
        preg_match('/\.footer\{[^}]*\bcolor:(#[0-9a-f]{6});[^}]*--c-text:(#[0-9a-f]{6});[^}]*--c-muted:(#[0-9a-f]{6})/', $footer, $m);
        $this->assertCount(4, $m, $footer);
        foreach (array_slice($m, 1) as $hex) {
            $this->assertGreaterThanOrEqual(3, Color::contrast($hex, '#15171a'), $hex);
        }
    }

    public function test_ai_css_painted_with_a_token_it_redefines_keeps_the_meant_colour(): void
    {
        $colors = ['primary' => '#fcf485', 'on_primary' => '#111111', 'secondary' => '#f39e27', 'on_secondary' => '#111111', 'background' => '#ffffff', 'surface' => '#f2f2f2', 'text' => '#1a1a1a', 'muted' => '#6b5a52', 'link' => '#656235'];
        // The rule paints its background with --c-text and redefines --c-text as light: text and background used to match.
        $css = CustomCssValidator::themeSafe('.footer{background:var(--c-text);color:#f4ead9} .faq details{background:var(--c-surface);border:1px solid var(--c-text)}', $colors);

        $this->assertStringContainsString('.footer{background:#1a1a1a;color:#f4ead9', $css);
        $this->assertStringContainsString('.faq details{background:#f2f2f2;border:1px solid #1a1a1a', $css);
        preg_match('/\.footer\{background:(#[0-9a-f]{6});color:(#[0-9a-f]{6})/', $css, $m);
        $this->assertGreaterThanOrEqual(4.5, Color::contrast($m[1], $m[2]));
    }

    public function test_ai_css_on_a_dark_gradient_gets_readable_text(): void
    {
        // ai-token.icu: light theme tokens, the AI painted the footer with a navy gradient and muted (dark brown) text.
        $colors = ['primary' => '#005dfe', 'on_primary' => '#ffffff', 'secondary' => '#ffaa09', 'on_secondary' => '#111111', 'accent' => '#ffe7b8', 'background' => '#ffaa09', 'surface' => '#fff3dc', 'text' => '#111111', 'muted' => '#45330f', 'link' => '#111111'];
        $css = CustomCssValidator::themeSafe('.footer{color:var(--c-muted);background:linear-gradient(rgba(2,6,23,.6),rgba(4,18,51,.9))} .x{background:linear-gradient(transparent,#000)}', $colors);

        $this->assertStringContainsString('.footer{color:#ffffff;', $css);
        $this->assertMatchesRegularExpression('/--c-muted:(#[0-9a-f]{6})/', $css);
        preg_match('/--c-muted:(#[0-9a-f]{6});--c-bg:(#[0-9a-f]{6})/', $css, $m);
        $this->assertGreaterThanOrEqual(4.5, Color::contrast($m[1], $m[2]));
        $this->assertStringNotContainsString('.x{background:linear-gradient(transparent,#000)}', $css, 'see-through gradients are read over the page background');
        $this->assertSame('.x{background:linear-gradient(transparent,#000)}', CustomCssValidator::themeSafe('.x{background:linear-gradient(transparent,#000)}', ['text' => '#111111']), 'without a page background they stay unknown');
    }

    public function test_ai_see_through_gradient_footer_gets_readable_text(): void
    {
        // hi79bet.top: purple footer tokens with dark text, the AI laid a see-through navy gradient over it.
        $colors = ['primary' => '#30b0f0', 'on_primary' => '#111111', 'secondary' => '#8b5cf6', 'on_secondary' => '#111111', 'background' => '#0b1020', 'surface' => '#141a2e', 'text' => '#e6e9f2', 'muted' => '#aab3c5', 'link' => '#30b0f0'];
        $css = CustomCssValidator::themeSafe('.footer{background:linear-gradient(rgba(11,16,32,.4),rgba(11,16,32,.95));border-top:1px solid rgba(48,176,240,.2)}', $colors);

        preg_match('/\.footer\{[^}]*;color:(#[0-9a-f]{6})/', $css, $m);
        $this->assertNotEmpty($m, $css);
        $this->assertGreaterThanOrEqual(7, Color::contrast($m[1], '#0b1020'));
        $this->assertStringContainsString('--c-text:'.$m[1], $css);
        $this->assertStringContainsString('background-color:#0b1020', $css, 'the page colour stays under the see-through gradient');

        // Light page: a see-through dark gradient goes from light to dark; the text suits its worst stop.
        $css = CustomCssValidator::themeSafe('.band{background:linear-gradient(rgba(0,0,0,.1),rgba(0,0,0,.9));color:#333}', ['background' => '#ffffff', 'text' => '#111111']);
        preg_match('/\.band\{[^}]*;color:(#[0-9a-f]{6})/', $css, $m);
        $this->assertContains($m[1], ['#ffffff', '#111111']);
    }

    public function test_ai_gradient_background_keeps_a_solid_colour_under_it(): void
    {
        // ai-token.click: "body{background:linear-gradient(…)}" cleared background-color, a dots skin then replaced the
        // image and the white text sat on a white page.
        $colors = ['primary' => '#ff6600', 'on_primary' => '#111111', 'background' => '#071019', 'surface' => '#0f1b24', 'text' => '#ffffff', 'muted' => '#9fb3bf', 'link' => '#ff6600'];
        $css = CustomCssValidator::themeSafe('body{background:linear-gradient(180deg,#071019,#05131a 120px);color:#fff}', $colors);

        $this->assertMatchesRegularExpression('/background-color:#0[0-9a-f]{5}/', $css);
        $this->assertStringContainsString('background:linear-gradient(180deg,#071019,#05131a 120px)', $css);
        $this->assertStringContainsString('background-color:var(--c-bg)', (string) file_get_contents(resource_path('theme/critical.css')));
    }

    public function test_bottom_bar_icons_follow_the_page_and_differ_between_sites(): void
    {
        $this->assertSame('promo', BarIcons::topic('promotions'));
        $this->assertSame('games', BarIcons::topic('live_games'), 'unknown types fall back to words in their name');
        $this->assertSame('more', BarIcons::topic('legal_stuff'));
        foreach (BarIcons::GLYPHS as $topic => $shapes) {
            $this->assertCount(5, array_unique($shapes), $topic);
        }
        $this->assertCount(50, array_unique(array_map('serialize', BarIcons::sets())), '50 icon sets');
        $shapes = collect(range(1, 200))->map(fn ($site) => BarIcons::svg('games', (string) $site))->unique();
        $this->assertGreaterThan(80, $shapes->count(), 'sites draw different icons');
        $menus = collect(range(1, 400))->map(fn ($site) => MenuIcons::pick((string) $site)['key'])->unique();
        $this->assertCount(50, MenuIcons::all());
        $this->assertGreaterThan(45, $menus->count(), 'menu buttons differ between sites');
        $this->assertSame(BarIcons::svg('games', '7#1'), BarIcons::svg('games', '7#1'), 'stable per site');
    }

    public function test_fixed_wording_has_alternatives_in_every_language_that_keep_the_default_first(): void
    {
        foreach (['en', 'pt', 'es'] as $lang) {
            $variants = __('variants', [], $lang);
            $this->assertIsArray($variants, $lang);
            foreach ($variants as $key => $options) {
                if (isset($options['parts'])) {
                    $first = trim(implode(' ', array_filter(array_map(fn ($p) => $p[0], $options['parts']))));
                    $this->assertSame(__("theme.{$key}", [], $lang), $first, "{$lang}.{$key}: the default wording is one of them");
                    $this->assertGreaterThanOrEqual(30, array_product(array_map('count', $options['parts'])), "{$lang}.{$key}");

                    continue;
                }
                $this->assertGreaterThanOrEqual(4, count(array_unique($options)), "{$lang}.{$key}");
                $this->assertSame(__("theme.{$key}", [], $lang), $options[0], "{$lang}.{$key}: the default wording is one of them");
            }
            foreach ($variants['responsible_notice']['parts'][0] as $age) {
                $this->assertStringContainsString('18', $age, 'every wording keeps the age limit');
            }
        }
    }

    public function test_game_parameters_are_kept_only_when_plausible(): void
    {
        $f = fn ($k, $v) => SiteDataGenerator::gameFigure($k, $v);
        $this->assertSame('96.5%', $f('rtp', '96,50 %'));
        $this->assertNull($f('rtp', '120%'));
        $this->assertNull($f('reels', '15'));
        $this->assertSame('5', $f('reels', '5'));
        $this->assertNull($f('volatility', 'N/A'));
    }
}
