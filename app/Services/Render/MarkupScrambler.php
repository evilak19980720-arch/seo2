<?php

namespace App\Services\Render;

use App\Models\Site;
use App\Services\Theme\Variants;

/**
 * Makes every site's markup its own, so thousands of sites built from one
 * theme share no matchable footprint, while pages look and work the same:
 *
 * - class names, ids, data-* attributes and CSS custom properties get
 *   per-site names (own prefix letters and lengths), consistently in HTML,
 *   inline and file CSS and the theme's inline scripts;
 * - stylesheets are reshaped (CssShaper): declaration and selector order,
 *   formatting, colour notation and a few inert rules differ per site;
 * - inline scripts are reshaped (ScriptShaper): local names, quotes and the
 *   wrapper style differ per site;
 * - tag attributes and runs of head meta/link tags come in a per-site order.
 *
 * Third-party ad code (inside <template>) and JSON-LD are left untouched.
 */
class MarkupScrambler
{
    /** @var array<string, string> theme class => site class */
    protected array $classes = [];

    /** @var array<string, string> id => site id */
    protected array $ids = [];

    /** @var array<string, string> data attribute suffix => site suffix */
    protected array $data = [];

    /** @var array<string, string> custom property name (without --) => site name */
    protected array $props = [];

    /** @var array<string, true> every alias handed out, so two names never meet */
    protected array $taken = [];

    protected string $seed;

    /** Letters this site's names start with (two of them, per site). */
    protected array $prefix;

    protected CssShaper $cssShaper;

    protected ScriptShaper $scriptShaper;

    /** Data attributes left as they are: browser and third-party behaviour depends on them. */
    protected const KEEP_DATA = [];

    /** Ids that must keep their name (none of the theme's; anchors are mapped on both ends). */
    protected const KEEP_IDS = [];

    public function __construct(protected Site $site)
    {
        $this->seed = 'markup|'.$site->id.'|'.config('app.key');
        $letters = range('a', 'z');
        $this->prefix = [$letters[$this->int('p1', 26)], $letters[$this->int('p2', 26)]];
        $this->cssShaper = new CssShaper($this->seed);
        $this->scriptShaper = new ScriptShaper($this->seed);
    }

    public static function enabled(): bool
    {
        return (bool) config('platform.randomize_markup', true);
    }

    /** Stable random number in [0, $max) for this site and salt. */
    public function int(string $salt, int $max): int
    {
        return $max <= 1 ? 0 : hexdec(substr(hash_hmac('sha256', $salt, $this->seed), 0, 8)) % $max;
    }

    public function alias(string $kind, string $name): string
    {
        $map = match ($kind) {
            'class' => 'classes', 'id' => 'ids', 'data' => 'data', default => 'props',
        };
        if (isset($this->{$map}[$name])) {
            return $this->{$map}[$name];
        }
        $hash = hash_hmac('sha256', $kind.'|'.$name, $this->seed);
        // Length 4-7 per kind and site, start letter from the site's two prefixes.
        $len = 4 + $this->int('len|'.$kind, 4);
        $first = $this->prefix[hexdec($hash[0]) % 2];
        $chars = base_convert(substr($hash, 1, 12), 16, 36);
        for ($n = $len; ; $n++) {
            $alias = $first.substr(str_pad($chars, 20, $chars), 0, $n);
            if (! isset($this->taken[$kind.$alias])) {
                break;
            }
        }
        $this->taken[$kind.$alias] = true;

        return $this->{$map}[$name] = $alias;
    }

    // CSS --------------------------------------------------------------

    public function css(string $css): string
    {
        if ($css === '') {
            return $css;
        }

        return $this->cssShaper->shape($this->renameCss($css), fn (int $i) => '.'.$this->alias('class', 'decoy-'.$i));
    }

    /** Class, id, attribute and custom property names in CSS (strings and url() stay as they are). */
    protected function renameCss(string $css): string
    {
        // Comments go first (an apostrophe in one would pair with a later quote).
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $parts = preg_split('/(url\([^)]*\)|"[^"]*"|\'[^\']*\')/', $css, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;
            }
            $part = preg_replace_callback('/(?<![\w-])--([A-Za-z_][\w-]*)/', fn ($m) => '--'.$this->alias('prop', $m[1]), $part);
            $part = preg_replace_callback('/\[data-([a-z0-9][\w-]*)/i', fn ($m) => in_array($m[1], self::KEEP_DATA, true) ? $m[0] : '[data-'.$this->alias('data', $m[1]), $part);
            $part = $this->renameSelectors($part);
            $parts[$i] = $part;
        }

