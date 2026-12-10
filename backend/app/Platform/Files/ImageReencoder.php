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

    /** JPEG and WebP quality. */
    private const int QUALITY = 85;

    /** EXIF orientation => [flip horizontally first, then the counter-clockwise angle imagerotate() turns by]. */
    private const array ORIENTATIONS = [
        2 => [true, 0], 3 => [false, 180], 4 => [true, 180],
        5 => [true, 90], 6 => [false, 270], 7 => [true, 270], 8 => [false, 90],
    ];

    /** Memory kept free beyond the bitmaps: the request's own working set while it encodes. */
    public const int HEADROOM_BYTES = 32 * 1024 * 1024;

    /** GD holds a truecolor pixel in 4 bytes; a turned photo briefly holds a rotated copy as well, and the encoder a little more. */
    private const float BYTES_PER_PIXEL = 4 * 2.5;

    /** @param  int|null  $memoryLimitBytes  the memory limit to plan for (-1: none); null reads php.ini's memory_limit */
    public function __construct(private ?int $memoryLimitBytes = null) {}

    /** Whether it re-encodes (and the upload field previews) this type. */
    public static function handles(string $mime): bool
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
        $encoder = self::encoderFor($mime);

        return $this->encode($this->decode($bytes, $encoder), $encoder);
    }

    /**
     * The image in the same format, at most $maxWidth pixels wide, its height in proportion; never made larger. Always
     * decoded and encoded again, even when it is already narrow enough, so only pixels come out (a website photo's
     * public copies, PublicImages). The same pixel guard as reencode().
     *
     * @throws UploadRefused when the bytes are not an image GD can read, or decode into more than files.max_image_pixels
     */
    public function resize(string $bytes, string $mime, int $maxWidth): string
    {
        if ($maxWidth < 1) {
            throw new LogicException("An image cannot be resized to [{$maxWidth}] pixels wide.");
        }
        $encoder = self::encoderFor($mime);
        $image = $this->decode($bytes, $encoder);

        $width = imagesx($image);
        if ($width > $maxWidth) {
            $height = max(1, (int) round(imagesy($image) * $maxWidth / $width));
            $resized = imagecreatetruecolor($maxWidth, $height);
            if (! $resized instanceof GdImage) {
                throw new UploadRefused('files.image_too_large');
            }
            if ($encoder !== 'jpeg') {
                // A transparent canvas, so PNG and WebP keep their transparency.
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagefill($resized, 0, 0, (int) imagecolorallocatealpha($resized, 0, 0, 0, 127));
            }
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $maxWidth, $height, $width, imagesy($image));
            unset($image);
            $image = $resized;
        }

        return $this->encode($image, $encoder);
    }

    /** @return 'jpeg'|'png'|'webp' */
    private static function encoderFor(string $mime): string
    {
        return self::ENCODERS[$mime] ?? throw new LogicException("ImageReencoder does not encode [{$mime}].");
    }

    /**
     * The decoded bitmap, upright (a JPEG) or with its transparency kept (PNG, WebP).
     *
     * @param  'jpeg'|'png'|'webp'  $encoder
     *
     * @throws UploadRefused
     */
    private function decode(string $bytes, string $encoder): GdImage
    {
        // The size from the header, before decoding: a small file can describe a bitmap too large to hold in memory.
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new UploadRefused('files.unreadable');
        }
        if ($this->maxPixels() < $size[0] * $size[1]) {
            throw new UploadRefused('files.image_too_large');
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw new UploadRefused('files.unreadable');
        }

        if ($encoder === 'jpeg') {
            return $this->upright($image, $bytes);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * @param  'jpeg'|'png'|'webp'  $encoder
     *
     * @throws UploadRefused
     */
    private function encode(GdImage $image, string $encoder): string
    {
        ob_start();
        $written = match ($encoder) {
            'jpeg' => imagejpeg($image, null, self::QUALITY),
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, self::QUALITY),
        };
        $encoded = (string) ob_get_clean();
        unset($image); // the bitmap is freed now, not when the request ends

        if (! $written || $encoded === '') {
            throw new UploadRefused('files.unreadable');
        }

        return $encoded;
    }

    /**
     * The most pixels an image may decode into: files.max_image_pixels, or less when the memory limit leaves room for
     * fewer (what is free after current usage and HEADROOM_BYTES, at BYTES_PER_PIXEL), so a large photo is refused
     * as too large instead of exhausting memory. Upload workers want memory_limit of 256M or more (config/files.php).
     */
    public function maxPixels(): int
    {
        $configured = config()->integer('files.max_image_pixels');
        $limit = $this->memoryLimitBytes ?? self::bytesOf((string) ini_get('memory_limit'));

        if ($limit < 0) {
            return $configured;
        }

        $free = $limit - memory_get_usage() - self::HEADROOM_BYTES;

        return max(0, min($configured, (int) floor($free / self::BYTES_PER_PIXEL)));
    }

    /** A php.ini size (`-1`, `134217728`, `512K`, `256M`, `1G`) in bytes; -1 is no limit. */
    public static function bytesOf(string $ini): int
    {
        $ini = trim($ini);
        $number = (int) $ini;

        if ($number < 0) {
            return -1;
        }

        return match (strtolower(substr($ini, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** The JPEG turned the way its EXIF orientation says (1, or none, is already upright; mirrored ones are flipped too). */
    private function upright(GdImage $image, string $bytes): GdImage
    {
        // From a memory stream, not a data: URL, which needs allow_url_fopen. ext-exif is required (composer.json).
        $stream = fopen('php://memory', 'r+');
        $exif = false;
        if ($stream !== false) {
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
            fclose($stream);
        }
        $orientation = is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
        [$flip, $angle] = self::ORIENTATIONS[$orientation] ?? [false, 0];

        if ($flip) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }
}
