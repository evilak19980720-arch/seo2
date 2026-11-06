<?php

namespace App\Services\Content;

/**
 * Finds text that is not in the site's language: letters of a foreign script
 * (Chinese words inside a Vietnamese sentence) and whole sentences written in
 * another language (a Portuguese tagline on a Vietnamese site). Names that
 * stay as they are in every language (brand, games, providers) are masked
 * first, so "Lord of the Ocean Magic" never counts as English.
 *
 * Works for every language: script languages must keep to their script (plus
 * Latin letters for names), Latin-script languages to Latin letters, and a
 * Latin sentence is foreign when it carries none of the site language's own
 * words or letters while it carries another language's common words.
 */
class LanguageGuard
{
    /** Scripts each script language may use besides Latin (for names). */
    protected const SCRIPTS = [
        'th' => '\p{Thai}', 'ar' => '\p{Arabic}', 'fa' => '\p{Arabic}', 'ur' => '\p{Arabic}', 'hi' => '\p{Devanagari}', 'mr' => '\p{Devanagari}', 'ne' => '\p{Devanagari}',
        'bn' => '\p{Bengali}', 'ta' => '\p{Tamil}', 'te' => '\p{Telugu}', 'kn' => '\p{Kannada}', 'ml' => '\p{Malayalam}', 'gu' => '\p{Gujarati}', 'pa' => '\p{Gurmukhi}',
        'ru' => '\p{Cyrillic}', 'uk' => '\p{Cyrillic}', 'bg' => '\p{Cyrillic}', 'sr' => '\p{Cyrillic}', 'kk' => '\p{Cyrillic}', 'mn' => '\p{Cyrillic}',
        'ja' => '\p{Hiragana}\p{Katakana}\p{Han}', 'ko' => '\p{Hangul}\p{Han}', 'zh' => '\p{Han}', 'el' => '\p{Greek}', 'he' => '\p{Hebrew}',
        'km' => '\p{Khmer}', 'lo' => '\p{Lao}', 'my' => '\p{Myanmar}', 'ka' => '\p{Georgian}', 'hy' => '\p{Armenian}', 'si' => '\p{Sinhala}', 'am' => '\p{Ethiopic}',
    ];

    /**
     * Letters only one language (of those we tell apart) uses: a sentence with one of them is in that
     * language. Vietnamese keeps only its own letters (ă ơ ư đ and the dot-below / hook-above vowels),
     * not the accents it shares with French or Portuguese.
     */
    protected const OWN_LETTERS = [
        'vi' => 'ăằắẳẵặơờớởỡợưừứửữựđạảấầẩẫậẹẻẽếềểễệỉịĩọỏốồổỗộụủũỳỵỷỹ',
        'pt' => 'ãõ',
        'es' => 'ñ¿¡',
        'de' => 'ßäöü',
        'pl' => 'ąćęłńśźż',
        'tr' => 'ğış',
        'fr' => 'œæëïÿ',
        'ro' => 'ășț',
        'cs' => 'ěřůčšž',
    ];

    /** Languages whose own letters appear in almost every sentence: a sentence without any is not theirs. */
    protected const ALWAYS_MARKED = ['vi'];

    /** Fewer words than this are labels or names: only their script is checked. */
    public const MIN_WORDS = 5;

