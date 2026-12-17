<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Versions optimisées des images d'événement (App\Enum\ImageVariant) : clés
 * S3 et dimensions, en JSON. NULL pour les images existantes, jusqu'à
 * `php bin/console app:event-images:variants`.
 */
final class Version20261210135603 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'event_image.variants : versions optimisées (thumbnail / medium / large) de chaque image';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE event_image ADD variants JSON DEFAULT NULL
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE event_image DROP variants
        SQL);
    }
}
