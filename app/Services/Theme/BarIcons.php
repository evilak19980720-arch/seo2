<?php

namespace App\Services\Theme;

/**
 * Icons of the phone bottom bar: each page gets an icon that says what it is
 * (games, promotions, help…), drawn in one of a few shapes per topic, so
 * sites differ. Line icons on a 24px grid; the bar's style decides how they
 * are painted (line, bold, duotone, on a chip, with a dot).
 */
class BarIcons
{
    /** Shapes per topic (inner SVG of a 24×24 view box). */
    public const GLYPHS = [
        'home' => [
            '<path d="M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z"/>',
            '<path d="M4 10.5L12 4l8 6.5V20H4z"/><path d="M10 20v-5h4v5"/>',
            '<rect x="5" y="10" width="14" height="10" rx="2"/><path d="M2.5 11.5L12 3.5l9.5 8"/><path d="M12 14v2"/>',
            '<path d="M3 12l9-8 9 8"/><path d="M5 10v10h14V10"/><path d="M16 6V3h2v5"/>',
            '<path d="M4 20V10l8-6 8 6v10z"/><path d="M10 20v-4a2 2 0 0 1 4 0v4"/>',
        ],
        'games' => [
            '<path d="M6 8h12a4 4 0 0 1 4 4v1a4 4 0 0 1-7 2.6l-1-.6h-4l-1 .6A4 4 0 0 1 2 13v-1a4 4 0 0 1 4-4z"/><path d="M7 10.5v3M5.5 12h3"/><path d="M16 11h.01M18 13h.01"/>',
            '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
            '<rect x="3" y="3" width="18" height="18" rx="4"/><path d="M8 8h.01M16 16h.01M12 12h.01M16 8h.01M8 16h.01"/>',
            '<circle cx="12" cy="6.5" r="2.5"/><path d="M12 9v6"/><rect x="4" y="15" width="16" height="5" rx="2"/>',
            '<rect x="3" y="6" width="11" height="15" rx="2"/><path d="M10 3h9a2 2 0 0 1 2 2v13"/><path d="M8.5 11l2 2.5-2 2.5-2-2.5z"/>',
        ],
        'slots' => [
            '<rect x="2" y="5" width="20" height="14" rx="2.5"/><path d="M8.7 5v14M15.3 5v14"/><path d="M4.5 12h2M11 12h2M17.5 12h2"/>',
            '<circle cx="7" cy="17" r="3"/><circle cx="17" cy="17" r="3"/><path d="M7 14c1-5 4-8 9-10M17 14c-.6-4-.8-7-1-10"/>',
            '<path d="M7 4h10M9 4c0 6 6 6 6 12v4H9v-4"/><path d="M12 20v-4"/>',
            '<path d="M6 5h12l-6 15"/><path d="M9 12h6"/>',
            '<rect x="3" y="4" width="18" height="16" rx="3"/><path d="M3 12h18"/><path d="M7.5 8v8M12 8v8M16.5 8v8"/>',
        ],
        'providers' => [
            '<path d="M12 3l9 5-9 5-9-5z"/><path d="M3 13l9 5 9-5"/>',
            '<path d="M4 21V5l8-2v18M12 9h8v12M3 21h18"/><path d="M8 8h.01M8 12h.01M8 16h.01M16 13h.01M16 17h.01"/>',
            '<rect x="6" y="6" width="12" height="12" rx="2"/><path d="M9 2v4M15 2v4M9 18v4M15 18v4M2 9h4M2 15h4M18 9h4M18 15h4"/>',
            '<path d="M8 7l-5 5 5 5M16 7l5 5-5 5M13.5 5l-3 14"/>',
            '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="13" width="8" height="8" rx="1.5"/><path d="M13 7h6v4M11 17H5v-4"/>',
        ],
        'promo' => [
            '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M5 12v8h14v-8M12 8v12"/><path d="M12 8C10 4 6 4 6 6.5S10 8 12 8zm0 0c2-4 6-4 6-1.5S14 8 12 8z"/>',
            '<path d="M3 12V4h8l10 10-8 8z"/><path d="M7.5 8.5h.01"/>',
            '<circle cx="12" cy="12" r="9"/><path d="M9 15l6-6M9 9.5h.01M15 14.5h.01"/>',
            '<path d="M3 7h18v3a2 2 0 0 0 0 4v3H3v-3a2 2 0 0 0 0-4z"/><path d="M14 7v10"/>',
            '<path d="M12 2.5l2.4 1.9 3-.3.9 2.9 2.6 1.6-1 2.9 1 2.9-2.6 1.6-.9 2.9-3-.3L12 21.5l-2.4-1.9-3 .3-.9-2.9-2.6-1.6 1-2.9-1-2.9 2.6-1.6.9-2.9 3 .3z"/><path d="M9.5 14.5l5-5"/>',
        ],
        'events' => [
            '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/><path d="M8 6H5a3 3 0 0 0 3 4M16 6h3a3 3 0 0 1-3 4M12 13v4M8 21h8M9 17h6"/>',
            '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M8 14h3v3H8z"/>',
            '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/>',
            '<path d="M5 21V4"/><path d="M5 4h12l-2.5 4L17 12H5"/>',
            '<path d="M4 20l4-11 7 7z"/><path d="M14 4v2M18 8h2M16.5 5.5L18 4M12 8l1-1"/>',
        ],
        'notice' => [
            '<path d="M6 16v-5a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
            '<path d="M3 10v4h4l8 5V5l-8 5z"/><path d="M18 9a4 4 0 0 1 0 6"/>',
            '<circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5h.01"/>',
            '<path d="M6 16v-5a6 6 0 0 1 9-5.2"/><path d="M18 11v5l2 2H4"/><circle cx="18" cy="6" r="2.5"/><path d="M10 20a2 2 0 0 0 4 0"/>',
            '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1M9 10h6M9 14h6M9 18h3"/>',
        ],
        'news' => [
            '<path d="M4 5h13v14H6a2 2 0 0 1-2-2z"/><path d="M17 9h3v8a2 2 0 0 1-2 2"/><path d="M8 9h5M8 13h5"/>',
            '<path d="M4 5a2 2 0 0 1 2-2h12v18H6a2 2 0 0 1-2-2z"/><path d="M8 7h6M8 11h6"/>',
            '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>',
            '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 8h10M7 12h4M7 16h4"/><rect x="13" y="11" width="4" height="5"/>',
            '<path d="M5 11a8 8 0 0 1 8 8M5 5a14 14 0 0 1 14 14"/><path d="M5.5 18.5h.01"/>',
        ],
        'help' => [
            '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.7.3-1 .9-1 1.7M12 17h.01"/>',
            '<path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="3" y="13" width="4" height="6" rx="1.5"/><rect x="17" y="13" width="4" height="6" rx="1.5"/><path d="M19 19a3 3 0 0 1-3 2h-3"/>',
            '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
            '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><path d="M5.6 5.6l3.6 3.6M14.8 14.8l3.6 3.6M18.4 5.6l-3.6 3.6M9.2 14.8l-3.6 3.6"/>',
            '<path d="M21 12a8.5 8.5 0 0 1-12.5 7.5L3 21l1.5-5A8.5 8.5 0 1 1 21 12z"/><path d="M8.5 12h.01M12 12h.01M15.5 12h.01"/>',
        ],
        'guide' => [
            '<path d="M4 5a2 2 0 0 1 2-2h12v18H6a2 2 0 0 1-2-2z"/><path d="M8 7h6M8 11h6"/>',
            '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c3 2 9 2 12 0v-5M22 9v5"/>',
            '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-4 10.5c.7.7 1 1.5 1 2.5h6c0-1 .3-1.8 1-2.5A6 6 0 0 0 12 3z"/>',
            '<circle cx="12" cy="12" r="9"/><path d="M15.5 8.5l-2 5-5 2 2-5z"/>',
            '<path d="M3 6l6-2 6 2 6-2v14l-6 2-6-2-6 2z"/><path d="M9 4v14M15 6v14"/>',
        ],
        'app' => [
            '<rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M11 18h2"/>',
            '<path d="M12 4v11m0 0l-4.5-4.5M12 15l4.5-4.5M5 20h14"/>',
            '<rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M12 7v7m0 0l-3-3m3 3l3-3"/>',
            '<rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M12 8.5l1 2 2.2.3-1.6 1.5.4 2.2-2-1-2 1 .4-2.2-1.6-1.5 2.2-.3z"/>',
            '<path d="M7 18a4.5 4.5 0 0 1-.5-9 6 6 0 0 1 11.5 1.5A3.75 3.75 0 0 1 17.5 18"/><path d="M12 11v9m0 0l-3-3m3 3l3-3"/>',
        ],
        'about' => [
            '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5h.01"/>',
            '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
            '<path d="M5 21V4l7 3 7-3v17"/><path d="M5 12l7 3 7-3"/>',
            '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16a3 3 0 0 1 6 0M14 10h4M14 14h3"/>',
            '<path d="M4 21V8l8-5 8 5v13"/><path d="M9 21v-6h6v6M3 21h18"/>',
        ],
        'community' => [
            '<circle cx="9" cy="8" r="3"/><path d="M3 20a6 6 0 0 1 12 0"/><path d="M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 6"/>',
            '<path d="M4 5h11v8H8l-4 3z"/><path d="M15 9h5v8l-3-2h-6v-2"/>',
            '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
            '<circle cx="12" cy="7" r="3"/><circle cx="5" cy="10" r="2"/><circle cx="19" cy="10" r="2"/><path d="M7 20a5 5 0 0 1 10 0M2 18a3 3 0 0 1 4-2.5M22 18a3 3 0 0 0-4-2.5"/>',
            '<path d="M12 20s-8-4.7-8-10.5A4.5 4.5 0 0 1 12 7a4.5 4.5 0 0 1 8 2.5C20 15.3 12 20 12 20z"/>',
        ],
        'more' => [
            '<path d="M4 6h16M4 12h16M4 18h10"/>',
            '<path d="M12 3l2 6 6 2-6 2-2 6-2-6-6-2 6-2z"/>',
            '<circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/>',
            '<rect x="4" y="4" width="6" height="6" rx="1.5"/><rect x="14" y="4" width="6" height="6" rx="1.5"/><rect x="4" y="14" width="6" height="6" rx="1.5"/><circle cx="17" cy="17" r="3"/>',
            '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>',
        ],
    ];

