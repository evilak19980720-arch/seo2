<?php

namespace App\Support;

class ImageDecoder
{
    public static function decode(string $binary): ?\GdImage
    {
        if ($binary === '') {
            return null;
        }

        $image = @imagecreatefromstring($binary);
        if ($image instanceof \GdImage) {
            return $image;
        }

        // Some GD builds lack libavif. Only send AVIF input to the optional decoder.
        $info = @getimagesizefromstring($binary);
        if (($info['mime'] ?? null) !== 'image/avif' || ! class_exists(\Imagick::class)) {
            return null;
        }

        $decoder = new \Imagick;
        try {
            if (! \Imagick::queryFormats('AVIF')) {
                return null;
            }
            $decoder->readImageBlob($binary);
            $decoder->setIteratorIndex(0);
            $decoder->setImageFormat('png');
            $image = @imagecreatefromstring($decoder->getImageBlob());

            return $image instanceof \GdImage ? $image : null;
        } catch (\ImagickException) {
            // Missing codecs, corrupt files or ImageMagick policy restrictions.
            return null;
        } finally {
            $decoder->clear();
        }
    }
}
