<?php

namespace App\Support;

use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Responsive copies of an uploaded image, written next to the original (which is never touched):
 * WebP always, AVIF when this PHP build's GD can encode it. Uses GD only, no extra package.
 */
class ImageVariants
{
    public const WIDTHS = [400, 800, 1600];

    /**
     * @return array{width:int,height:int,webp:array<string,string>,avif:array<string,string>}|null
     *                                                                                              paths are relative to the disk; null when the file is not a readable raster image
     */
    public static function generate(string $path, string $disk = 'public'): ?array
    {
        $fs = Storage::disk($disk);
        if (! $fs->exists($path)) {
            return null;
        }
        $abs = $fs->path($path);
        $info = @getimagesize($abs);
        if (! $info) {
            return null;
        }

        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($abs),
            IMAGETYPE_PNG => @imagecreatefrompng($abs),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($abs) : false,
            default => false,
        };
        if (! $src instanceof GdImage) {
            return null;
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $src = self::applyExifOrientation($src, $abs);
        }

        $width = imagesx($src);
        $height = imagesy($src);
        $targets = array_values(array_filter(self::WIDTHS, fn (int $w) => $w < $width));
        $largest = min($width, max(self::WIDTHS));
        if (! in_array($largest, $targets, true)) {
            $targets[] = $largest;
        }

        $dir = trim(pathinfo($path, PATHINFO_DIRNAME), './').'/variants';
        $name = pathinfo($path, PATHINFO_FILENAME);
        $fs->makeDirectory($dir);

        $out = ['width' => $width, 'height' => $height, 'webp' => [], 'avif' => []];
        foreach ($targets as $w) {
            $h = (int) round($height * $w / $width);
            $dst = imagecreatetruecolor($w, $h);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $width, $height);

            $webp = "{$dir}/{$name}-{$w}.webp";
            if (function_exists('imagewebp') && @imagewebp($dst, $fs->path($webp), 78)) {
                $out['webp'][(string) $w] = $webp;
            }
            $avif = "{$dir}/{$name}-{$w}.avif";
            if (function_exists('imageavif') && @imageavif($dst, $fs->path($avif), 52, 6) && filesize($fs->path($avif)) > 0) {
                $out['avif'][(string) $w] = $avif;
            }
            imagedestroy($dst);
        }
        imagedestroy($src);

        return $out['webp'] === [] && $out['avif'] === [] ? null : $out;
    }

    /** @param array<string,mixed>|null $variants */
    public static function delete(?array $variants, string $disk = 'public'): void
    {
        if (! $variants) {
            return;
        }
        $paths = array_merge(array_values($variants['webp'] ?? []), array_values($variants['avif'] ?? []));
        if ($paths !== []) {
            Storage::disk($disk)->delete($paths);
        }
    }

    /**
     * @param  array<string,mixed>|null  $variants
     * @return array<string,mixed>|null the same shape with public URLs instead of disk paths
     */
    public static function toUrls(?array $variants, string $disk = 'public'): ?array
    {
        if (! $variants) {
            return null;
        }
        $fs = Storage::disk($disk);
        foreach (['webp', 'avif'] as $format) {
            $variants[$format] = array_map(fn (string $p) => $fs->url($p), $variants[$format] ?? []);
        }

        return $variants;
    }

    private static function applyExifOrientation(GdImage $img, string $abs): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $img;
        }
        $exif = @exif_read_data($abs);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $img;
        }
        $rotated = imagerotate($img, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $img;
    }
}
