<?php

namespace App\Serializer\Normalizer;

use App\Entity\Event;
use App\Entity\EventImage;
use App\Service\Storage\FileStorage;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Ajoute `images` à la sérialisation d'un {@see Event}, triées par position
 * (0 = image principale) :
 *
 * - groupe `events:details` (détail, réponses de création / modification) :
 *   **toutes** les images ;
 * - groupe `events:lists` seul (listes, recherche, par catégorie) : **au plus
 *   une**, l'image principale — même clé `images`, tableau de 0 ou 1 élément.
 *
 * Format d'une image :
 * `{ "id": 7, "position": 0, "key": "events/42/…jpg", "path": "/ticket-up-bucket/events/42/…jpg", "originalName": "affiche.jpg", "mimeType": "image/jpeg", "size": 48213 }`.
 *
 * `path` n'a **pas d'hôte** : chaque client le concatène à l'adresse de MinIO
 * qu'il sait joindre (sa variable d'environnement), ex.
 * `http://localhost:9000` + `path`. Les images d'événement sont publiques en
 * lecture (préfixe `events/` seulement) : pas de signature, pas d'expiration.
 */
final class EventImagesNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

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
            $images = $data->getImages()->toArray(); // déjà triées par position
            if (!\in_array(self::GROUP_DETAILS, (array) ($context['groups'] ?? []), true)) {
                $images = \array_slice($images, 0, 1);
            }

            $normalized['images'] = array_values(array_map(
                fn (EventImage $image) => [
                    'id' => $image->getId(),
                    'position' => $image->getPosition(),
                    'key' => $image->getStorageKey(),
                    'path' => $this->storage->publicPath($image->getStorageKey()),
                    'originalName' => $image->getOriginalName(),
                    'mimeType' => $image->getMimeType(),
                    'size' => $image->getSize(),
                ],
                $images,
            ));
        }

        return $normalized;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Event::class => false];
    }
}