    /**
     * @param  array<int, string>  $names  names kept in any language (brand, product, games, providers)
     */
    public function __construct(public readonly string $lang, array $names = [])
    {
        $names = array_values(array_unique(array_filter(array_map(fn ($n) => trim((string) $n), $names), fn ($n) => mb_strlen($n) >= 2)));
        usort($names, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $this->names = $names;
    }

    /** @var array<int, string> longest first */
    protected array $names;

    public static function base(string $lang): string
    {
        $lang = strtolower(explode('-', str_replace('_', '-', $lang))[0]);

        return ['tl' => 'fil', 'in' => 'id', 'iw' => 'he'][$lang] ?? $lang;
    }

    /** True when the text has nothing foreign in it. */
    public function clean(string $text): bool
    {
        return $this->foreignRuns($text) === [] && $this->foreignSentences($text) === [];
    }

    /**
     * Runs of letters in a script the site's language does not use (names masked).
     *
     * @return array<int, string>
     */
    public function foreignRuns(string $text): array
    {
        $text = $this->mask($text);
        $lang = self::base($this->lang);
        $own = self::SCRIPTS[$lang] ?? null;
        // Letters that are neither Latin nor the language's own script; Latin is always allowed for names.
        $pattern = $own === null
            ? '/[^\P{L}\p{Latin}]+/u'
            : '/[^\P{L}\p{Latin}'.$own.']+/u';
        preg_match_all($pattern, $text, $m);

        return array_values(array_filter($m[0], fn ($run) => trim($run) !== ''));
    }

    /**
     * Sentences (5+ words once names are masked) that are written in another Latin-script language.
     *
     * @return array<int, string> the sentences as they stand in the text
     */
    public function foreignSentences(string $text): array
    {
        $lang = self::base($this->lang);
        if (isset(self::SCRIPTS[$lang])) {
            // A script language's Latin sentence: the script check already catches foreign scripts;
            // a whole Latin sentence without one letter of the script is another language.
            $out = [];
            foreach ($this->sentences($text) as $sentence) {
                $masked = $this->mask($sentence);
                $words = $this->words($masked);
                if (count($words) >= self::MIN_WORDS && ! preg_match('/['.self::SCRIPTS[$lang].']/u', $masked)) {
                    $out[] = $sentence;
                }
            }

            return $out;
        }
        $stop = LanguageDetector::stopwords();
        if (! isset($stop[$lang]) && ! isset(self::OWN_LETTERS[$lang])) {
            return []; // nothing to tell this language apart with
        }
        $ownStops = array_flip($stop[$lang] ?? []);
        $out = [];
        foreach ($this->sentences($text) as $sentence) {
            $masked = $this->mask($sentence);
            $words = $this->words($masked);
            if (count($words) < self::MIN_WORDS) {
                continue;
            }
            $ownHits = count(array_filter($words, fn ($w) => isset($ownStops[$w])));
            $ownLetters = isset(self::OWN_LETTERS[$lang]) && preg_match('/['.self::OWN_LETTERS[$lang].']/iu', $masked);
            if ($ownHits > 0 || $ownLetters) {
                continue;
            }
            $other = 0;
            foreach ($stop as $code => $list) {
                if ($code === $lang) {
                    continue;
                }
                $distinct = array_flip(array_diff($list, $stop[$lang] ?? []));
                $hits = count(array_filter($words, fn ($w) => isset($distinct[$w])));
                if (isset(self::OWN_LETTERS[$code]) && preg_match('/['.self::OWN_LETTERS[$code].']/iu', $masked)) {
                    $hits += 2;
                }
                $other = max($other, $hits);
            }
            // Another language's words, or (for languages that mark nearly every sentence) none of ours.
            if ($other >= 2 || in_array($lang, self::ALWAYS_MARKED, true)) {
                $out[] = $sentence;
            }
        }

        return $out;
    }

    /**
     * Everything foreign in the text: the sentences, then loose foreign-script runs outside them.
     *
     * @return array<int, string>
     */
    public function problems(string $text): array
    {
        $sentences = $this->foreignSentences($text);
        $rest = $text;
        foreach ($sentences as $s) {
            $rest = str_replace($s, ' ', $rest);
        }

        return array_values(array_unique([...$sentences, ...$this->foreignRuns($rest)]));
    }

    /**
     * Last resort when no translation could be had: drop foreign sentences and foreign-script runs,
     * keeping the rest of the text readable.
     */
    public function strip(string $text): string
    {
        foreach ($this->foreignSentences($text) as $sentence) {
            $text = str_replace($sentence, '', $text);
        }
        $lang = self::base($this->lang);
        $own = self::SCRIPTS[$lang] ?? null;
        $pattern = $own === null ? '/[^\P{L}\p{Latin}]+/u' : '/[^\P{L}\p{Latin}'.$own.']+/u';
        // Keep names that use another script (masked by position).
        [$masked, $map] = $this->maskWithMap($text);
        $masked = preg_replace($pattern, '', $masked);
        $text = strtr($masked, $map);
        // Tidy what the removal left: doubled spaces, a space before punctuation, empty brackets.
        $text = preg_replace(['/\(\s*\)/u', '/[ \t]{2,}/u', '/\s+([,.;:!?])/u', '/^[\s,.;:–—|-]+|[\s,;:–—|-]+$/u'], ['', ' ', '$1', ''], $text);

        return trim($text);
    }

    /** @return array<int, string> */
    protected function sentences(string $text): array
    {
        $parts = preg_split('/(?<=[.!?。！？;；:\n])\s+|\s*[|•·–—]\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }

    /** @return array<int, string> lower-case words of letters only */
    protected function words(string $text): array
    {
        return preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** Names, web addresses, codes and numbers become blanks. */
    protected function mask(string $text): string
    {
        return $this->maskWithMap($text)[0];
    }

    /** @return array{0: string, 1: array<string, string>} */
    protected function maskWithMap(string $text): array
    {
        $map = [];
        $i = 0;
        foreach ($this->names as $name) {
            if (mb_stripos($text, $name) === false) {
                continue;
            }
            $text = preg_replace_callback('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![\p{L}\p{N}])/iu', function ($m) use (&$map, &$i) {
                $key = "\u{E000}".mb_chr(0xE100 + $i++)."\u{E001}";
                $map[$key] = $m[0];

                return $key;
            }, $text);
        }
        // Web addresses and words with digits or several capitals (W9bet, RTP, PG) are names too.
        $text = preg_replace_callback('/\b(?:https?:\/\/)?[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+\S*|\b(?=[\p{L}\p{N}]*\p{N})[\p{L}\p{N}]+\b|\b\p{Lu}{2,}\b/u', function ($m) use (&$map, &$i) {
            $key = "\u{E000}".mb_chr(0xE100 + $i++)."\u{E001}";
            $map[$key] = $m[0];

            return $key;
        }, $text);

        return [$text, $map];
    }
}