    /** Page type → topic. Page types not listed fall back to words in the type name, then "more". */
    public const TOPICS = [
        'home' => 'home', 'games' => 'games', 'game_lobby' => 'games', 'slot_types' => 'slots', 'themes' => 'slots',
        'providers' => 'providers', 'promotions' => 'promo', 'bonus_terms' => 'promo', 'events' => 'events',
        'notices' => 'notice', 'blog' => 'news', 'news' => 'news', 'help' => 'help', 'faq' => 'help', 'contact' => 'help',
        'guide' => 'guide', 'academy' => 'guide', 'download' => 'app', 'app' => 'app', 'about' => 'about',
        'brand_story' => 'about', 'company' => 'about', 'security' => 'about', 'fairness' => 'about', 'responsible' => 'about',
        'community' => 'community', 'official_channels' => 'community', 'press' => 'news', 'product' => 'games', 'media' => 'slots',
    ];

    public static function topic(?string $pageType): string
    {
        if ($pageType === null) {
            return 'more';
        }
        if (isset(self::TOPICS[$pageType])) {
            return self::TOPICS[$pageType];
        }
        foreach (['game' => 'games', 'promo' => 'promo', 'bonus' => 'promo', 'event' => 'events', 'news' => 'news', 'blog' => 'news',
            'help' => 'help', 'faq' => 'help', 'guide' => 'guide', 'download' => 'app', 'app' => 'app', 'about' => 'about'] as $word => $topic) {
            if (str_contains($pageType, $word)) {
                return $topic;
            }
        }

        return 'more';
    }

