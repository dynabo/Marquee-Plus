<?php

declare(strict_types=1);

namespace App\Settings;

use Psr\Http\Message\UploadedFileInterface;

final class LogoUpload
{
    private const LIMIT = 2097152;
    private const SIZE = 192;

    /** Store only a small, re-encoded PNG. Never serve the original upload. */
    public static function encode(UploadedFileInterface $file): ?string
    {
        if ($file->getError() !== UPLOAD_ERR_OK || $file->getSize() > self::LIMIT) {
            return null;
        }
        $bytes = $file->getStream()->read(self::LIMIT + 1);
        $size = @getimagesizefromstring($bytes);
        if (strlen($bytes) > self::LIMIT || !$size || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
            || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > 2048) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            return null;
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
            return imagepng($out) ? base64_encode((string) ob_get_contents()) : null;
        } finally {
            ob_end_clean();
        }
    }
}
