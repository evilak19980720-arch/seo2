<?php

namespace App\Services\Render;

/**
 * Rewrites a stylesheet into an equivalent one with a per-site shape, so two
 * sites' CSS no longer match rule by rule even once class names are masked:
 *
 * - declarations inside a rule in a per-site order (only when no two of them
 *   touch the same property family, so the cascade is unchanged);
 * - selector lists in a per-site order;
 * - per-site formatting (minified, spaced or one declaration per line), colour
 *   notation (#abc / #aabbcc, upper / lower case) and decimals (0.5 / .5);
 * - a few inert rules on class names no page uses.
 *
 * Rule order itself is never changed. Anything the parser does not fully
 * understand is returned exactly as it came.
 */
class CssShaper
{
    /** At-rules whose block holds rules (not declarations). */
    protected const GROUPING = ['media', 'supports', 'container', 'layer', 'document', 'scope', 'starting-style', 'keyframes', '-webkit-keyframes'];

    /** Harmless declarations for the inert rules. */
    protected const DECOYS = [
        'outline-offset:2px', 'text-underline-offset:.2em', 'scroll-margin-top:72px', 'overflow-wrap:anywhere', 'font-variant-numeric:tabular-nums',
        'text-rendering:optimizeLegibility', 'hyphens:auto', 'tab-size:4', 'font-kerning:normal', 'word-break:normal', 'text-wrap:pretty',
        'backface-visibility:hidden', 'isolation:isolate', 'image-rendering:auto', 'touch-action:manipulation', 'contain:layout',
    ];

    protected array $style;

    public function __construct(protected string $seed)
    {
        $this->style = [
            'format' => $this->int('format', 3),
            'semicolon' => $this->int('semi', 2) === 1,
            'upper' => $this->int('hexcase', 3) === 0,
            'hex' => $this->int('hexlen', 2), // 0 shorten, 1 expand
            'zero' => $this->int('zero', 2) === 1, // true: 0.5, false: .5
            'comma' => $this->int('comma', 2) === 1,
        ];
    }

    protected function int(string $salt, int $max): int
    {
        return $max <= 1 ? 0 : hexdec(substr(hash_hmac('sha256', 'css|'.$salt, $this->seed), 0, 8)) % $max;
    }

    /** @param  callable(int): string  $decoyName  a selector for an inert rule number $i */
    public function shape(string $css, ?callable $decoyName = null): string
    {
        $nodes = $this->parse($css);
        if ($nodes === null) {
            return $css;
        }
        $nodes = $this->transform($nodes);
        if ($decoyName !== null && $nodes !== []) {
            $count = 2 + $this->int('decoys|'.strlen($css), 7);
            for ($i = 0; $i < $count; $i++) {
                $decls = [];
                $n = 1 + $this->int("decoy-n|{$i}", 3);
                for ($k = 0; $k < $n; $k++) {
                    [$p, $v] = explode(':', self::DECOYS[$this->int("decoy|{$i}|{$k}|".strlen($css), count(self::DECOYS))], 2);
                    $decls[$p] = [$p, $v];
                }
                $at = $this->int("decoy-at|{$i}|".count($nodes), count($nodes) + 1);
                array_splice($nodes, $at, 0, [['type' => 'rule', 'prelude' => $decoyName($this->int("decoy-name|{$i}|".strlen($css), 1 << 24)), 'decls' => array_values($decls)]]);
            }
        }

        return $this->serialize($nodes, 0);
    }

    // Parsing --------------------------------------------------------------

    /** @return array<int, array>|null */
    protected function parse(string $css): ?array
    {
        $pos = 0;
        $nodes = $this->parseList($css, $pos, false);

        return $nodes === null || $pos < strlen($css) && trim(substr($css, $pos)) !== '' ? null : $nodes;
    }

