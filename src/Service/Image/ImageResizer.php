<?php

namespace App\Service\Image;

use App\Enum\ImageVariant;

/**
 * Génère les versions WebP d'une image (ext-gd) : {@see ImageVariant}.
 *
 * - l'orientation EXIF des photos de téléphone est appliquée (sinon une photo
 *   prise en portrait ressort couchée) ; les métadonnées, elles, ne sont pas
 *   recopiées (WebP ré-encodé : ni EXIF, ni position GPS) ;
 * - la transparence des PNG / WebP est conservée ;
 * - une image n'est jamais agrandie.
 */
final class ImageResizer
{
    /** Au-delà, l'image est refusée : 40 Mpx ≈ 160 Mo une fois décodée par GD. */
    public const MAX_PIXELS = 40_000_000;

    /** Mémoire nécessaire au pire cas (MAX_PIXELS décodés + copies intermédiaires). */
    private const MEMORY_LIMIT = '512M';

    /**
     * Dimensions lues dans l'en-tête, sans décoder l'image.
     *
     * @return array{0: int, 1: int}|null `null` si le fichier n'est pas une image lisible
     */
    public static function dimensions(string $path): ?array
    {
        $size = @getimagesize($path);

        return false === $size || $size[0] <= 0 || $size[1] <= 0 ? null : [$size[0], $size[1]];
    }

    /**
     * @return array<string, array{contents: string, width: int, height: int}> indexé par {@see ImageVariant::$value}
     *
     * @throws \RuntimeException image illisible
     */
    public function variants(string $path): array
    {
        $this->ensureMemory();

        $current = $this->load($path);
        $variants = [];

        foreach (ImageVariant::generationOrder() as $variant) {
            $resized = $this->resize($current, $variant->width(), $variant->height(), $variant->crop());
            $variants[$variant->value] = [
                'contents' => $this->encode($resized, $variant->quality()),
                'width' => imagesx($resized),
                'height' => imagesy($resized),
            ];
            $current = $resized; // la suivante, plus petite, part de celle-ci
        }

        return $variants;
    }

    /** @throws \RuntimeException */
    private function load(string $path): \GdImage
    {
        $contents = @file_get_contents($path);
        $image = false === $contents ? false : @imagecreatefromstring($contents);
        if (!$image instanceof \GdImage) {
            throw new \RuntimeException('Image illisible : '.basename($path));
        }

        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image); // PNG à palette : requis pour WebP
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $this->applyExifOrientation($image, $path);
    }

    private function resize(\GdImage $source, int $maxWidth, int $maxHeight, bool $crop): \GdImage
    {
        $sw = imagesx($source);
        $sh = imagesy($source);

        // Zone source utilisée : toute l'image, ou le plus grand rectangle centré
        // au ratio du cadre quand on recadre.
        [$sx, $sy, $cw, $ch] = [0, 0, $sw, $sh];
        if ($crop) {
            $ratio = $maxWidth / $maxHeight;
            if ($sw / $sh > $ratio) {
                $cw = (int) round($sh * $ratio);
                $sx = intdiv($sw - $cw, 2);
            } else {
                $ch = (int) round($sw / $ratio);
                $sy = intdiv($sh - $ch, 2);
            }
        }

        $scale = min(1.0, $maxWidth / $cw, $maxHeight / $ch); // jamais d'agrandissement
        $tw = max(1, (int) round($cw * $scale));
        $th = max(1, (int) round($ch * $scale));

        if ($tw === $sw && $th === $sh && 0 === $sx && 0 === $sy) {
            return $source;
        }

        $target = imagecreatetruecolor($tw, $th);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, $sx, $sy, $tw, $th, $cw, $ch);

        return $target;
    }

    private function encode(\GdImage $image, int $quality): string
    {
        ob_start();
        try {
            if (!imagewebp($image, null, $quality)) {
                throw new \RuntimeException('Encodage WebP impossible.');
            }

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /** Valeurs 2 à 8 du tag EXIF `Orientation` (JPEG seulement). */
    private function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        if (!\function_exists('exif_read_data') || IMAGETYPE_JPEG !== (@getimagesize($path)[2] ?? null)) {
            return $image;
        }

        $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);

        // imagerotate() tourne dans le sens inverse des aiguilles d'une montre.
        [$angle, $flip] = match ($orientation) {
            2 => [0, IMG_FLIP_HORIZONTAL],
            3 => [180, null],
            4 => [0, IMG_FLIP_VERTICAL],
            5 => [270, IMG_FLIP_HORIZONTAL],
            6 => [270, null],
            7 => [90, IMG_FLIP_HORIZONTAL],
            8 => [90, null],
            default => [0, null],
        };

        if (0 !== $angle) {
            $image = imagerotate($image, $angle, 0) ?: $image;
        }
        if (null !== $flip) {
            imageflip($image, $flip);
        }

        return $image;
    }

    /** Relève la limite mémoire si elle est plus basse que le pire cas (jamais l'inverse). */
    private function ensureMemory(): void
    {
        $current = ini_get('memory_limit');
        if ('-1' === $current || self::bytes((string) $current) >= self::bytes(self::MEMORY_LIMIT)) {
            return;
        }
        ini_set('memory_limit', self::MEMORY_LIMIT);
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
