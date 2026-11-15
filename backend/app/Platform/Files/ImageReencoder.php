<?php

declare(strict_types=1);

namespace App\Platform\Files;

use GdImage;
use LogicException;

/**
 * Decodes an uploaded image and encodes it again with GD, in the same format, so only the pixels are kept: EXIF
 * (a phone photo's location among it), comments and anything appended after the image are dropped. A JPEG's EXIF
 * orientation is applied first, so a phone photo is not stored on its side. PNG and WebP keep their transparency.
 */
final class ImageReencoder
{
    /** The formats it encodes: MIME => GD encoder. */
    private const array ENCODERS = ['image/jpeg' => 'jpeg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const int JPEG_QUALITY = 85;

    private const int WEBP_QUALITY = 85;

    public function handles(string $mime): bool
    {
        return isset(self::ENCODERS[$mime]);
    }

    /**
     * The image's bytes, re-encoded.
     *
     * @throws UploadRefused when the bytes are not an image GD can read, or decode into more than files.max_image_pixels
     */
    public function reencode(string $bytes, string $mime): string
    {
        $encoder = self::ENCODERS[$mime] ?? throw new LogicException("ImageReencoder does not encode [{$mime}].");

        // The size from the header, before decoding: a small file can describe a bitmap too large to hold in memory.
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new UploadRefused('files.unreadable');
        }
        if (config()->integer('files.max_image_pixels') < $size[0] * $size[1]) {
            throw new UploadRefused('files.image_too_large');
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new UploadRefused('files.unreadable');
        }

        if ($encoder === 'jpeg') {
            $image = $this->upright($image, $bytes);
        } else {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        ob_start();
        $written = match ($encoder) {
            'jpeg' => imagejpeg($image, null, self::JPEG_QUALITY),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, self::WEBP_QUALITY),
        };
        $encoded = (string) ob_get_clean();

        if (! $written || $encoded === '') {
            throw new UploadRefused('files.unreadable');
        }

        return $encoded;
    }

    /** The JPEG turned the way its EXIF orientation says (1, or none, is already upright; mirrored ones are flipped too). */
    private function upright(GdImage $image, string $bytes): GdImage
    {
        $exif = function_exists('exif_read_data')
            ? @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes))
            : false;
        $orientation = is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }
}