    /** @return array<int, array>|null */
    protected function parseList(string $css, int &$pos, bool $nested): ?array
    {
        $nodes = [];
        $len = strlen($css);
        while ($pos < $len) {
            $start = $pos;
            $end = $this->scanTo($css, $pos, ['{', ';', '}']);
            if ($end === null) {
                $rest = trim(substr($css, $start));

                return $rest === '' ? $nodes : null;
            }
            $char = $css[$end];
            $prelude = trim(substr($css, $start, $end - $start));
            $pos = $end + 1;
            if ($char === '}') {
                if (! $nested) {
                    return null;
                }
                if ($prelude !== '') {
                    return null;
                }
                $pos = $end; // the caller consumes it

                return $nodes;
            }
            if ($char === ';') {
                if ($prelude !== '') {
                    $nodes[] = ['type' => 'stmt', 'text' => $prelude];
                }

                continue;
            }
            // A block.
            if (str_starts_with($prelude, '@')) {
                $name = strtolower(preg_replace('/^@([\w-]+).*$/s', '$1', $prelude));
                if (in_array($name, self::GROUPING, true)) {
                    $children = $this->parseList($css, $pos, true);
                    if ($children === null || ($css[$pos] ?? '') !== '}') {
                        return null;
                    }
                    $pos++;
                    $nodes[] = ['type' => 'block', 'prelude' => $prelude, 'children' => $children];

                    continue;
                }
            }
            $bodyEnd = $this->scanTo($css, $pos, ['{', '}']);
            if ($bodyEnd === null || $css[$bodyEnd] === '{') {
                return null; // nested rules inside a style rule: not ours to reshape
            }
            $decls = $this->declarations(substr($css, $pos, $bodyEnd - $pos));
            if ($decls === null) {
                return null;
            }
            $nodes[] = ['type' => 'rule', 'prelude' => $prelude, 'decls' => $decls];
            $pos = $bodyEnd + 1;
        }

        return $nested ? null : $nodes;
    }

    /** Position of the first of $stops outside strings, parentheses and brackets, or null. */
    protected function scanTo(string $css, int $from, array $stops): ?int
    {
        $len = strlen($css);
        $depth = 0;
        for ($i = $from; $i < $len; $i++) {
            $c = $css[$i];
            if ($c === '"' || $c === "'") {
                $j = $i + 1;
                while ($j < $len && $css[$j] !== $c) {
                    $j += $css[$j] === '\\' ? 2 : 1;
                }
                $i = $j;

                continue;
            }
            if ($c === '(' || $c === '[') {
                $depth++;
            } elseif (($c === ')' || $c === ']') && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && in_array($c, $stops, true)) {
                return $i;
            }
        }

        return null;
    }

    /** @return array<int, array{0: string, 1: string}>|null */
    protected function declarations(string $body): ?array
    {
        $out = [];
        $pos = 0;
        $len = strlen($body);
        while ($pos < $len) {
            $end = $this->scanTo($body, $pos, [';']) ?? $len;
            $decl = trim(substr($body, $pos, $end - $pos));
            $pos = $end + 1;
            if ($decl === '') {
                continue;
            }
            $colon = strpos($decl, ':');
            if ($colon === false) {
                return null;
            }
            $out[] = [trim(substr($decl, 0, $colon)), trim(substr($decl, $colon + 1))];
        }

        return $out;
    }

    // Transforming ------------------------------------------------------

    protected function transform(array $nodes): array
    {
        foreach ($nodes as $i => $node) {
            if ($node['type'] === 'block') {
                $nodes[$i]['children'] = $this->transform($node['children']);
            } elseif ($node['type'] === 'rule') {
                $nodes[$i]['prelude'] = $this->selectors($node['prelude']);
                $decls = array_map(fn ($d) => [$d[0], $this->value($d[1])], $node['decls']);
                $nodes[$i]['decls'] = $this->safeToReorder($decls) ? $this->order($decls, $node['prelude']) : $decls;
            }
        }

        return $nodes;
    }

