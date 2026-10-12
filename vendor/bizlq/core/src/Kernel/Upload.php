<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Accepts one uploaded image: sniffed type, size cap, random name, re-encoded.
final class Upload
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** @return array{0:?string,1:string} stored file name, or null and the reason */
    public static function image(array $file, string $dir, int $maxBytes = 2_000_000, int $maxSide = 1600): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return [null, 'The upload did not arrive. Try again.'];
        $tmp = (string)($file['tmp_name'] ?? '');
        if (!is_file($tmp) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp))) return [null, 'The upload did not arrive. Try again.'];
        $size = filesize($tmp);
        if ($size === false || $size > $maxBytes) return [null, 'The image is too large (limit ' . round($maxBytes / 1_000_000, 1) . ' MB).'];
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $info = @getimagesize($tmp);
        if (!isset(self::TYPES[$mime]) || $info === false) return [null, 'Only JPG, PNG or WebP images are accepted.'];
        // Decoding costs width x height x 4 bytes; refuse giant canvases first.
        if ((int)$info[0] * (int)$info[1] > 25_000_000) return [null, 'The image is too large (over 25 megapixels).'];
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) return [null, 'The image could not be stored.'];
        $name = bin2hex(random_bytes(12)) . '.' . self::TYPES[$mime];
        $dest = rtrim($dir, '/\\') . '/' . $name;
        if (!self::reencode($tmp, $mime, $dest, $maxSide)) return [null, 'The image could not be read.'];
        return [$name, ''];
    }

    // Re-encoding drops anything hidden inside the file.
    private static function reencode(string $src, string $mime, string $dest, int $maxSide): bool
    {
        if (!function_exists('imagecreatefromstring')) return false;
        $img = @imagecreatefromstring((string)file_get_contents($src));
        if ($img === false) return false;
        [$w, $h] = [imagesx($img), imagesy($img)];
        $scale = min(1, $maxSide / max($w, $h));
        if ($scale < 1) {
            $out = imagescale($img, (int)round($w * $scale), (int)round($h * $scale));
            imagedestroy($img);
            if ($out === false) return false;
            $img = $out;
        }
        $ok = match ($mime) {
            'image/png' => (imagesavealpha($img, true) && imagepng($img, $dest, 6)),
            'image/webp' => imagewebp($img, $dest, 85),
            default => imagejpeg($img, $dest, 85),
        };
        imagedestroy($img);
        return $ok;
    }
}
