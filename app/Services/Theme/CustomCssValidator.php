<?php

namespace App\Services\Theme;

/**
 * Rules for the optional per-site custom CSS: size cap, no @import, no
 * external url(), and nothing that hides main content (cloaking risk).
 */
class CustomCssValidator
{
    /**
     * AI CSS: fixed widths wider than a phone (outside min-width media
     * queries) become min(Npx, 100%), so they can never push the page sideways.
     */
    public static function mobileSafe(string $css): string
    {
        $parts = preg_split('/(@media[^{]*min-width[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\})/i', $css, -1, PREG_SPLIT_DELIM_CAPTURE);

        return implode('', array_map(fn ($part, $i) => $i % 2 ? $part : preg_replace_callback(
            '/(?<![\w-])((?:min-)?width\s*:\s*)(\d+(?:\.\d+)?)px/i',
            fn ($m) => (float) $m[2] > 360 ? "{$m[1]}min({$m[2]}px,100%)" : $m[0],
            $part,
        ), $parts, array_keys($parts)));
    }

    /** Parts the theme owns: the phone menu mechanics and fixed bars. AI CSS may colour them but not move or hide them. */
    public const OWNED = '/\.(nav__menu|nav__check|nav__toggle|nav__backdrop|nav__close|nav__open|mobile-bar|cookie)\b/';

    /**
     * AI CSS made safe for the theme, rule by rule:
     * - a rule that paints a background also gets a readable text colour and
     *   the matching colour tokens, so links, dropdowns and buttons inside it
     *   follow; a text colour too close to its own background is corrected;
     * - fixed / sticky positioning and floats are dropped, and absolute
     *   positioning is kept only on ::before / ::after decorations;
     * - the phone menu, its toggle and the fixed bars keep their layout.
     *
     * @param  array<string, string>  $colors  validated design colours (primary, on_primary, background, text…)
     */
    public static function themeSafe(string $css, array $colors): string
    {
        $out = '';
        $offset = 0;
        $len = strlen($css);
        while ($offset < $len && preg_match('/\G\s*([^{}]+)\{/', $css, $m, 0, $offset)) {
            $head = trim($m[1]);
            $offset += strlen($m[0]);
            if (str_starts_with($head, '@')) {
                $depth = 1;
                $start = $offset;
                while ($offset < $len && $depth > 0) {
                    $depth += ['{' => 1, '}' => -1][$css[$offset]] ?? 0;
                    $offset++;
                }
                $inner = substr($css, $start, $offset - $start - 1);
                $out .= preg_match('/^@(media|supports|layer)/i', $head) ? $head.'{'.self::themeSafe($inner, $colors).'}' : $head.'{'.$inner.'}';

                continue;
            }
            $end = strpos($css, '}', $offset);
            $end = $end === false ? $len : $end;
            $body = substr($css, $offset, $end - $offset);
            $offset = $end + 1;
            $decls = self::rule($head, $body, $colors);
            if ($decls !== []) {
                $out .= $head.'{'.implode(';', $decls).'}';
            }
        }

        return $out;
    }