        return implode('', $parts);
    }

    /** ".name" and "#name" in selector text; colours (#fff) and numbers (.5, 1.2em) are never names. */
    protected function renameSelectors(string $css): string
    {
        $css = preg_replace_callback('/(?<![\w-])\.(-?[A-Za-z_][\w-]*)/', fn ($m) => '.'.$this->alias('class', $m[1]), $css) ?? $css;

        // Ids: "#name" where a selector is, never a hex colour.
        return preg_replace_callback('/(^|[\s,>+~}(])#([A-Za-z_][\w-]*)(?=[\s,{.:\[>+~)#])/', fn ($m) => self::hexLike($m[2]) ? $m[0] : $m[1].'#'.$this->alias('id', $m[2]), $css) ?? $css;
    }

    protected static function hexLike(string $name): bool
    {
        return (bool) preg_match('/^(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $name);
    }

    // HTML -------------------------------------------------------------

    public function html(string $html): string
    {
        // Ad templates' content is third-party code: untouched (their own tag is ours); JSON-LD stays as data.
        $parts = preg_split('/(<template\b[^>]*>.*?<\/template>|<script\b[^>]*>.*?<\/script>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $parts[$i] = $this->special($part);

                continue;
            }
            $part = preg_replace_callback('/(<style\b[^>]*>)(.*?)(<\/style>)/is', fn ($m) => $m[1].$this->css($m[2]).$m[3], $part);
            $part = preg_replace_callback('/<[a-zA-Z][a-zA-Z0-9-]*\b[^<>]*>/', fn ($m) => $this->tag($m[0]), $part);
            $parts[$i] = $part;
        }
        $html = implode('', $parts);

        return $this->shuffleHead($html);
    }

    /** A <template> keeps its content; a theme <script> is renamed and reshaped; JSON-LD and src scripts stay. */
    protected function special(string $block): string
    {
        if (stripos($block, '<template') === 0) {
            return preg_replace_callback('/^<template\b[^>]*>/i', fn ($m) => $this->tag($m[0]), $block);
        }
        if (! preg_match('/^(<script\b[^>]*>)(.*?)(<\/script>)$/is', $block, $m)) {
            return $block;
        }
        if (preg_match('/\ssrc=|application\/ld\+json|type="(?!text\/javascript)[^"]+"/i', $m[1]) || trim($m[2]) === '') {
            return $block;
        }

        return $m[1].$this->scriptShaper->shape($this->renameScript($m[2])).$m[3];
    }

    /** Names the theme's scripts use inside strings: selectors, class names, data attributes, ids. */
    protected function renameScript(string $js): string
    {
        // Bare names in the calls that take one: an element id, a class name.
        $js = preg_replace_callback('/(getElementById\()([\'"])([\w-]+)\2/', fn ($m) => $m[1].$m[2].$this->alias('id', $m[3]).$m[2], $js) ?? $js;
        $js = preg_replace_callback('/(classList\.(?:add|remove|toggle|contains)\()([\'"])([\w-]+)\2/', fn ($m) => $m[1].$m[2].$this->alias('class', $m[3]).$m[2], $js) ?? $js;

        return preg_replace_callback('/(\'|")((?:\\\\.|(?!\1).)*)\1/s', function ($m) {
            $q = $m[1];
            $s = $m[2];
            if ($s === '' || str_starts_with($s, '/') || str_contains($s, '://') || str_contains($s, '(min-width') || str_contains($s, '(max-width')) {
                return $m[0];
            }
            // A selector: classes, ids, attributes.
            if (preg_match('/^[\[.#][^\s]*|^\[/', $s) || str_contains($s, '[data-')) {
                $s = preg_replace_callback('/\[data-([a-z0-9][\w-]*)/i', fn ($x) => '[data-'.$this->alias('data', $x[1]), $s);
                $s = preg_replace_callback('/(?<![\w-])\.(-?[A-Za-z_][\w-]*)/', fn ($x) => isset($this->classes[$x[1]]) || $this->known('class', $x[1]) ? '.'.$this->alias('class', $x[1]) : $x[0], $s);
                $s = preg_replace_callback('/#([A-Za-z_][\w-]*)/', fn ($x) => '#'.$this->alias('id', $x[1]), $s);

                return $q.$s.$q;
            }
            // An attribute name.
            if (preg_match('/^data-([a-z0-9][\w-]*)$/i', $s, $d)) {
                return $q.'data-'.$this->alias('data', $d[1]).$q;
            }
            // The rest of a dynamic attribute name ('data-'+name) stays a prefix.
            if ($s === 'data-') {
                return $m[0];
            }

            return $m[0];
        }, $js) ?? $js;
    }

    /** True for a class name the theme defines (so a script's ".x" is a class, not a file extension). */
    protected function known(string $kind, string $name): bool
    {
        static $vocabulary = null;
        $vocabulary ??= array_flip(self::vocabulary());

        return isset($vocabulary[$name]);
    }

    /** Rename class, id, for, fragment links, aria references, data-* attributes and custom properties in one tag. */
    protected function tag(string $tag): string
    {
        $tag = preg_replace_callback('/\sclass="([^"]*)"/', function ($m) {
            $classes = array_map(fn ($c) => $this->alias('class', $c), preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY));

            return ' class="'.implode(' ', $classes).'"';
        }, $tag);
        $tag = preg_replace_callback('/\s(id|for)="([^"{}\s]+)"/', fn ($m) => in_array($m[2], self::KEEP_IDS, true) || self::hexLike($m[2]) ? $m[0] : ' '.$m[1].'="'.$this->alias('id', $m[2]).'"', $tag);
        $tag = preg_replace_callback('/\s(aria-(?:controls|labelledby|describedby|owns))="([^"]*)"/', fn ($m) => ' '.$m[1].'="'.implode(' ', array_map(fn ($id) => $this->alias('id', $id), preg_split('/\s+/', trim($m[2]), -1, PREG_SPLIT_NO_EMPTY))).'"', $tag);
        // SVG references to an element of the page.
        $tag = preg_replace_callback('/(\sxlink:href="#|url\(#)([A-Za-z_][\w-]*)/', fn ($m) => $m[1].$this->alias('id', $m[2]), $tag);
        // Links to a place on one of the site's own pages.
        $tag = preg_replace_callback('/\shref="((?:\/[^"#]*)?)#([A-Za-z_][\w-]*)"/', fn ($m) => self::hexLike($m[2]) ? $m[0] : ' href="'.$m[1].'#'.$this->alias('id', $m[2]).'"', $tag);
        $tag = preg_replace_callback('/\sdata-([a-z0-9][\w-]*)(?=[\s=>\/])/i', fn ($m) => in_array($m[1], self::KEEP_DATA, true) ? $m[0] : ' data-'.$this->alias('data', $m[1]), $tag);
        // A filter control names the attribute it filters on ("data-filter="provider" → data-provider).
        $filter = $this->data['filter'] ?? null;
        if ($filter !== null) {
            $tag = preg_replace_callback('/\sdata-'.preg_quote($filter, '/').'="([a-z0-9][\w-]*)"/i', fn ($m) => ' data-'.$filter.'="'.$this->alias('data', $m[1]).'"', $tag);
        }
        $tag = preg_replace_callback('/\sstyle="([^"]*)"/', fn ($m) => ' style="'.preg_replace_callback('/(?<![\w-])--([A-Za-z_][\w-]*)/', fn ($p) => '--'.$this->alias('prop', $p[1]), $m[1]).'"', $tag);

        return $this->shuffleAttributes($tag);
    }

    /** The attributes of a tag in a per-site order (the order carries no meaning in HTML). */
    protected function shuffleAttributes(string $tag): string
    {
        if (! preg_match('/^<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=<>"\'\/]+(?:="[^"]*"|=\'[^\']*\'|=[^\s"\'<>]+)?)*)\s*(\/?)>$/s', $tag, $m) || trim($m[2]) === '') {
            return $tag;
        }
        preg_match_all('/\s+([^\s=<>"\'\/]+)((?:="[^"]*"|=\'[^\']*\'|=[^\s"\'<>]+)?)/s', $m[2], $attrs, PREG_SET_ORDER);
        if (count($attrs) < 2) {
            return $tag;
        }
        $list = array_map(fn ($a) => $a[1].$a[2], $attrs);
        $mode = $this->int('attr-order|'.strtolower($m[1]), 3);
        if ($mode === 1) {
            sort($list);
        } elseif ($mode === 2) {
            usort($list, fn ($a, $b) => strcmp(hash_hmac('md5', $a, $this->seed), hash_hmac('md5', $b, $this->seed)));
        }

        return '<'.$m[1].' '.implode(' ', $list).($m[3] !== '' ? ' /' : '').'>';
    }

    /** Runs of head meta/link tags (not charset, viewport, stylesheets or preloads) in a per-site order. */
    protected function shuffleHead(string $html): string
    {
        return preg_replace_callback('#<head\b[^>]*>.*?</head>#si', function ($head) {
            return preg_replace_callback('#(?:<(?:meta|link)\b[^>]*>\s*){2,}#i', function ($run) {
                preg_match_all('#<(?:meta|link)\b[^>]*>#i', $run[0], $tags);
                $movable = fn ($t) => ! preg_match('/charset|name="viewport"|rel="(?:stylesheet|preload|preconnect|modulepreload)"/i', $t);
                $fixed = array_filter($tags[0], fn ($t) => ! $movable($t));
                if ($fixed !== []) {
                    return $run[0];
                }
                $list = $tags[0];
                usort($list, fn ($a, $b) => strcmp(hash_hmac('md5', $a, $this->seed.'head'), hash_hmac('md5', $b, $this->seed.'head')));

                return implode('', $list);
            }, $head[0]);
        }, $html) ?? $html;
    }

    /** Class names defined by the theme stylesheets. */
    public static function vocabulary(): array
    {
        static $names = null;
        if ($names !== null) {
            return $names;
        }
        $css = file_get_contents(resource_path('theme/base.css')).file_get_contents(resource_path('theme/critical.css')).Variants::allCss();
        $css = preg_replace('/url\([^)]*\)|"[^"]*"|\'[^\']*\'/', '', $css);
        preg_match_all('/(?<![\w-])\.(-?[A-Za-z_][\w-]*)/', (string) $css, $m);

        return $names = array_values(array_unique($m[1]));
    }
}