    /** Outlines an icon set may sit in (inner glyph drawn smaller inside). */
    public const FRAMES = [
        'none' => '',
        'circle' => '<circle cx="12" cy="12" r="10.5"/>',
        'square' => '<rect x="1.5" y="1.5" width="21" height="21" rx="6"/>',
        'hexagon' => '<path d="M12 1.5l9.1 5.25v10.5L12 22.5l-9.1-5.25V6.75z"/>',
        'leaf' => '<path d="M12 1.5h7.5a3 3 0 0 1 3 3V12A10.5 10.5 0 0 1 12 22.5 10.5 10.5 0 0 1 1.5 12 10.5 10.5 0 0 1 12 1.5z"/>',
    ];

    /** Line ends of an icon set. */
    public const CAPS = ['round', 'sharp'];

    /** A small extra every icon of a set carries. */
    public const ACCENTS = ['none', 'tint', 'dot', 'halo', 'base'];

    /**
     * The 50 icon sets (5 frames × 2 line ends × 5 accents); within a set each topic still draws one of
     * its shapes, so two sites with the same set rarely show the same icons.
     *
     * @return array<int, array{frame: string, cap: string, accent: string}>
     */
    public static function sets(): array
    {
        $sets = [];
        foreach (array_keys(self::FRAMES) as $frame) {
            foreach (self::CAPS as $cap) {
                foreach (self::ACCENTS as $accent) {
                    $sets[] = ['frame' => $frame, 'cap' => $cap, 'accent' => $accent];
                }
            }
        }

        return $sets;
    }

