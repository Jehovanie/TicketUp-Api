<?php

namespace App\Serializer\Normalizer;

use App\Entity\Event;
use App\Entity\EventImage;
use App\Enum\ImageVariant;
use App\Service\Storage\FileStorage;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Ajoute `images` à la sérialisation d'un {@see Event}, triées par position
 * (0 = image principale), dans la **version adaptée** à l'écran :
 *
 * - groupe `events:details` (détail, réponses de création / modification) :
 *   **toutes** les images, version `medium` (≤ 800 × 800) ;
 * - groupe `events:lists` seul (listes, recherche, par catégorie) : **au plus
 *   une**, l'image principale, version `thumbnail` (150 × 150) — même clé
 *   `images`, tableau de 0 ou 1 élément.
 *
 * Format d'une image :
 * `{ "id": 7, "position": 0, "variant": "thumbnail", "path": "/ticket-up-bucket/events/42/…-affiche/thumbnail.webp", "width": 150, "height": 150, "originalName": "affiche.jpg" }`.
 *
 * Un appelant peut imposer une autre version via le contexte
 * {@see self::VARIANT} (ex. `GET /api/events/{id}?imageVariant=large`).
 *
 * L'**original** n'est jamais renvoyé (ni sa clé, ni son type, ni sa taille) :
 * il reste privé dans le bucket. Une image dont les versions n'ont pas encore
 * été générées est omise (voir `app:event-images:variants`).
 *
 * `path` n'a **pas d'hôte** : chaque client le concatène à l'adresse de MinIO
 * qu'il sait joindre (sa variable d'environnement), ex.
 * `http://localhost:9000` + `path`. Les versions sont publiques en lecture
 * (policy de ../outils/docker-compose.yml) : pas de signature, pas d'expiration.
 */
final class EventImagesNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /** Clé de contexte : {@see ImageVariant} imposée, à la place de celle par défaut. */
    public const VARIANT = 'event_image_variant';

    private const ALREADY_CALLED = 'event_images_normalizer_already_called';
    private const GROUP_LIST = 'events:lists';
    private const GROUP_DETAILS = 'events:details';

    public function __construct(
        private readonly FileStorage $storage,
    ) {}

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Event
            && !isset($context[self::ALREADY_CALLED][spl_object_id($data)])
            && [] !== array_intersect((array) ($context['groups'] ?? []), [self::GROUP_LIST, self::GROUP_DETAILS]);
    }

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        /** @var Event $data */
        $context[self::ALREADY_CALLED][spl_object_id($data)] = true;
        $normalized = $this->normalizer->normalize($data, $format, $context);

        if (is_array($normalized)) {
            $details = \in_array(self::GROUP_DETAILS, (array) ($context['groups'] ?? []), true);
            $variant = $context[self::VARIANT] ?? ($details ? ImageVariant::MEDIUM : ImageVariant::THUMBNAIL);

            // Déjà triées par position ; sans versions générées, une image est omise.
            $images = array_values(array_filter(
                $data->getImages()->toArray(),
                static fn (EventImage $image) => null !== $image->getVariant($variant),
            ));
            if (!$details) {
                $images = \array_slice($images, 0, 1);
            }

            $normalized['images'] = array_map(
                fn (EventImage $image) => $this->image($image, $variant),
                $images,
            );
        }

        return $normalized;
    }

    /** @return array{id: ?int, position: int, variant: string, path: string, width: int, height: int, originalName: string} */
    private function image(EventImage $image, ImageVariant $variant): array
    {
        $version = $image->getVariant($variant);

        return [
            'id' => $image->getId(),
            'position' => $image->getPosition(),
            'variant' => $variant->value,
            'path' => $this->storage->publicPath($version['key']),
            'width' => $version['width'],
            'height' => $version['height'],
            'originalName' => $image->getOriginalName(),
        ];
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Event::class => false];
    }
}
