<?php

namespace App\Entity;

use App\Enum\ImageVariant;
use App\Repository\EventImageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Image d'un événement, stockée dans le bucket S3 (MinIO).
 *
 * La ligne contient la **clé** de l'original (`events/{id}/<uuid>-<nom>.<ext>`,
 * privé, jamais renvoyé par l'API) et, dans `variants`, celles des versions
 * WebP optimisées ({@see ImageVariant}), seules publiques. Jamais d'URL : le
 * chemin public sans hôte (`path`) est calculé à la sérialisation
 * ({@see \App\Serializer\Normalizer\EventImagesNormalizer}).
 *
 * Au plus {@see Event::MAX_IMAGES} images par événement, garanti deux fois :
 * par {@see Event::addImage()} et, en base, par `position` comprise entre 0 et
 * 2 (CHECK `chk_event_image_position`) et unique par événement.
 */
#[ORM\Entity(repositoryClass: EventImageRepository::class)]
#[ORM\Table(name: 'event_image')]
#[ORM\UniqueConstraint(name: 'uniq_event_image_key', columns: ['storage_key'])]
#[ORM\UniqueConstraint(name: 'uniq_event_image_position', columns: ['event_id', 'position'])]
class EventImage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'images')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Event $event = null;

    /** Clé de l'objet dans le bucket. */
    #[ORM\Column(length: 255)]
    private string $storageKey;

    /** Ordre d'affichage, de 0 à Event::MAX_IMAGES - 1 ; 0 = image principale. */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $position = 0;

    /** Nom du fichier envoyé par le client (affichage uniquement). */
    #[ORM\Column(length: 255)]
    private string $originalName;

    /** Type MIME détecté sur le contenu, pas celui annoncé par le client. */
    #[ORM\Column(length: 50)]
    private string $mimeType;

    /** Taille en octets. */
    #[ORM\Column]
    private int $size;

    /**
     * Versions optimisées : `{ "thumbnail": { "key": "…", "width": 150, "height": 150 }, … }`.
     * `null` tant qu'elles n'ont pas été générées (images antérieures : voir
     * `app:event-images:variants`).
     *
     * @var array<string, array{key: string, width: int, height: int}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $variants = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $storageKey, string $originalName, string $mimeType, int $size)
    {
        $this->storageKey = $storageKey;
        $this->originalName = mb_substr($originalName, 0, 255);
        $this->mimeType = $mimeType;
        $this->size = $size;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEvent(): ?Event
    {
        return $this->event;
    }

    /** @internal appelé par Event::addImage() / removeImage() */
    public function setEvent(?Event $event): static
    {
        $this->event = $event;

        return $this;
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    /** @internal la position est attribuée par Event::addImage() */
    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    /** @return array{key: string, width: int, height: int}|null */
    public function getVariant(ImageVariant $variant): ?array
    {
        return $this->variants[$variant->value] ?? null;
    }

    /** @return array<string, array{key: string, width: int, height: int}>|null */
    public function getVariants(): ?array
    {
        return $this->variants;
    }

    /** @param array<string, array{key: string, width: int, height: int}>|null $variants */
    public function setVariants(?array $variants): static
    {
        $this->variants = $variants;

        return $this;
    }

    /**
     * Toutes les clés de l'image dans le bucket : original et versions.
     *
     * @return list<string>
     */
    public function getAllStorageKeys(): array
    {
        return [$this->storageKey, ...array_values(array_map(
            static fn (array $variant) => $variant['key'],
            $this->variants ?? [],
        ))];
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