    /** @return array<int, string> the rule's declarations after the checks of themeSafe() */
    protected static function rule(string $selector, string $body, array $colors): array
    {
        $decorative = (bool) preg_match('/::?(before|after)\b/i', $selector);
        $owned = (bool) preg_match(self::OWNED, $selector);
        $decls = [];
        foreach (preg_split('/;(?![^(]*\))/', $body) as $decl) {
            if (! str_contains($decl, ':')) {
                continue;
            }
            [$prop, $value] = array_map('trim', explode(':', $decl, 2));
            $prop = strtolower($prop);
            if ($prop === '' || $value === '') {
                continue;
            }
            // The palette belongs to the validated design: AI CSS may not redefine the colour tokens.
            if (str_starts_with($prop, '--c-') || $prop === '--line') {
                continue;
            }
            if ($prop === 'float' || ($prop === 'position' && (preg_match('/fixed|sticky/i', $value) || (! $decorative && preg_match('/absolute/i', $value))))) {
                continue;
            }
            if ($owned && in_array($prop, ['display', 'visibility', 'opacity', 'position', 'transform', 'top', 'right', 'bottom', 'left', 'inset', 'z-index', 'width', 'height', 'max-height'], true)) {
                continue;
            }
            $decls[$prop] = $value;
        }
        if ($decorative) {
            return array_map(fn ($p, $v) => "{$p}:{$v}", array_keys($decls), $decls);
        }

        $bg = self::resolve($decls['background-color'] ?? $decls['background'] ?? '', $colors);
        if ($bg !== null) {
            // Always a plain hex here: the tokens below are derived from it, and a var() would refer to itself.
            $fg = self::resolve($decls['color'] ?? '', $colors);
            $stops = preg_match('/gradient\(/i', $decls['background-color'] ?? $decls['background'] ?? '') ? (self::gradientStops($decls['background-color'] ?? $decls['background'], $colors) ?? []) : [];
            if (count($stops) > 1) {
                // A gradient from light to dark: the text that stays readable on its worst stop.
                $worst = fn (string $c) => min(array_map(fn ($s) => Color::contrast($c, $s), $stops));
                $text = collect(array_filter([$fg, '#ffffff', '#111111']))->sortByDesc($worst)->first();
                if ($fg !== null && $worst($fg) < 4.5) {
                    $text = collect(['#ffffff', '#111111'])->sortByDesc($worst)->first();
                }
            } elseif ($fg !== null) {
                // 7:1, since theme rules dim some of this text (links and notes at 70-80% opacity).
                // A colour that clashes outright (dark brown on navy) gives way to plain light or dark text.
                $text = Color::contrast($fg, $bg) < 3 ? Color::readableOn($bg) : Color::ensureContrast($fg, $bg, 7);
            } else {
                // Spelled out even when the page text would do: the rule may sit inside a coloured header or footer.
                $text = $colors['text'] ?? '#111111';
                $text = Color::contrast($text, $bg) >= 4.5 ? $text : Color::readableOn($bg);
            }
            $decls['color'] = $text;
            // "background:linear-gradient(…)" resets background-color to transparent, and a theme skin that sets its
            // own background-image (dots, grids) on the same element then leaves a see-through, often white, page
            // under light text. The colour the gradient stands for stays underneath as a solid background-color.
            if (! isset($decls['background-color']) && isset($decls['background']) && preg_match('/gradient\(|url\(/i', $decls['background'])) {
                // A see-through gradient was worked out over the page background: that stays underneath it.
                $seeThrough = preg_match('/rgba\([^)]*,\s*0?\.\d+\s*\)|\btransparent\b|#[0-9a-f]{8}\b|\/\s*0?\.\d+/i', $decls['background']) && isset($colors['background']);
                $decls['background-color'] = $seeThrough ? $colors['background'] : $bg;
            }
            $decls += [
                '--c-text' => $text, '--c-link' => $text, '--c-muted' => Color::ensureContrast(Color::mix($text, $bg, 0.22), $bg, 4.5),
                '--c-bg' => $bg, '--c-surface' => Color::mix($bg, $text, 0.08), '--line' => Color::mix($bg, $text, 0.16),
                // Outline buttons keep the brand colour only where it stands out on this background.
                '--c-outline' => Color::contrast($colors['primary'] ?? $text, $bg) >= 3 ? ($colors['primary'] ?? $text) : $text,
            ];
            // A token redefined here would also change this rule's own values ("background:var(--c-text)" next to
            // "--c-text:#fff" paints the background white): spell out the colour the AI meant, the one from outside.
            $map = ['bg' => 'background', 'surface' => 'surface', 'text' => 'text', 'muted' => 'muted', 'link' => 'link'];
            foreach ($decls as $prop => $value) {
                if (! str_starts_with($prop, '--')) {
                    $decls[$prop] = preg_replace_callback('/var\(--c-(bg|surface|text|muted|link)\s*(?:,[^()]*)?\)/i', function ($m) use ($colors, $map) {
                        $hex = $colors[$map[strtolower($m[1])]] ?? null;

                        return $hex && Color::isHex($hex) ? Color::normalize($hex) : $m[0];
                    }, $value);
                }
            }
        } elseif (isset($decls['color']) && ! preg_match('/^(inherit|currentcolor|var\(--c-(text|muted|link)\))/i', $decls['color'])) {
            // A text colour without a background of its own may land on any background: the theme's context colours decide instead.
            unset($decls['color']);
        }

        return array_map(fn ($p, $v) => "{$p}:{$v}", array_keys($decls), $decls);
    }

