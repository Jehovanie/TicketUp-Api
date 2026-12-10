<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Images d'événement : la colonne JSON `event.images` (Version20261127122032)
 * est remplacée par une table `event_image` reliée à `event` par clé étrangère
 * (`ON DELETE CASCADE`).
 *
 * Généré par `doctrine:migrations:diff`, complété à la main :
 * - `uniq_event_image_position` est une **contrainte** `DEFERRABLE INITIALLY
 *   DEFERRED` (et non un simple index unique) : renuméroter les positions après
 *   un retrait fait passer Doctrine par des UPDATE avant le DELETE, l'unicité
 *   n'est donc vérifiée qu'au COMMIT ;
 * - CHECK `chk_event_image_position` (0 à 2) : avec l'unicité ci-dessus, la
 *   base garantit au plus 3 images par événement (Event::MAX_IMAGES) ;
 * - reprise des clés existantes dans les deux sens. Les métadonnées inconnues
 *   de l'ancienne colonne sont déduites de la clé (nom, type par l'extension)
 *   ou mises à 0 (taille).
 */
final class Version20261210120428 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table event_image (FK vers event) à la place de la colonne JSON event.images';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE event_image (id SERIAL NOT NULL, event_id INT NOT NULL, storage_key VARCHAR(255) NOT NULL, position SMALLINT NOT NULL, original_name VARCHAR(255) NOT NULL, mime_type VARCHAR(50) NOT NULL, size INT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY(id))
        SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX IDX_8426B57371F7E88B ON event_image (event_id)
        SQL);
        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX uniq_event_image_key ON event_image (storage_key)
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE event_image ADD CONSTRAINT uniq_event_image_position UNIQUE (event_id, position) DEFERRABLE INITIALLY DEFERRED
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE event_image ADD CONSTRAINT chk_event_image_position CHECK (position BETWEEN 0 AND 2)
        SQL);
        $this->addSql(<<<'SQL'
            COMMENT ON COLUMN event_image.created_at IS '(DC2Type:datetime_immutable)'
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE event_image ADD CONSTRAINT FK_8426B57371F7E88B FOREIGN KEY (event_id) REFERENCES event (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE
        SQL);

        // ---- Reprise des clés de event.images (3 premières seulement) ----
        $this->addSql(<<<'SQL'
            INSERT INTO event_image (event_id, storage_key, position, original_name, mime_type, size, created_at)
            SELECT e.id,
                   k.key,
                   k.n - 1,
                   regexp_replace(k.key, '^.*/', ''),
                   CASE
                       WHEN lower(k.key) LIKE '%.png' THEN 'image/png'
                       WHEN lower(k.key) LIKE '%.webp' THEN 'image/webp'
                       ELSE 'image/jpeg'
                   END,
                   0,
                   e.updated_at
            FROM event e
            CROSS JOIN LATERAL json_array_elements_text(e.images) WITH ORDINALITY AS k(key, n)
            WHERE k.n <= 3
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE event DROP images
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE event ADD images JSON DEFAULT '[]' NOT NULL
        SQL);
        $this->addSql(<<<'SQL'
            UPDATE event e
            SET images = (SELECT json_agg(i.storage_key ORDER BY i.position) FROM event_image i WHERE i.event_id = e.id)
            WHERE EXISTS (SELECT 1 FROM event_image i WHERE i.event_id = e.id)
        SQL);
        $this->addSql(<<<'SQL'
            DROP TABLE event_image
        SQL);
    }
}
