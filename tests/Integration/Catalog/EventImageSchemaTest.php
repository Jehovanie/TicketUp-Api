<?php

namespace App\Tests\Integration\Catalog;

use App\Entity\Event;
use App\Entity\EventImage;
use App\Tests\Support\DatabaseTestCase;
use Doctrine\DBAL\Exception\DriverException;

/**
 * Table `event_image` (Version20261210120428) : clé étrangère vers `event`,
 * au plus 3 images par événement garanti par la base, renumérotation des
 * positions après un retrait.
 */
final class EventImageSchemaTest extends DatabaseTestCase
{
    private const CHECK_VIOLATION = '23514';
    private const UNIQUE_VIOLATION = '23505';
    private const FK_VIOLATION = '23503';

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->event = $this->data->event();
    }

    private function insert(int $position, ?string $key = null, ?int $eventId = null): void
    {
        $this->db()->executeStatement(
            "INSERT INTO event_image (event_id, storage_key, position, original_name, mime_type, size, created_at)
             VALUES (?, ?, ?, 'a.png', 'image/png', 10, NOW())",
            [$eventId ?? $this->event->getId(), $key ?? 'events/x/' . uniqid('', true), $position]
        );
    }

    private function image(string $key): EventImage
    {
        return new EventImage($key, basename($key), 'image/png', 10);
    }

    // ------------------------------------------------------------- Contraintes

    public function testTheDatabaseRefusesAFourthImage(): void
    {
        $this->insert(0);
        $this->insert(1);
        $this->insert(2);

        // Position 3 : hors CHECK ; positions 0 à 2 : déjà prises.
        $this->assertSqlError(self::CHECK_VIOLATION, fn () => $this->insert(3));
        $this->assertSqlError(self::UNIQUE_VIOLATION, fn () => $this->insert(1));
    }

    public function testAStorageKeyIsUnique(): void
    {
        $this->insert(0, 'events/1/a.png');

        $other = $this->data->event();
        $this->assertSqlError(self::UNIQUE_VIOLATION, fn () => $this->insert(0, 'events/1/a.png', $other->getId()));
    }

    public function testAnImageMustBelongToAnExistingEvent(): void
    {
        $this->assertSqlError(self::FK_VIOLATION, fn () => $this->insert(0, null, 999999));
    }

    public function testDeletingAnEventDeletesItsImages(): void
    {
        $this->insert(0);
        $this->insert(1);

        $this->db()->executeStatement('DELETE FROM event WHERE id = ?', [$this->event->getId()]);

        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM event_image'));
    }

    // ------------------------------------------------------------------- ORM

    public function testAddImageAssignsPositionsAndRefusesAFourth(): void
    {
        $this->event->addImage($this->image('events/1/a.png'))
            ->addImage($this->image('events/1/b.png'))
            ->addImage($this->image('events/1/c.png'));
        $this->em()->flush();

        self::assertSame(
            ['events/1/a.png', 'events/1/b.png', 'events/1/c.png'],
            $this->db()->fetchFirstColumn('SELECT storage_key FROM event_image ORDER BY position')
        );

        $this->expectException(\LengthException::class);
        $this->event->addImage($this->image('events/1/d.png'));
    }

    public function testRemovingAnImageRenumbersTheOthersAndFreesASlot(): void
    {
        $first = $this->image('events/1/a.png');
        $this->event->addImage($first)
            ->addImage($this->image('events/1/b.png'))
            ->addImage($this->image('events/1/c.png'));
        $this->em()->flush();

        // UPDATE des positions avant le DELETE : possible grâce à la contrainte DEFERRABLE.
        $this->event->removeImage($first);
        $this->event->addImage($this->image('events/1/d.png'));
        $this->em()->flush();

        self::assertSame(
            [['events/1/b.png', 0], ['events/1/c.png', 1], ['events/1/d.png', 2]],
            array_map(
                static fn (array $row) => [$row['storage_key'], (int) $row['position']],
                $this->db()->fetchAllAssociative('SELECT storage_key, position FROM event_image ORDER BY position')
            )
        );
    }

    public function testListsPreloadImagesInsteadOfOneQueryPerEvent(): void
    {
        $this->event->addImage($this->image('events/1/a.png'));
        $this->data->event();
        $this->em()->flush();
        $this->em()->clear();

        $events = $this->em()->getRepository(Event::class)
            ->findFiltered(new \App\Service\Event\EventFilters(), null, 10);

        self::assertCount(2, $events);
        foreach ($events as $event) {
            self::assertTrue($event->getImages()->isInitialized(), 'images chargées par la requête de préchargement');
        }
    }

    private function assertSqlError(string $sqlState, callable $statement): void
    {
        try {
            $statement();
        } catch (DriverException $exception) {
            self::assertSame($sqlState, $exception->getSQLState(), $exception->getMessage());

            return;
        }

        self::fail(sprintf('La base aurait dû refuser l\'écriture (SQLSTATE %s).', $sqlState));
    }
}
