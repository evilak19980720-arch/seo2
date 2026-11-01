<?php

// Random palettes repaired like DesignConfigValidator does, with the site's contrast tokens, for footer-audit.cjs.
// Usage: php palettes.php <count> <seed>
function env($key, $default = null) { return $default; }
require __DIR__.'/../../app/Services/Theme/Color.php';
require __DIR__.'/../../app/Services/Render/SiteRenderer.php';
use App\Services\Theme\Color; use App\Services\Render\SiteRenderer;
mt_srand((int)($argv[2] ?? 1));
$hex = fn () => sprintf('#%06x', mt_rand(0, 0xffffff));
$out = [];
for ($n = 0; $n < (int)($argv[1] ?? 300); $n++) {
  $sec = $n < 64 ? sprintf('#%02x%02x%02x', $n*4, $n*4, $n*4) : $hex();
  $bg = [$hex(), '#ffffff', '#0b0b0f'][mt_rand(0, 2)];
  $c = ['primary' => $hex(), 'secondary' => $sec, 'accent' => $hex(), 'background' => $bg, 'surface' => mt_rand(0,1) ? Color::mix($bg, $hex(), 0.15) : $bg, 'text' => $hex(), 'muted' => $hex()];
  // DesignConfigValidator's repairs
  foreach (['text', 'muted'] as $fg) $c[$fg] = Color::ensureContrast($c[$fg], $c['background'], 4.5);
  if (Color::contrast($c['text'], $c['surface']) < 4.5) { $c['surface'] = Color::mix($c['background'], $c['text'], 0.04); if (Color::contrast($c['text'], $c['surface']) < 4.5) $c['surface'] = $c['background']; }
  $c['on_primary'] = Color::readableOn($c['primary']);
  if (Color::contrast($c['on_primary'], $c['primary']) < 4.5) $c['primary'] = Color::ensureContrast($c['primary'], $c['on_primary'], 4.5);
  $c['on_secondary'] = Color::readableOn($c['secondary']);
  $c['link'] = Color::ensureContrast($c['primary'], $c['background'], 4.5);
  $root = "--c-primary:{$c['primary']};--c-on-primary:{$c['on_primary']};--c-secondary:{$c['secondary']};--c-on-secondary:{$c['on_secondary']};--c-accent:{$c['accent']};--c-on-accent:".Color::readableOn($c['accent']).";--c-bg:{$c['background']};--c-surface:{$c['surface']};--c-text:{$c['text']};--c-muted:{$c['muted']};--c-link:{$c['link']};";
  if (method_exists(SiteRenderer::class, 'contrastTokens')) $root .= SiteRenderer::contrastTokens($c);
  $out[] = ['sec' => $sec, 'pri' => $c['primary'], 'acc' => $c['accent'], 'root' => ":root{{$root}--radius:8px;--r-btn:8px;--r-box:8px;--space:1;--shadow:none;--f-heading:sans-serif;--f-body:sans-serif}"];
}
$frames = [];
foreach ((include __DIR__.'/../../config/theme.php')['frames'] as $name => $frame) {
  if (isset($frame['footer'])) $frames[$name] = $frame['footer'];
}
echo json_encode(['frames' => $frames, 'palettes' => $out]);
