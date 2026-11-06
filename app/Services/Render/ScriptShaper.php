<?php

namespace App\Services\Render;

/**
 * Gives the theme's small inline scripts a per-site shape, so no two sites
 * carry the same script bytes: local variable, parameter and function names
 * are renamed, strings use the site's quote style, and the wrapper takes one
 * of the equivalent forms. Only scripts the theme writes pass through here.
 */
class ScriptShaper
{
    /** Names that are not the script's own (globals, DOM API, keywords). */
    protected const RESERVED = [
        'break', 'case', 'catch', 'class', 'const', 'continue', 'debugger', 'default', 'delete', 'do', 'else', 'export', 'extends', 'finally', 'for', 'function', 'if', 'import', 'in', 'instanceof', 'let', 'new', 'return', 'super', 'switch', 'this', 'throw', 'try', 'typeof', 'var', 'void', 'while', 'with', 'yield', 'await', 'async', 'of', 'null', 'true', 'false', 'undefined', 'NaN', 'Infinity',
        'window', 'document', 'navigator', 'location', 'localStorage', 'sessionStorage', 'console', 'Math', 'JSON', 'Date', 'Object', 'Array', 'String', 'Number', 'Boolean', 'Promise', 'fetch', 'setTimeout', 'setInterval', 'clearInterval', 'clearTimeout', 'matchMedia', 'addEventListener', 'removeEventListener', 'requestIdleCallback', 'decodeURIComponent', 'encodeURIComponent', 'parseInt', 'parseFloat', 'gtag', 'dataLayer', 'arguments', 'RegExp', 'Error', 'Symbol', 'Map', 'Set',
    ];

    protected const LETTERS = 'abcdefghijklmnopqrstuvwxyz';

    public function __construct(protected string $seed) {}

    protected function int(string $salt, int $max): int
    {
        return $max <= 1 ? 0 : hexdec(substr(hash_hmac('sha256', 'js|'.$salt, $this->seed), 0, 8)) % $max;
    }