    /** The solid colour a CSS value starts with (#hex, rgb(), a theme variable), or null when unknown or see-through. */
    /**
     * The colours a gradient shows, as plain hex. See-through stops ("rgba(11,16,32,.4)", "transparent") are
     * mixed with the page background they sit on, since "background:" shorthand clears the element's own colour;
     * without a known page background they are unknown.
     *
     * @return array<int, string>|null
     */
    protected static function gradientStops(string $value, array $colors): ?array
    {
        $map = ['primary' => 'primary', 'on-primary' => 'on_primary', 'secondary' => 'secondary', 'on-secondary' => 'on_secondary', 'accent' => 'accent', 'bg' => 'background', 'surface' => 'surface', 'text' => 'text', 'muted' => 'muted', 'link' => 'link'];
        $page = isset($colors['background']) && Color::isHex($colors['background']) ? Color::rgb(Color::normalize($colors['background'])) : null;
        preg_match_all('/var\(--c-([a-z-]+)\)|#[0-9a-f]{3,8}\b|rgba?\([^)]*\)|\btransparent\b/i', $value, $found, PREG_SET_ORDER);
        $out = [];
        foreach ($found as $stop) {
            $alpha = 1.0;
            if (! empty($stop[1])) {
                $hex = $colors[$map[strtolower($stop[1])] ?? ''] ?? null;
                if (! $hex || ! Color::isHex($hex)) {
                    return null;
                }
                $rgb = Color::rgb(Color::normalize($hex));
            } elseif (strtolower($stop[0]) === 'transparent') {
                [$rgb, $alpha] = [[0, 0, 0], 0.0];
            } elseif (str_starts_with($stop[0], '#')) {
                if (! Color::isHex(substr($stop[0], 0, 7))) {
                    return null;
                }
                $rgb = Color::rgb(Color::normalize(substr($stop[0], 0, strlen($stop[0]) >= 7 ? 7 : strlen($stop[0]))));
                $alpha = strlen($stop[0]) === 9 ? hexdec(substr($stop[0], 7, 2)) / 255 : 1.0;
            } else {
                $parts = array_map('floatval', preg_split('/[\s,\/]+/', trim(preg_replace('/^rgba?\(|\)$/i', '', $stop[0]))));
                if (count($parts) < 3) {
                    return null;
                }
                $rgb = array_slice($parts, 0, 3);
                $alpha = isset($parts[3]) ? max(0.0, min(1.0, $parts[3])) : 1.0;
            }
            if ($alpha < 1.0) {
                if ($page === null) {
                    return null;
                }
                $rgb = array_map(fn ($c, $p) => $c * $alpha + $p * (1 - $alpha), $rgb, $page);
            }
            $out[] = Color::toHex($rgb);
        }

        return $out === [] ? null : $out;
    }

