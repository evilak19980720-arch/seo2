<?php

namespace App\Services\Integrations;

use App\Support\Chromium;

/** Headless Chromium screenshots of a reference site (desktop + mobile). */
class Screenshot
{
    /** @var array<int, string> why captures failed */
    public array $errors = [];

    /** @return array<int, string> data URIs (PNG) */
    public function capture(string $url): array
    {
        $this->errors = [];
        if (! Chromium::bin() || ! preg_match('#^https?://#i', $url)) {
            return [];
        }
        $shots = [];
        foreach (['desktop' => ['1366,2400', '1366,900'], 'mobile' => ['412,1800', '412,900']] as $viewport => $sizes) {
            $failures = [];
            foreach ($sizes as $attempt => $size) {
                $file = sys_get_temp_dir().'/shot-'.bin2hex(random_bytes(6)).'.png';
                try {
                    $args = ['--window-size='.$size, '--timeout=15000', '--screenshot='.$file, $url];
                    if ($attempt === 0) {
                        array_unshift($args, '--virtual-time-budget=10000');
                    }
                    Chromium::run($args, 25, fn () => self::validPng($file));
                    if (self::validPng($file)) {
                        $shots[] = 'data:image/png;base64,'.base64_encode(file_get_contents($file));
                        continue 2;
                    }
                    $failures[] = Chromium::$lastError ?: '没有生成完整 PNG';
                } finally {
                    @unlink($file);
                }
            }
            $this->errors[] = $viewport.'：'.implode('；', array_unique($failures));
        }

        return $shots;
    }

    private static function validPng(string $file): bool
    {
        clearstatcache(true, $file);
        if (! is_file($file) || filesize($file) < 33) {
            return false;
        }
        $data = file_get_contents($file);

        // Wait for the PNG end chunk, not merely a non-empty file being written.
        return str_starts_with($data, "\x89PNG\r\n\x1a\n")
            && str_ends_with($data, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")
            && (@getimagesizefromstring($data)[2] ?? null) === IMAGETYPE_PNG;
    }
}
