<?php

namespace App\Enum;

/**
 * Versions optimisées d'une image d'événement, générées à l'envoi
 * ({@see \App\Service\Event\EventImages::store()}), toutes en WebP.
 *
 * - `thumbnail` : carré 150 × 150, **recadré** au centre — renvoyée par toutes
 *   les listes d'événements ;
 * - `medium` : tient dans 800 × 800 — renvoyée par le détail ;
 * - `large` : tient dans 1600 × 1800 — stockée, pas encore exposée.
 *
 * Jamais agrandies : une image plus petite que le cadre garde sa taille.
 * L'original est conservé à côté, privé, et n'est jamais renvoyé par l'API.
 */
enum ImageVariant: string
{
    case THUMBNAIL = 'thumbnail';
    case MEDIUM = 'medium';
    case LARGE = 'large';

    public function width(): int
    {
        return match ($this) {
            self::THUMBNAIL => 150,
            self::MEDIUM => 800,
            self::LARGE => 1600,
        };
    }

    public function height(): int
    {
        return match ($this) {
            self::THUMBNAIL => 150,
            self::MEDIUM => 800,
            self::LARGE => 1800,
        };
    }

    /** `true` : remplit exactement le cadre (recadrage) ; `false` : tient dedans. */
    public function crop(): bool
    {
        return self::THUMBNAIL === $this;
    }

    /** Qualité WebP (0-100). */
    public function quality(): int
    {
        return match ($this) {
            self::THUMBNAIL => 75,
            self::MEDIUM => 80,
            self::LARGE => 82,
        };
    }

    /**
     * Clé de la variante, dérivée de celle de l'original :
     * `events/42/<uuid>-affiche.jpg` → `events/42/<uuid>-affiche/thumbnail.webp`.
     * Le nom de fichier final (`thumbnail.webp`…) est ce que la policy anonyme
     * de MinIO rend public ; l'original, lui, reste privé.
     */
    public function keyFor(string $originalKey): string
    {
        $dot = strrpos($originalKey, '.');
        $slash = strrpos($originalKey, '/');
        $base = false !== $dot && (false === $slash || $dot > $slash) ? substr($originalKey, 0, $dot) : $originalKey;

        return sprintf('%s/%s.webp', $base, $this->value);
    }

    /**
     * Ordre de génération, du plus grand au plus petit : chaque version est
     * calculée à partir de la précédente, ce qui évite de redimensionner trois
     * fois l'original (jusqu'à 40 Mpx).
     *
     * @return list<self>
     */
    public static function generationOrder(): array
    {
        return [self::LARGE, self::MEDIUM, self::THUMBNAIL];
    }
}
