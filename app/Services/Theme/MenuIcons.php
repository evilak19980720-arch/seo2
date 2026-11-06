<?php

namespace App\Services\Theme;

/**
 * The phone header's menu button: 50 open icons (line patterns, dots,
 * grids, sliders, each bare, in a circle or in a rounded square) and the
 * matching close icon. Each site draws one, so the button differs between
 * sites. Inner SVG of a 24×24 view box, painted with the button's colour.
 */
class MenuIcons
{
    /** Open-menu patterns. Dots are filled circles; everything else is a line. */
    public const PATTERNS = [
        'lines' => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'lines-short' => '<path d="M4 7h16M4 12h16M4 17h11"/>',
        'stairs-right' => '<path d="M4 7h16M8 12h12M12 17h8"/>',
        'middle-short' => '<path d="M4 7h16M7 12h10M4 17h16"/>',
        'two' => '<path d="M4 9h16M4 15h16"/>',
        'two-uneven' => '<path d="M4 9h16M10 15h10"/>',
        'stairs-down' => '<path d="M4 7h16M4 12h12M4 17h8"/>',
        'stairs-up' => '<path d="M4 7h8M4 12h12M4 17h16"/>',
        'list' => '<path d="M4 7h.01M4 12h.01M4 17h.01M8 7h12M8 12h12M8 17h12"/>',
        'dots-grid' => '<g fill="currentColor" stroke="none"><circle cx="6" cy="6" r="1.7"/><circle cx="12" cy="6" r="1.7"/><circle cx="18" cy="6" r="1.7"/><circle cx="6" cy="12" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="18" cy="12" r="1.7"/><circle cx="6" cy="18" r="1.7"/><circle cx="12" cy="18" r="1.7"/><circle cx="18" cy="18" r="1.7"/></g>',
        'tiles' => '<rect x="4" y="4" width="6.5" height="6.5" rx="1.6"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1.6"/><rect x="4" y="13.5" width="6.5" height="6.5" rx="1.6"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1.6"/>',
        'kebab' => '<g fill="currentColor" stroke="none"><circle cx="12" cy="5.5" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="12" cy="18.5" r="2"/></g>',
        'meatballs' => '<g fill="currentColor" stroke="none"><circle cx="5.5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="18.5" cy="12" r="2"/></g>',
        'shifted' => '<path d="M4 7h12M8 12h12M4 17h12"/>',
        'compact' => '<path d="M7 8.5h10M7 12h10M7 15.5h10"/>',
        'sliders' => '<path d="M4 8h16M4 16h16"/><circle cx="9" cy="8" r="2.2" fill="currentColor"/><circle cx="15" cy="16" r="2.2" fill="currentColor"/>',
        'dots-four' => '<g fill="currentColor" stroke="none"><circle cx="8" cy="8" r="2.2"/><circle cx="16" cy="8" r="2.2"/><circle cx="8" cy="16" r="2.2"/><circle cx="16" cy="16" r="2.2"/></g>',
    ];

    /** Outlines the pattern may sit in (the pattern is drawn smaller inside). */
    public const FRAMES = [
        'bare' => '',
        'circle' => '<circle cx="12" cy="12" r="10.5"/>',
        'square' => '<rect x="1.5" y="1.5" width="21" height="21" rx="6"/>',
    ];

    /** Close icons, one per frame so the button keeps its outline when the menu is open. */
    public const CLOSE = '<path d="M6 6l12 12M18 6L6 18"/>';

    /** @return array<int, array{pattern: string, frame: string}> the 50 menu buttons */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::FRAMES) as $frame) {
            foreach (array_keys(self::PATTERNS) as $pattern) {
                $out[] = ['pattern' => $pattern, 'frame' => $frame];
            }
        }

        return array_slice($out, 0, 50);
    }

    /** @return array{open: string, close: string, key: string} the menu button of a site (stable per seed) */
    public static function pick(string $seed): array
    {
        $all = self::all();
        $icon = $all[hexdec(substr(md5($seed.'|menu'), 0, 8)) % count($all)];

        return [
            'open' => self::draw(self::PATTERNS[$icon['pattern']], $icon['frame']),
            'close' => self::draw(self::CLOSE, $icon['frame']),
            'key' => $icon['frame'].'-'.$icon['pattern'],
        ];
    }

    protected static function draw(string $glyph, string $frame): string
    {
        return $frame === 'bare' ? $glyph : self::FRAMES[$frame].'<g transform="translate(12 12) scale(.58) translate(-12 -12)">'.$glyph.'</g>';
    }
}
