<?php

namespace App\Services\Render;

use App\Models\Site;
use App\Services\Content\LanguageFixer;
use App\Services\Content\LanguageGuard;
use App\Services\Content\ReferenceScrubber;

/**
 * The last check before a page is written: every text a visitor or a search
 * engine reads (text, alt/title/aria-label/placeholder, meta content, the
 * <title> and JSON-LD strings) must be in the site's language. Texts that are
 * not are rewritten by LanguageFixer in place; the markup itself is left
 * exactly as rendered.
 */
class OutputLanguageFilter
{
    protected LanguageGuard $guard;

    protected ReferenceScrubber $scrubber;

    /** @var array<int, string> pages whose text had to be fixed, for the task log */
    public array $fixed = [];

    public function __construct(protected Site $site, protected ?LanguageFixer $fixer = null)
    {
        $names = LanguageFixer::names($site);
        $this->guard = new LanguageGuard($site->language(), $names);
        $this->scrubber = new ReferenceScrubber($site, $names);
        $this->fixer ??= app(LanguageFixer::class);
    }

    public function apply(string $html, string $path = ''): string
    {
        $html = $this->scrub($html);
        $segments = $this->segments($html);
        $dirty = array_filter($segments, fn ($s) => ! $this->guard->clean($s['text']));
        if ($dirty === []) {
            return $html;
        }
        $fixed = $this->fixer->fix($this->site, array_map(fn ($s) => $s['text'], $dirty), $this->guard);

        $replace = [];
        foreach ($dirty as $key => $segment) {
            $new = trim((string) ($fixed[$key] ?? ''));
            $new = match ($segment['kind']) {
                'json' => substr((string) json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG), 1, -1),
                default => htmlspecialchars($new, ENT_QUOTES, 'UTF-8', false),
            };
            $replace[$segment['raw']] = $segment['kind'] === 'text' ? $segment['lead'].$new.$segment['trail'] : $new;
        }
        $html = $this->replaceAll($html, $dirty, $replace);
        // Text that had to go completely leaves no empty paragraph, heading or caption behind.
        $html = preg_replace('#<(p|h[1-6]|li|figcaption|dt|dd|blockquote)\b[^>]*>\s*</\1>#u', '', $html) ?? $html;
        $this->fixed[] = $path === '' ? '/' : '/'.trim($path, '/').'/';

