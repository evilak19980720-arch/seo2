<?php

namespace App\Services\Render;

use App\Models\Site;
use App\Support\Media;
use App\Support\Settings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copies brand images into a site's static output as WebP (+ AVIF when GD
 * supports it), resized to a max width, and reports real dimensions so
 * templates can write width/height and avoid layout shift. Pages load them
 * from the site's own domain; only with the "media_via_oss" setting on are
 * they uploaded to object storage and loaded from the OSS / CDN URL (and
 * served from the site again when the bucket cannot be read publicly).
 */
class MediaPublisher
{
    /** @var array<string, array|null> */
    protected array $cache = [];

    /** Whether uploaded files are publicly readable; checked once per build. */
    protected ?bool $remoteOk = null;

    /** @var array<string, string>|null local file name => public URL */
    protected ?array $manifest = null;

    /** @var array<string, true> file names (without extension) the pages of this build use */
    protected array $used = [];

    public function __construct(protected string $siteDir, protected ?string $host = null) {}

    /** @return array<string, true> */
    public function used(): array
    {
        return $this->used;
    }

    /** Absolute URL of a published image (local paths get the site's base URL). */
    public static function absolute(Site $site, string $src): string
    {
        return preg_match('#^https?://#i', $src) ? $src : $site->baseUrl().$src;
    }

    /**
     * @return array{src: string, avif: ?string, width: int, height: int}|null
     */
    public function publish(?string $source, int $maxWidth = 1600): ?array
    {
        if (! $source) {
            return null;
        }
        $key = $source.'@'.$maxWidth;
        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $local = $this->convert($source, $maxWidth);

        return $this->cache[$key] = $local ? $this->remote($local) : null;
    }

    /** Swap local /media/ paths for object-storage URLs when possible. */
    protected function remote(array $image): array
    {
        // By default pictures are served from the site's own domain (/media/ on the site, cached by
        // Cloudflare): one shared object-storage host on every site of the network would tie them together.
        if ($this->host === null || $this->remoteOk === false || ! Media::configured() || ! Settings::get('media_via_oss', false)) {
            return $image;
        }
        $urls = [];
        foreach (['src', 'avif'] as $field) {
            if ($image[$field] === null) {
                continue;
            }
            $url = $this->upload(basename($image[$field]));
            if ($url === null) {
                return $image;
            }
            $urls[$field] = $url;
        }

        return $urls + $image;
    }

    protected function upload(string $file): ?string
    {
        $this->manifest ??= is_file($m = "{$this->siteDir}/media/.oss.json") ? (json_decode((string) file_get_contents($m), true) ?: []) : [];
        $key = 'sites/'.$this->host.'/media/'.$file;
        if (isset($this->manifest[$file]) && $this->remoteOk !== null) {
            return $this->manifest[$file];
        }
        try {
            $disk = Storage::disk(Media::DISK);
            $url = $this->manifest[$file] ?? null;
            if ($url === null) {
                $ok = $disk->put($key, (string) file_get_contents("{$this->siteDir}/media/{$file}"), [
                    'visibility' => 'public',
                    'mimetype' => str_ends_with($file, '.avif') ? 'image/avif' : 'image/webp',
                    'CacheControl' => 'public, max-age=31536000, immutable',
                ]);
                $url = $ok ? $disk->url($key) : null;
            }
            // The first file of a build proves the bucket serves files publicly.
            $this->remoteOk ??= $url !== null && Http::timeout(10)->head($url)->successful();
        } catch (Throwable) {
            $this->remoteOk = false;
        }
        if (! $this->remoteOk || $url === null) {
            $this->remoteOk = false;

            return null;
        }
        $this->manifest[$file] = $url;
        file_put_contents("{$this->siteDir}/media/.oss.json", json_encode($this->manifest, JSON_UNESCAPED_SLASHES));

        return $url;
    }

    /** An AVIF file that holds a picture; an empty or broken one is deleted. */
    protected static function validAvif(string $path): bool
    {
        clearstatcache(true, $path);
        if (! is_file($path)) {
            return false;
        }
        $head = (string) @file_get_contents($path, false, null, 0, 32);
        if (filesize($path) > 100 && str_contains($head, 'ftyp')) {
            return true;
        }
        @unlink($path);

        return false;
    }

    protected function convert(string $source, int $maxWidth): ?array
    {
        // Named per site: the same picture on two sites never has the same file name.
        $name = substr(md5(($this->host ?? '').'|'.$source), 0, 16).'-'.$maxWidth;
        $this->used[$name] = true;
        $webpPath = "{$this->siteDir}/media/{$name}.webp";
        $avifPath = "{$this->siteDir}/media/{$name}.avif";

        if (is_file($webpPath) && ($size = @getimagesize($webpPath))) {
            return ['src' => "/media/{$name}.webp", 'avif' => self::validAvif($avifPath) ? "/media/{$name}.avif" : null, 'width' => $size[0], 'height' => $size[1]];
        }

        $binary = $this->read($source);
        if ($binary === null || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = \App\Support\ImageDecoder::decode($binary);
        if (! $image) {
            return null;
        }

        $w = imagesx($image);
        $h = imagesy($image);
        if ($w > $maxWidth) {
            $scaled = imagescale($image, $maxWidth, (int) round($h * $maxWidth / $w), IMG_BICUBIC);
            imagedestroy($image);
            $image = $scaled;
            [$w, $h] = [imagesx($image), imagesy($image)];
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, true);
        imagesavealpha($image, true);

        @mkdir(dirname($webpPath), 0775, true);
        imagewebp($image, $webpPath, 80);
        $avif = null;
        if (function_exists('imageavif') && (imagetypes() & IMG_AVIF)) {
            try {
                // Some GD builds report AVIF support but write an empty file: a browser then picks the
                // empty AVIF over the WebP and shows nothing, so only a real picture is offered.
                if (@imageavif($image, $avifPath, 55, 6) && self::validAvif($avifPath)) {
                    $avif = "/media/{$name}.avif";
                }
            } catch (Throwable) {
                $avif = null;
            }
        }
        imagedestroy($image);

        return ['src' => "/media/{$name}.webp", 'avif' => $avif, 'width' => $w, 'height' => $h];
    }

    protected function read(string $source): ?string
    {
        try {
            if (preg_match('#^https?://#i', $source)) {
                $response = Http::timeout(20)->get($source);

                return $response->successful() ? $response->body() : null;
            }
            if (is_file($source)) {
                return file_get_contents($source);
            }

            return Media::get($source);
        } catch (Throwable) {
            return null;
        }
    }
}
