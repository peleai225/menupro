<?php

namespace App\Services;

/**
 * Compression des images publiques (logos, bannières) avec GD, sans dépendance :
 * WebP, plus grand côté ≤ $maxDimension px, poids visé ≤ $maxBytes.
 * La transparence (PNG/WebP) est conservée et l'orientation EXIF des photos JPEG appliquée.
 */
class ImageOptimizer
{
    public const MAX_DIMENSION = 1200;
    public const MAX_BYTES = 150 * 1024;

    /** Qualité WebP de départ, puis minimale avant de réduire les dimensions */
    private const START_QUALITY = 82;
    private const MIN_QUALITY = 50;

    public function isAvailable(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagewebp');
    }

    /**
     * Encode l'image en WebP. Null si GD ne sait pas la lire (SVG, fichier corrompu…) :
     * l'appelant garde alors le fichier d'origine.
     */
    public function toWebp(string $binary, int $maxDimension = self::MAX_DIMENSION, int $maxBytes = self::MAX_BYTES): ?string
    {
        if (!$this->isAvailable() || $binary === '') {
            return null;
        }

        try {
            $source = @imagecreatefromstring($binary);
            if (!$source) {
                return null;
            }
            $source = $this->applyExifOrientation($source, $binary);

            $width = imagesx($source);
            $height = imagesy($source);
            $scale = min(1, $maxDimension / max($width, $height, 1));
            $quality = self::START_QUALITY;
            $encoded = null;

            // Qualité d'abord (82 → 50), puis dimensions (-20 % par essai) jusqu'au poids visé
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $frame = $this->resample($source, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
                ob_start();
                imagewebp($frame, null, $quality);
                $encoded = (string) ob_get_clean();
                imagedestroy($frame);

                if (strlen($encoded) <= $maxBytes) {
                    break;
                }
                if ($quality > self::MIN_QUALITY) {
                    $quality = max(self::MIN_QUALITY, $quality - 12);
                } else {
                    $scale *= 0.8;
                }
            }

            imagedestroy($source);

            return $encoded !== '' ? $encoded : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Copie en couleurs vraies (WebP refuse les images à palette), transparence conservée. */
    private function resample(\GdImage $source, int $width, int $height): \GdImage
    {
        $frame = imagecreatetruecolor($width, $height);
        imagealphablending($frame, false);
        imagesavealpha($frame, true);
        imagefill($frame, 0, 0, imagecolorallocatealpha($frame, 0, 0, 0, 127));
        imagecopyresampled($frame, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        return $frame;
    }

    /** Les photos de téléphone sont souvent « couchées » : on applique l'orientation EXIF. */
    private function applyExifOrientation(\GdImage $image, string $binary): \GdImage
    {
        if (!function_exists('exif_read_data') || !str_starts_with($binary, "\xFF\xD8")) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($binary));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }
}