    /** The icon set of a site (stable per seed). */
    public static function set(string $seed): array
    {
        $sets = self::sets();

        return $sets[hexdec(substr(md5($seed.'|set'), 0, 8)) % count($sets)];
    }

    /** The icon for a page type on one site: the site's seed picks its icon set and which shape each topic gets. */
    public static function svg(?string $pageType, string $seed): string
    {
        $topic = self::topic($pageType);
        $shapes = self::GLYPHS[$topic];
        $glyph = $shapes[hexdec(substr(md5($seed.'|'.$topic), 0, 8)) % count($shapes)];

        return self::dress($glyph, self::set($seed));
    }

    /** A glyph drawn the way its set says: line ends, accent, and the frame around it. */
    public static function dress(string $glyph, array $set): string
    {
        $framed = ($set['frame'] ?? 'none') !== 'none';
        $inner = match ($set['accent'] ?? 'none') {
            'tint' => '<g fill="currentColor" fill-opacity=".2">'.$glyph.'</g>',
            'halo' => '<circle cx="15" cy="15" r="7" fill="currentColor" fill-opacity=".16" stroke="none"/>'.$glyph,
            default => $glyph,
        };
        $out = $framed ? (self::FRAMES[$set['frame']] ?? '').'<g transform="translate(12 12) scale(.66) translate(-12 -12)">'.$inner.'</g>' : $inner;
        $out .= match ($set['accent'] ?? 'none') {
            'dot' => '<circle cx="'.($framed ? '19.6' : '20.5').'" cy="'.($framed ? '4.4' : '3.5').'" r="2" fill="currentColor" stroke="none"/>',
            'base' => $framed ? '' : '<path d="M9 23h6"/>',
            default => '',
        };
        if (($set['accent'] ?? null) === 'base' && $framed) {
            $out = '<g fill="currentColor" fill-opacity=".12">'.$out.'</g>';
        }

        return ($set['cap'] ?? 'round') === 'sharp' ? '<g stroke-linecap="square" stroke-linejoin="miter">'.$out.'</g>' : $out;
    }
}
