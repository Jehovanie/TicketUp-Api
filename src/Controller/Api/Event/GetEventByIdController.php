<?php

namespace App\Controller\Api\Event;

use App\Entity\Event;
use App\Enum\ImageVariant;
use App\Exception\EventException;
use App\Repository\EventRepository;
use App\Serializer\Normalizer\EventImagesNormalizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * `GET /api/events/{id}` — détail d'un événement, toutes ses images.
 *
 * `?imageVariant=thumbnail|medium|large` (facultatif, défaut `medium`) choisit
 * la version des images renvoyée : `large` pour un affichage plein écran,
 * `medium` pour une affiche « à la une »…
 */
#[AsController]
class GetEventByIdController extends AbstractController
{
    public function __construct(
        private EventRepository $eventRepository,
        private SerializerInterface $serializer
    ) {}

    public function __invoke(int $id, Request $request): JsonResponse
    {
        $variant = null;
        if ($request->query->has('imageVariant')) {
            $variant = ImageVariant::tryFrom((string) $request->query->get('imageVariant'))
                ?? throw EventException::valeurInvalide('imageVariant', array_column(ImageVariant::cases(), 'value'));
        }

        // Récupérer l'événement par son ID
        $event = $this->eventRepository->find($id);

        // Si l'événement n'existe pas
        if (!$event) {
            return $this->json([
                'message' => 'Événement non trouvé',
                'status' => 404,
                'data' => null
            ], 404);
        }

        // Sérialiser l'événement
        $serializedEvent = json_decode(
            $this->serializer->serialize(
                $event,
                'json',
                ['groups' => ['events:lists', 'events:details'], EventImagesNormalizer::VARIANT => $variant]
            ),
            true
        );

        // Formater la réponse
        $response = [
            'message' => 'Événement récupéré avec succès',
            'status' => 200,
            'data' => $serializedEvent
        ];

        return $this->json($response, 200);
    }
}