    protected function selectors(string $prelude): string
    {
        $parts = [];
        $pos = 0;
        while (($end = $this->scanTo($prelude, $pos, [','])) !== null) {
            $parts[] = trim(substr($prelude, $pos, $end - $pos));
            $pos = $end + 1;
        }
        $parts[] = trim(substr($prelude, $pos));
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));
        if (count($parts) > 1) {
            usort($parts, fn ($a, $b) => strcmp(hash_hmac('md5', $a, $this->seed.'sel'), hash_hmac('md5', $b, $this->seed.'sel')));
        }

        return implode($this->style['comma'] || $this->style['format'] > 0 ? ', ' : ',', $parts);
    }

    /** Declarations reorder freely when no two of them set the same property family. */
    protected function safeToReorder(array $decls): bool
    {
        if (count($decls) < 2) {
            return false;
        }
        // A logical size (inline-size) and a physical one (width) set the same thing.
        $props = array_map(fn ($d) => strtolower(trim($d[0])), $decls);
        if (preg_grep('/^(min-|max-)?(block|inline)-size$/', $props) && preg_grep('/^(min-|max-)?(width|height)$/', $props)) {
            return false;
        }
        $seen = [];
        foreach ($decls as [$prop]) {
            $family = self::family($prop);
            if (isset($seen[$family])) {
                return false;
            }
            $seen[$family] = true;
        }

        return true;
    }

    public static function family(string $prop): string
    {
        $prop = strtolower(trim($prop));
        if (str_starts_with($prop, '--')) {
            return $prop;
        }
        $prop = preg_replace('/^-(webkit|moz|ms|o)-/', '', $prop);
        $first = explode('-', $prop)[0];

        return match (true) {
            in_array($prop, ['top', 'right', 'bottom', 'left'], true) || $first === 'inset' => 'inset',
            in_array($prop, ['gap', 'row-gap', 'column-gap', 'grid-gap', 'grid-row-gap', 'grid-column-gap'], true) => 'gap',
            $prop === 'line-height' || $first === 'font' => 'font',
            in_array($first, ['place', 'align', 'justify'], true) => 'place',
            in_array($first, ['min', 'max', 'width', 'height', 'block', 'inline'], true) => $prop,
            $prop === 'all' => 'all',
            default => $first,
        };
    }

    protected function order(array $decls, string $salt): array
    {
        usort($decls, fn ($a, $b) => strcmp(hash_hmac('md5', $salt.'|'.$a[0], $this->seed.'decl'), hash_hmac('md5', $salt.'|'.$b[0], $this->seed.'decl')));

        return $decls;
    }

    /** Colour notation and decimals in a value; strings and url() stay as they are. */
    protected function value(string $value): string
    {
        $parts = preg_split('/(url\([^)]*\)|"[^"]*"|\'[^\']*\')/', $value, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                continue;
            }
            $part = preg_replace_callback('/#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})(?![0-9a-zA-Z_-])/', function ($m) {
                $hex = strtolower($m[1]);
                if ($this->style['hex'] === 1 && strlen($hex) === 3) {
                    $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
                } elseif ($this->style['hex'] === 0 && strlen($hex) === 6 && $hex[0] === $hex[1] && $hex[2] === $hex[3] && $hex[4] === $hex[5]) {
                    $hex = $hex[0].$hex[2].$hex[4];
                }

                return '#'.($this->style['upper'] ? strtoupper($hex) : $hex);
            }, $part);
            $part = $this->style['zero']
                ? preg_replace('/(?<![\w.])\.(\d)/', '0.$1', $part)
                : preg_replace('/(?<![\w.])0\.(\d)/', '.$1', $part);
            $parts[$i] = $part;
        }

        return implode('', $parts);
    }

    // Writing --------------------------------------------------------------

    protected function serialize(array $nodes, int $depth): string
    {
        $f = $this->style['format'];
        $indent = $f === 2 ? str_repeat('  ', $depth) : '';
        $out = '';
        foreach ($nodes as $node) {
            if ($node['type'] === 'stmt') {
                $out .= $indent.$node['text'].';'.($f === 0 ? '' : "\n");
            } elseif ($node['type'] === 'block') {
                $out .= $indent.$node['prelude'].($f === 0 ? '{' : " {\n").$this->serialize($node['children'], $depth + 1).$indent.'}'.($f === 0 ? '' : "\n");
            } else {
                $decls = array_map(fn ($d) => $d[0].($f === 0 ? ':' : ': ').$d[1], $node['decls']);
                if ($f === 2) {
                    $inner = $indent.'  '.implode(";\n{$indent}  ", $decls).($decls !== [] ? ";\n" : '');
                    $out .= $indent.$node['prelude']." {\n".$inner.$indent."}\n";
                } else {
                    $body = implode($f === 0 ? ';' : '; ', $decls).($this->style['semicolon'] && $decls !== [] ? ';' : '');
                    $out .= $f === 0 ? $node['prelude'].'{'.$body.'}' : $node['prelude'].' { '.$body.' }'."\n";
                }
            }
        }

        return $out;
    }
}
