<?php
declare(strict_types=1);

namespace Ims\Modules\Settings;

use Bizlq\Core\Database;
use RuntimeException;

// A business's logo, brand colour and the BIZLQ mark.
final class Branding
{
    public const LOGO_MAX = 512;

    /** @return array{logo:?string,color:?string,powered:bool,enterprise:bool} */
    public static function for(int $tid): array
    {
        $rows = Database::fetchAll("SELECT `key`, `value` FROM tenant_settings WHERE tenant_id = ? AND `key` IN ('brand.logo','brand.color','brand.powered_by')", [$tid]);
        $v = [];
        foreach ($rows as $r) $v[$r['key']] = json_decode((string)$r['value'], true);
        $enterprise = Database::fetchValue('SELECT tier FROM tenants WHERE id = ?', [$tid]) === 'enterprise';
        $color = is_string($v['brand.color'] ?? null) && self::validColor($v['brand.color']) ? strtoupper($v['brand.color']) : null;
        $logo = is_string($v['brand.logo'] ?? null) && preg_match('#^uploads/logos/[a-z0-9_]+\.png$#', $v['brand.logo']) ? $v['brand.logo'] : null;
        return ['logo' => $logo, 'color' => $color, 'powered' => !$enterprise || ($v['brand.powered_by'] ?? true) !== false, 'enterprise' => $enterprise];
    }

    public static function validColor(string $c): bool
    {
        return (bool)preg_match('/^#[0-9a-fA-F]{6}$/', $c);
    }

    // CSS variables that recolour a page to the brand.
    public static function css(?string $color): string
    {
        if (!$color || !self::validColor($color)) return '';
        $rgb = self::rgb($color);
        $strong = $rgb;
        for ($i = 0; $i < 60 && self::contrast($strong, [255, 255, 255]) < 4.5; $i++) $strong = self::rgb(self::hex(self::mix($strong, [0, 0, 0], 0.08)));
        $on = self::contrast($rgb, [255, 255, 255]) >= 4.5 || self::contrast($rgb, [255, 255, 255]) >= self::contrast($rgb, [17, 17, 17]) ? '#FFFFFF' : '#111111';
        return ':root{--primary:' . $color . ';--primary-strong:' . self::hex($strong) . ';--primary-soft:' . self::hex(self::mix($rgb, [255, 255, 255], 0.9))
            . ';--primary-border:' . self::hex(self::mix($rgb, [255, 255, 255], 0.72)) . ';--on-primary:' . $on . ';--ring:' . $color . '}';
    }

    // Re-encode as a square-fitted PNG; drops metadata and tricks.
    public static function saveLogo(int $tid, array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException('Choose an image to upload.');
        if ($file['size'] > MAX_UPLOAD_SIZE) throw new RuntimeException('The logo must be 2 MB or smaller.');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $dim = @getimagesize($file['tmp_name']);
        if (!$dim || $dim[0] < 16 || $dim[1] < 16 || $dim[0] > 6000 || $dim[1] > 6000) throw new RuntimeException('The logo must be a PNG, JPG or WebP between 16 and 6000 pixels wide and high.');
        $src = match ($mime) {
            'image/png' => @imagecreatefrompng($file['tmp_name']),
            'image/jpeg' => @imagecreatefromjpeg($file['tmp_name']),
            'image/webp' => @imagecreatefromwebp($file['tmp_name']),
            default => false,
        };
        if (!$src) throw new RuntimeException('Use a PNG, JPG or WebP image.');
        [$w, $h] = [imagesx($src), imagesy($src)];
        if ($w < 16 || $h < 16 || $w > 6000 || $h > 6000) throw new RuntimeException('The logo must be between 16 and 6000 pixels wide and high.');
        $scale = min(1, self::LOGO_MAX / max($w, $h));
        [$nw, $nh] = [max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale))];
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $dir = UPLOAD_PATH . '/logos';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $name = 'logo_' . $tid . '_' . bin2hex(random_bytes(6)) . '.png';
        if (!imagepng($out, $dir . '/' . $name, 9)) throw new RuntimeException('The logo could not be saved. Try again.');
        $old = self::for($tid)['logo'];
        self::put($tid, 'brand.logo', 'uploads/logos/' . $name);
        if ($old) @unlink(PUBLIC_PATH . '/' . $old);
        return 'uploads/logos/' . $name;
    }

    public static function removeLogo(int $tid): void
    {
        $old = self::for($tid)['logo'];
        Database::query("DELETE FROM tenant_settings WHERE tenant_id = ? AND `key` = 'brand.logo'", [$tid]);
        if ($old) @unlink(PUBLIC_PATH . '/' . $old);
    }

    public static function put(int $tid, string $key, mixed $value, ?int $userId = null): void
    {
        Database::query('INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_by, updated_at) VALUES (?,?,?,?,NOW())
                         ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
            [$tid, $key, json_encode($value, JSON_UNESCAPED_SLASHES), $userId]);
    }

    /** @return array{0:int,1:int,2:int} */
    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    private static function hex(array $c): string
    {
        return sprintf('#%02X%02X%02X', ...array_map(fn($v) => max(0, min(255, (int)round($v))), $c));
    }

    private static function mix(array $a, array $b, float $t): array
    {
        return [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t];
    }

    private static function lum(array $c): float
    {
        $f = fn($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
    }

    private static function contrast(array $a, array $b): float
    {
        [$x, $y] = [self::lum($a), self::lum($b)];
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