        return $html;
    }

    /** The reference site's brand and addresses are replaced by the site's own, its links unlinked. */
    protected function scrub(string $html): string
    {
        $html = $this->scrubber->links($html);
        $changed = [];
        $replace = [];
        foreach ($this->segments($html) as $key => $segment) {
            $new = $this->scrubber->text($segment['text']);
            if ($new === $segment['text']) {
                continue;
            }
            $changed[$key] = $segment;
            $new = $segment['kind'] === 'json'
                ? substr((string) json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG), 1, -1)
                : htmlspecialchars($new, ENT_QUOTES, 'UTF-8', false);
            $replace[$segment['raw']] = $segment['kind'] === 'text' ? $segment['lead'].$new.$segment['trail'] : $new;
        }

        return $changed === [] ? $html : $this->replaceAll($html, $changed, $replace);
    }

    /**
     * Texts as they stand in the HTML.
     *
     * @return array<int, array{kind: string, raw: string, text: string, lead?: string, trail?: string}>
     */
    protected function segments(string $html): array
    {
        $out = [];
        // JSON-LD strings (names, descriptions, questions and answers…), web addresses aside.
        preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#si', $html, $ld);
        foreach ($ld[1] as $json) {
            preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/u', $json, $strings);
            foreach ($strings[1] as $raw) {
                $text = json_decode('"'.$raw.'"');
                if (is_string($text) && preg_match('/\p{L}{2}/u', $text) && ! preg_match('#^(https?:|/|@|[a-z]+:)#i', $text) && ! str_contains($text, '://')) {
                    $out[] = ['kind' => 'json', 'raw' => $raw, 'text' => $text];
                }
            }
        }
        // Visible text: scripts, styles and inline SVG code left out.
        $body = preg_replace('#<(script|style|noscript|template|svg)\b.*?</\1>#si', '', $html) ?? $html;
        preg_match_all('/>([^<>]+)</u', $body, $texts);
        foreach ($texts[1] as $raw) {
            if (! preg_match('/\p{L}/u', $raw)) {
                continue;
            }
            preg_match('/^(\s*)(.*?)(\s*)$/su', $raw, $m);
            $out[] = ['kind' => 'text', 'raw' => $raw, 'text' => html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'lead' => $m[1], 'trail' => $m[3]];
        }
        // Attributes people or search engines read.
        preg_match_all('/<(?:meta|img|a|button|input|abbr|area|iframe|figure|nav|section|span|div|svg|label|textarea|link)\b[^>]*>/iu', $body, $tags);
        foreach ($tags[0] as $tag) {
            $isMeta = stripos($tag, '<meta') === 0;
            preg_match_all('/\s(alt|title|aria-label|placeholder|content)="([^"]*)"/iu', $tag, $attrs, PREG_SET_ORDER);
            foreach ($attrs as [, $name, $raw]) {
                if (strtolower($name) === 'content' && (! $isMeta || ! preg_match('/(name|property)="(description|og:title|og:description|og:site_name|twitter:title|twitter:description|og:image:alt|twitter:image:alt)"/i', $tag))) {
                    continue;
                }
                if (preg_match('/\p{L}/u', $raw)) {
                    $out[] = ['kind' => 'attr', 'raw' => $raw, 'text' => html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
                }
            }
        }

        return $out;
    }

    /** Replaces each dirty text where it stands: text between tags, attribute values, JSON strings. */
    protected function replaceAll(string $html, array $dirty, array $replace): string
    {
        $text = [];
        $attr = [];
        $json = [];
        foreach ($dirty as $segment) {
            match ($segment['kind']) {
                'text' => $text[$segment['raw']] = $replace[$segment['raw']],
                'attr' => $attr[$segment['raw']] = $replace[$segment['raw']],
                'json' => $json[$segment['raw']] = $replace[$segment['raw']],
            };
        }
        if ($json !== []) {
            $html = preg_replace_callback('#(<script[^>]+application/ld\+json[^>]*>)(.*?)(</script>)#si', fn ($m) => $m[1].preg_replace_callback(
                '/"((?:[^"\\\\]|\\\\.)*)"/u', fn ($s) => isset($json[$s[1]]) ? '"'.$json[$s[1]].'"' : $s[0], $m[2]).$m[3], $html) ?? $html;
        }
        if ($attr !== []) {
            $html = preg_replace_callback('/(\s(?:alt|title|aria-label|placeholder|content)=")([^"]*)(")/iu', fn ($m) => isset($attr[$m[2]]) ? $m[1].$attr[$m[2]].$m[3] : $m[0], $html) ?? $html;
        }
        if ($text !== []) {
            // Only between tags, and never inside scripts or styles.
            $parts = preg_split('#(<(script|style|noscript|template|svg)\b.*?</\2>)#si', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
            foreach ($parts as $i => $part) {
                if (preg_match('#^<(script|style|noscript|template|svg)\b#i', $part) || in_array(strtolower($part), ['script', 'style', 'noscript', 'template', 'svg'], true)) {
                    continue;
                }
                $parts[$i] = preg_replace_callback('/>([^<>]+)</u', fn ($m) => isset($text[$m[1]]) ? '>'.$text[$m[1]].'<' : $m[0], $part) ?? $part;
            }
            // preg_split with a capture group repeats the tag name: drop those bare names again.
            $html = '';
            for ($i = 0; $i < count($parts); $i++) {
                $html .= $parts[$i];
                if (preg_match('#^<(script|style|noscript|template|svg)\b#i', $parts[$i])) {
                    $i++;
                }
            }
        }

        return $html;
    }
}
