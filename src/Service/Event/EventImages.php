<?php

namespace App\Service\Event;

use App\Entity\Event;
use App\Entity\EventImage;
use App\Enum\ImageVariant;
use App\Exception\EventException;
use App\Service\Image\ImageResizer;
use App\Service\Storage\FileStorage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Images d'un événement : validation des fichiers reçus, génération des
 * versions optimisées ({@see ImageVariant}) et envoi vers le bucket S3 sous
 * `events/{id}/` — l'original et, à côté, ses trois versions WebP.
 *
 * Règles : 0 à {@see Event::MAX_IMAGES} images, JPEG / PNG / WebP, au plus
 * {@see self::MAX_SIZE} octets et {@see ImageResizer::MAX_PIXELS} pixels
 * chacune. Le type est détecté sur le contenu, pas sur l'extension ni sur le
 * type annoncé par le client.
 */
final class EventImages
{
    public const MAX_SIZE = 5 * 1024 * 1024;

    /** type MIME détecté => libellé affiché dans les erreurs */
    public const ACCEPTED_TYPES = [
        'image/jpeg' => 'JPEG',
        'image/png' => 'PNG',
        'image/webp' => 'WebP',
    ];

    public function __construct(
        private readonly FileStorage $storage,
        private readonly ImageResizer $resizer,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Normalise et valide les fichiers de la requête (`images[]` ou `images`).
     * Les champs fichier laissés vides sont ignorés : aucune image est valide.
     *
     * @return list<UploadedFile>
     *
     * @throws EventException
     */
    public function validate(mixed $files): array
    {
        $files = array_values(array_filter(
            is_array($files) ? $files : [$files],
            static fn ($file) => null !== $file,
        ));

        if (count($files) > Event::MAX_IMAGES) {
            throw EventException::tropDImages(count($files), Event::MAX_IMAGES);
        }

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                throw EventException::corpsInvalide();
            }

            $name = $file->getClientOriginalName();

            if (!$file->isValid()) {
                if (\in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                    throw EventException::imageTropLourde($name, min(self::MAX_SIZE, UploadedFile::getMaxFilesize()));
                }
                throw EventException::imageNonRecue($name, $file->getErrorMessage());
            }

            if ($file->getSize() > self::MAX_SIZE) {
                throw EventException::imageTropLourde($name, self::MAX_SIZE);
            }

            $type = FileStorage::detectMimeType($file->getPathname());
            if (!isset(self::ACCEPTED_TYPES[$type])) {
                throw EventException::imageTypeInvalide($name, $type, array_values(self::ACCEPTED_TYPES));
            }

            // Lu dans l'en-tête, sans décoder : refuse avant d'allouer la mémoire.
            $dimensions = ImageResizer::dimensions($file->getPathname());
            if (null === $dimensions) {
                throw EventException::imageIllisible($name);
            }
            if ($dimensions[0] * $dimensions[1] > ImageResizer::MAX_PIXELS) {
                throw EventException::imageDimensionsTropGrandes($name, $dimensions[0], $dimensions[1], ImageResizer::MAX_PIXELS);
            }
        }

        return $files;
    }

    /**
     * Génère les versions de chaque image (déjà validée), envoie l'original et
     * les versions dans le bucket, et retourne les {@see EventImage}
     * correspondantes, dans l'ordre reçu, **non rattachées** à l'événement (à
     * faire via Event::addImage()).
     *
     * Tout ou rien : en cas d'échec, tout ce qui a déjà été envoyé est supprimé.
     * Les versions sont calculées **avant** l'envoi : une image que GD ne sait
     * pas décoder est refusée (400) sans rien écrire pour elle.
     *
     * @param list<UploadedFile> $files
     *
     * @return list<EventImage>
     *
     * @throws EventException image illisible (400), stockage injoignable (503)
     */
    public function store(Event $event, array $files): array
    {
        $keys = [];
        $images = [];

        try {
            foreach ($files as $file) {
                // Lus avant l'envoi : le fichier temporaire peut disparaître ensuite.
                $mimeType = FileStorage::detectMimeType($file->getPathname());
                $size = (int) $file->getSize();

                try {
                    $generated = $this->resizer->variants($file->getPathname());
                } catch (\Throwable $e) {
                    $this->logger->warning('Image d’événement impossible à redimensionner.', ['file' => $file->getClientOriginalName(), 'exception' => $e]);

                    throw EventException::imageIllisible($file->getClientOriginalName());
                }

                $keys[] = $key = $this->storage->upload($file, sprintf('events/%d', $event->getId()));
                $images[] = $image = new EventImage($key, $file->getClientOriginalName(), $mimeType, $size);

                $image->setVariants($this->writeVariants($key, $generated, $keys));
            }
        } catch (EventException $e) {
            $this->delete($keys);

            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Échec de l’envoi d’une image d’événement vers le stockage S3.', [
                'event' => $event->getId(),
                'exception' => $e,
            ]);
            $this->delete($keys);

            throw EventException::stockageIndisponible();
        }

        return $images;
    }

    /**
     * (Re)génère les versions d'une image déjà stockée, à partir de son
     * original lu dans le bucket. Utilisé par `app:event-images:variants` pour
     * les images envoyées avant l'existence des versions.
     *
     * @throws \Throwable original absent, illisible, ou stockage injoignable
     */
    public function regenerateVariants(EventImage $image): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'event-image-');
        try {
            file_put_contents($tmp, $this->storage->read($image->getStorageKey()));
            $generated = $this->resizer->variants($tmp);
        } finally {
            @unlink($tmp);
        }

        $written = [];
        $image->setVariants($this->writeVariants($image->getStorageKey(), $generated, $written));
    }

    /**
     * @param array<string, array{contents: string, width: int, height: int}> $generated
     * @param list<string>                                                     $keys      complétée au fur et à mesure (nettoyage en cas d'échec)
     *
     * @return array<string, array{key: string, width: int, height: int}>
     */
    private function writeVariants(string $originalKey, array $generated, array &$keys): array
    {
        $variants = [];
        foreach (ImageVariant::cases() as $variant) {
            $data = $generated[$variant->value];
            $key = $variant->keyFor($originalKey);

            $this->storage->write($key, $data['contents'], 'image/webp');
            $keys[] = $key;
            $variants[$variant->value] = ['key' => $key, 'width' => $data['width'], 'height' => $data['height']];
        }

        return $variants;
    }

    /**
     * Suppression « au mieux » : une image orpheline dans le bucket est
     * préférable à une erreur qui masquerait la cause d'origine.
     *
     * @param list<string> $keys
     */
    public function delete(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->storage->delete($key);
            } catch (\Throwable $e) {
                $this->logger->warning('Image d’événement orpheline dans le stockage S3.', ['key' => $key, 'exception' => $e]);
            }
        }
    }
}
