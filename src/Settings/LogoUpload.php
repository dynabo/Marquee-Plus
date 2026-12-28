<?php

declare(strict_types=1);

namespace App\Settings;

use DomainException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

final class LogoUpload
{
    private const LIMIT = 2097152;
    private const SIZE = 192;
    private const TOO_LARGE = 'Choose a logo file no larger than 2 MB.';
    private const INVALID = 'Choose a valid PNG, JPEG or WebP logo.';
    private const FAILED = 'The logo upload failed. Select the file again and retry.';

    /**
     * Store only a small, re-encoded PNG. Never serve the original upload.
     *
     * @throws DomainException with a translatable validation message
     */
    public static function encode(UploadedFileInterface $file): string
    {
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new DomainException('The upload exceeds the server limit. Try a smaller logo.');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new DomainException(self::FAILED);
        }
        if ($file->getSize() > self::LIMIT) {
            throw new DomainException(self::TOO_LARGE);
        }
        try {
            $bytes = $file->getStream()->read(self::LIMIT + 1);
        } catch (RuntimeException $e) {
            throw new DomainException(self::FAILED, previous: $e);
        }
        if (strlen($bytes) > self::LIMIT) {
            throw new DomainException(self::TOO_LARGE);
        }
        $size = @getimagesizefromstring($bytes);
        if (!$size || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
            || min($size[0], $size[1]) < 1) {
            throw new DomainException(self::INVALID);
        }
        if (max($size[0], $size[1]) > 2048) {
            throw new DomainException('Resize the logo to at most 2048 × 2048 pixels.');
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            throw new DomainException(self::INVALID);
        }
        $scale = self::SIZE / max($size[0], $size[1]);
        $w = max(1, (int) round($size[0] * $scale));
        $h = max(1, (int) round($size[1] * $scale));
        $out = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, (int) imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $source, intdiv(self::SIZE - $w, 2), intdiv(self::SIZE - $h, 2), 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        try {
            if (!imagepng($out)) {
                throw new DomainException(self::FAILED);
            }

            return base64_encode((string) ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }
}