    public function shape(string $js): string
    {
        [$code, $strings] = $this->extractStrings($js);
        if ($code === null) {
            return $js;
        }
        $code = $this->rename($code);
        $code = $this->wrapper($code);
        $quote = $this->int('quote', 2) === 0 ? "'" : '"';

        return preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', function ($m) use ($strings, $quote) {
            [$q, $body] = $strings[(int) $m[1]];
            if ($q === 'regex') {
                return $body;
            }
            if ($q === '`') {
                return '`'.$body.'`';
            }
            // Switch quote style only when the body has neither quote nor escape.
            if ($q !== $quote && ! str_contains($body, $quote) && ! str_contains($body, '\\')) {
                return $quote.$body.$quote;
            }

            return $q.$body.$q;
        }, $code) ?? $js;
    }

    /**
     * Strings and regular expression literals become placeholders, so renaming never touches them.
     *
     * @return array{0: ?string, 1: array<int, array{0: string, 1: string}>}
     */
    protected function extractStrings(string $js): array
    {
        $strings = [];
        $out = '';
        $len = strlen($js);
        $prev = '';
        for ($i = 0; $i < $len; $i++) {
            $c = $js[$i];
            if ($c === '"' || $c === "'" || $c === '`') {
                $j = $i + 1;
                while ($j < $len && $js[$j] !== $c) {
                    $j += $js[$j] === '\\' ? 2 : 1;
                }
                if ($j >= $len) {
                    return [null, []];
                }
                $strings[] = [$c, substr($js, $i + 1, $j - $i - 1)];
                $out .= "\u{E000}".(count($strings) - 1)."\u{E001}";
                $i = $j;
                $prev = 'x';

                continue;
            }
            // A regex literal starts where a value is expected (after ( , = : [ ! & | ? { } ; or return).
            if ($c === '/' && ($js[$i + 1] ?? '') !== '/' && ($js[$i + 1] ?? '') !== '*' && (preg_match('/[(,=:\[!&|?{};]$/', rtrim($out)) || preg_match('/\breturn\s*$/', $out))) {
                $j = $i + 1;
                $class = false;
                while ($j < $len && ($js[$j] !== '/' || $class)) {
                    if ($js[$j] === '\\') {
                        $j += 2;

                        continue;
                    }
                    if ($js[$j] === '[') {
                        $class = true;
                    } elseif ($js[$j] === ']') {
                        $class = false;
                    }
                    $j++;
                }
                if ($j >= $len) {
                    return [null, []];
                }
                while ($j + 1 < $len && ctype_alpha($js[$j + 1])) {
                    $j++;
                }
                $strings[] = ['regex', substr($js, $i, $j - $i + 1)];
                $out .= "\u{E000}".(count($strings) - 1)."\u{E001}";
                $i = $j;

                continue;
            }
            $out .= $c;
            $prev = $c;
        }

        return [$out, $strings];
    }

    /** Declared names (var lists, function names and parameters) get per-site names. */
    protected function rename(string $code): string
    {
        $names = [];
        preg_match_all('/\bfunction\s+([A-Za-z_$][\w$]*)/', $code, $m);
        $names = [...$names, ...$m[1]];
        preg_match_all('/\bfunction\s*[\w$]*\s*\(([^)]*)\)/', $code, $m);
        foreach ($m[1] as $params) {
            $names = [...$names, ...array_filter(array_map('trim', explode(',', $params)))];
        }
        preg_match_all('/\bcatch\s*\(\s*([A-Za-z_$][\w$]*)\s*\)/', $code, $m);
        $names = [...$names, ...$m[1]];
        // var a=…,b=…: names after "var" and after top-level commas of the list.
        preg_match_all('/\b(?:var|let|const)\s+([^;]*)/', $code, $m);
        foreach ($m[1] as $list) {
            $depth = 0;
            $piece = '';
            foreach (str_split($list.',') as $ch) {
                if (in_array($ch, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($ch, [')', ']', '}'], true)) {
                    $depth--;
                }
                if ($ch === ',' && $depth === 0) {
                    if (preg_match('/^\s*([A-Za-z_$][\w$]*)/', $piece, $n)) {
                        $names[] = $n[1];
                    }
                    $piece = '';
                } else {
                    $piece .= $ch;
                }
                if ($depth < 0) {
                    break;
                }
            }
        }
        $names = array_values(array_unique(array_filter($names, fn ($n) => preg_match('/^[A-Za-z_$][\w$]*$/', $n) && ! in_array($n, self::RESERVED, true))));
        if ($names === []) {
            return $code;
        }
        $map = [];
        $used = array_flip(self::RESERVED);
        // Names the code uses but does not declare (globals, properties) are never handed out.
        preg_match_all('/[A-Za-z_$][\w$]*/', $code, $all);
        foreach ($all[0] as $word) {
            $used[$word] = true;
        }
        foreach ($names as $i => $name) {
            for ($try = 0; ; $try++) {
                $len = 1 + $this->int("len|{$name}|{$try}", 3);
                $alias = '';
                for ($k = 0; $k < $len; $k++) {
                    $alias .= self::LETTERS[$this->int("ch|{$name}|{$try}|{$k}", 26)];
                }
                if (! isset($used[$alias]) || ($try > 40 && ! in_array($alias, $map, true) && ! in_array($alias, $names, true))) {
                    break;
                }
            }
            $used[$alias] = true;
            $map[$name] = $alias;
        }

        // Rename identifiers that are not property names (after ".") or object keys ({key: / ,key:).
        return preg_replace_callback('/(?<![\w$.])([A-Za-z_$][\w$]*)(?![\w$])/', function ($m) use ($map) {
            return $map[$m[1]] ?? $m[1];
        }, $this->protectKeys($code, $map)) ?? $code;
    }

    /** @var array<int, string> object literal keys set aside while names change */
    protected array $keys = [];

    /** Object literal keys that share a declared name keep it ({left: x} stays {left: …}). */
    protected function protectKeys(string $code, array $map): string
    {
        $this->keys = [];

        return preg_replace_callback('/([{,]\s*)([A-Za-z_$][\w$]*)(\s*:)/', function ($m) use ($map) {
            if (! isset($map[$m[2]])) {
                return $m[0];
            }
            $this->keys[] = $m[2];

            return $m[1]."\u{E006}".(count($this->keys) - 1)."\u{E007}".$m[3];
        }, $code) ?? $code;
    }

    /** "(function(){…})();", "(function(){…}());" or "!function(){…}();" per site. */
    protected function wrapper(string $code): string
    {
        $code = preg_replace_callback('/\x{E006}(\d+)\x{E007}/u', fn ($m) => $this->keys[(int) $m[1]] ?? '', $code) ?? $code;
        $trim = trim($code);
        if (! preg_match('/^\(function\(\)\{(.*)\}\)\(\);?$/s', $trim, $m)) {
            return $code;
        }
        $body = $m[1];

        return match ($this->int('wrap', 3)) {
            1 => '(function(){'.$body.'}());',
            2 => '!function(){'.$body.'}();',
            default => '(function(){'.$body.'})();',
        };
    }
}
