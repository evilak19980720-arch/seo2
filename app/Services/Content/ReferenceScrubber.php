<?php

namespace App\Services\Content;

use App\Models\Site;

/**
 * Keeps the reference site's identity off a generated site: its brand and its
 * domains are never named or linked (audit 2026-11-06: "W9bet.com" and a
 * reference look-up domain showed in copy and links).
 *
 * - A link to the reference site (or any host carrying its brand label) loses
 *   its link; the text stays.
 * - The reference host, and any other web address named in the copy that is
 *   not the site's own, a well-known platform or one of the site's own names
 *   (game or provider), becomes the site's own domain.
 * - The reference brand word ("W9bet", "van88") becomes the site's brand name.
 *   Only brand-like labels are replaced as bare words (with a digit, or mixed
 *   letters and digits); a plain word label such as "jogos" in jogos.com is
 *   only replaced in its domain form, so ordinary words are never touched.
 */
class ReferenceScrubber
{
    /** Domain endings a web address in copy is recognised by. */
    protected const TLDS = 'com|net|org|info|biz|io|co|app|bet|vip|club|top|site|online|xyz|cfd|sbs|live|win|casino|games|game|fun|shop|store|cc|me|tv|pro|asia|link|click|space|website|life|world|today|vn|br|ph|id|th|in|my|mx|ar|cl|pe|pt|es|uk|us|ru|tr|pl|de|fr|it|nl|jp|kr|bd|pk|ng|ke|za|eg|sa|ae';

    /** Hosts that may always be named (platforms, app stores, help organisations). */
    protected const KEEP_HOSTS = [
        'google.com', 'play.google.com', 'apple.com', 'apps.apple.com', 'facebook.com', 'fb.com', 'm.me', 'instagram.com', 'youtube.com', 'youtu.be',
        'tiktok.com', 'telegram.org', 't.me', 'whatsapp.com', 'wa.me', 'x.com', 'twitter.com', 'zalo.me', 'line.me', 'discord.gg', 'discord.com',
        'gamcare.org.uk', 'begambleaware.org', 'gamblingtherapy.org', 'ncpgambling.org', 'responsiblegambling.org', 'gamblersanonymous.org',
    ];

    protected ?string $refHost = null;

    protected ?string $refLabel = null;

    protected string $ownHost;

    protected string $brand;

    /** @var array<string, true> the site's own names, squashed (lowercase letters and digits only) */
    protected array $own = [];

    public function __construct(Site $site, array $names = [])
    {
        $site->loadMissing('domain');
        $this->ownHost = strtolower((string) $site->domain?->name);
        $this->brand = trim((string) ($site->name ?: $site->product_name));
        foreach ([$site->name, $site->product_name, $this->ownHost, self::label($this->ownHost), ...$names] as $name) {
            if (is_string($name) && ($s = self::squash($name)) !== '') {
                $this->own[$s] = true;
            }
        }
        $host = strtolower((string) parse_url((string) $site->reference_url, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        if ($host !== '' && $host !== $this->ownHost) {
            $this->refHost = $host;
            $label = self::label($host);
            // A reference that shares the site's own name is the site's own brand.
            if ($label !== null && strlen($label) >= 3 && ! isset($this->own[self::squash($label)])) {
                $this->refLabel = $label;
            }
        }
    }

    /** True when there is a reference to keep off the pages, or any copy could name a foreign address. */
    public function active(): bool
    {
        return $this->ownHost !== '';
    }

    /** The main label of a host: "w9bet" for www.w9bet.com, "jogo" for jogo.com.br. */
    public static function label(string $host): ?string
    {
        $parts = explode('.', strtolower(preg_replace('/^www\./', '', $host)));
        if (count($parts) < 2) {
            return null;
        }
        // Two-part endings (com.br, co.uk, com.vn…).
        $second = $parts[count($parts) - 2];
        $index = count($parts) >= 3 && in_array($second, ['com', 'co', 'net', 'org', 'gov', 'edu', 'ac'], true) ? count($parts) - 3 : count($parts) - 2;

        return $parts[$index] ?? null;
    }

    protected static function squash(string $text): string
    {
        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($text)) ?? '';
    }

    /** The reference label is a brand word (letters with digits) and may be replaced on its own. */
    protected function brandLike(): bool
    {
        return $this->refLabel !== null && preg_match('/\d/', $this->refLabel) && preg_match('/[a-z]/', $this->refLabel);
    }

    /** Whether a host is the reference site or carries its brand label. */
    public function isReference(string $host): bool
    {
        $host = preg_replace('/^www\./', '', strtolower($host));
        if ($this->refHost !== null && ($host === $this->refHost || str_ends_with($host, '.'.$this->refHost))) {
            return true;
        }

        return $this->brandLike() && str_contains(self::squash($host), self::squash($this->refLabel));
    }

    /** Whether a host may be named in copy as it is. */
    protected function keeps(string $host): bool
    {
        $host = preg_replace('/^www\./', '', strtolower($host));
        if ($host === $this->ownHost || str_ends_with($host, '.'.$this->ownHost)) {
            return true;
        }
        foreach (self::KEEP_HOSTS as $keep) {
            if ($host === $keep || str_ends_with($host, '.'.$keep)) {
                return true;
            }
        }
        if (preg_match('/\.(gov|edu)(\.[a-z]{2})?$/', $host)) {
            return true;
        }
        $label = self::label($host);

        // A name of the site's own ("Slither.io", a provider's domain like pgsoft.com for "PG Soft").
        return ! $this->isReference($host) && (isset($this->own[self::squash($host)]) || ($label !== null && isset($this->own[self::squash($label)])));
    }

    /** Copy with the reference's addresses and brand word replaced by the site's own. */
    public function text(string $text): string
    {
        if (! $this->active() || $text === '') {
            return $text;
        }
        // The reference's e-mail addresses are its contact details, not the site's: they go.
        $text = preg_replace_callback('/[\w.+-]+@([a-z0-9.-]+\.[a-z]{2,})/iu', fn ($m) => $this->isReference($m[1]) ? "\u{E00F}" : $m[0], $text) ?? $text;
        $text = trim(preg_replace('/\s*\x{E00F}\s*/u', ' ', $text) ?? $text);
        // Web addresses (with or without a scheme), never an e-mail address or a file name.
        $text = preg_replace_callback(
            '~(?<![\w@.-])(?:https?://)?((?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:'.self::TLDS.'))(?:/[^\s<>"\')]*)?(?![\w@-])~iu',
            function ($m) {
                $host = strtolower($m[1]);
                if ($this->keeps($host)) {
                    return $m[0];
                }

                return $this->ownHost;
            },
            $text
        ) ?? $text;
        if ($this->brandLike()) {
            $text = preg_replace('/(?<![\p{L}\p{N}_.@-])'.preg_quote($this->refLabel, '/').'(?![\p{L}\p{N}_-])/iu', $this->brand, $text) ?? $text;
        }

        return $text;
    }

    /** Links to the reference site lose their link and keep their text. */
    public function links(string $html): string
    {
        if (! $this->active()) {
            return $html;
        }

        return preg_replace_callback('#<a\b([^>]*)\shref="(?:https?:)?//([^/"?\#:]+)[^"]*"([^>]*)>(.*?)</a>#si', function ($m) {
            if (! $this->isReference($m[2])) {
                return $m[0];
            }

            return $m[4];
        }, $html) ?? $html;
    }
}