    protected static function resolve(string $value, array $colors): ?string
    {
        $value = trim(preg_replace('/!important/i', '', $value));
        if ($value === '' || preg_match('/^(transparent|inherit|initial|unset|currentcolor|none)\b/i', $value)) {
            return null;
        }
        $map = ['primary' => 'primary', 'on-primary' => 'on_primary', 'secondary' => 'secondary', 'on-secondary' => 'on_secondary', 'accent' => 'accent', 'bg' => 'background', 'surface' => 'surface', 'text' => 'text', 'muted' => 'muted', 'link' => 'link'];
        // A gradient reads as the average of its stops (see-through stops as they look over the page background).
        if (preg_match('/gradient\(/i', $value)) {
            $stops = self::gradientStops($value, $colors);

            return $stops === null ? null : Color::toHex(array_map(fn ($i) => array_sum(array_map(fn ($h) => Color::rgb($h)[$i], $stops)) / count($stops), [0, 1, 2]));
        }
        if (preg_match('/(var\(--c-([a-z-]+)\)|#[0-9a-f]{3,8}\b|rgba?\([^)]*\))/i', $value, $m, PREG_OFFSET_CAPTURE)) {
            // A colour mixed with transparency, or one with alpha, shows what is behind it.
            if (preg_match('/transparent/i', $value) || preg_match('/rgba\([^)]*,\s*0?\.\d+\s*\)|#[0-9a-f]{8}\b/i', $m[0][0])) {
                return null;
            }
            if (! empty($m[2][0])) {
                $hex = $colors[$map[strtolower($m[2][0])] ?? ''] ?? null;

                return $hex && Color::isHex($hex) ? Color::normalize($hex) : null;
            }
            if (str_starts_with($m[0][0], '#')) {
                return Color::isHex($m[0][0]) ? Color::normalize($m[0][0]) : null;
            }
            $parts = array_map('floatval', preg_split('/[\s,\/]+/', trim(preg_replace('/^rgba?\(|\)$/i', '', $m[0][0]))));

            return count($parts) >= 3 ? Color::toHex(array_slice($parts, 0, 3)) : null;
        }

        return null;
    }

    /** @return array<int, string> errors (empty = valid) */
    public static function errors(?string $css): array
    {
        $css = (string) $css;
        if (trim($css) === '') {
            return [];
        }

        $errors = [];
        $max = (int) config('theme.custom_css_max_bytes');
        if (strlen($css) > $max) {
            $errors[] = "CSS 超过 {$max} 字节";
        }
        if (stripos($css, '@import') !== false) {
            $errors[] = '禁止使用 @import';
        }
        if (preg_match_all('/url\(\s*[\'"]?([^\'")]+)/i', $css, $m)) {
            foreach ($m[1] as $url) {
                $url = trim($url);
                if (preg_match('#^(https?:)?//#i', $url) || str_starts_with(strtolower($url), 'data:text') || str_starts_with(strtolower($url), 'javascript:')) {
                    $errors[] = "禁止引用外部资源：{$url}";
                }
            }
        }
        if (preg_match('/<\s*\/?\s*(script|style)|expression\s*\(|behavior\s*:|-moz-binding/i', $css)) {
            $errors[] = '包含不允许的脚本写法';
        }

        // Phones first: fixed widths wider than a phone belong in a min-width media query.
        $outside = preg_replace('/@media[^{]*min-width[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/i', '', $css);
        if (preg_match_all('/(?<![\w-])(?:min-)?width\s*:\s*(\d+(?:\.\d+)?)px/i', (string) $outside, $w)) {
            foreach ($w[1] as $px) {
                if ((float) $px > 360) {
                    $errors[] = "固定宽度 {$px}px 会撑破手机屏幕，请写在 @media (min-width: …) 里";
                    break;
                }
            }
        }

        // Rules that hide main content areas.
        $contentSelectors = '(main|article|\.prose|\.content|\.page|\.block|section|h1|h2|p|body|html)';
        if (preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER)) {
            foreach ($rules as $rule) {
                $selector = $rule[1];
                $body = strtolower($rule[2]);
                if (! preg_match('/(^|[\s,>+~])'.$contentSelectors.'([\s,.:#\[>+~]|$)/i', $selector)) {
                    continue;
                }
                if (preg_match('/display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0(\.0+)?\s*(;|!|$)|font-size\s*:\s*0|text-indent\s*:\s*-\d{3,}|(left|top)\s*:\s*-\d{4,}|clip\s*:\s*rect\(\s*0|height\s*:\s*0[^.]/', $body)) {
                    $errors[] = '禁止隐藏正文区域：'.trim($selector);
                }
            }
        }

        return array_values(array_unique($errors));
    }
}
