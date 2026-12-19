<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retention of the captures per collection and contents shared between identical captures.
 *
 * up() computes the content hash of the existing captures as App\Builder\SnapshotDeduplicator::hash() does,
 * then lets each run of identical captures of a source (same response, same parsed content as stored) share the
 * content of its first capture. down() copies the shared contents back, byte for byte, before dropping the columns. PostgreSQL compresses the contents past about 2 kB
 * (TOAST); lz4 does it faster than the default pglz, for the contents written from now on.
 */
final class Version20261228100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Captures : conservation par collection, empreinte et contenu partagé des captures identiques';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE source_group ADD retention_days SMALLINT DEFAULT NULL');
    $this->addSql('ALTER TABLE snapshot ADD content_hash VARCHAR(64) DEFAULT NULL');
    $this->addSql('ALTER TABLE snapshot ADD unchanged BOOLEAN DEFAULT NULL');
    $this->addSql('ALTER TABLE snapshot ADD payload_snapshot_id INT DEFAULT NULL');
    $this->addSql('ALTER TABLE snapshot ADD CONSTRAINT FK_2C4D1535A641172F FOREIGN KEY (payload_snapshot_id) REFERENCES snapshot (id) NOT DEFERRABLE');
    $this->addSql('CREATE INDEX IDX_2C4D1535A641172F ON snapshot (payload_snapshot_id)');
    // The last capture of a source: the one a new capture follows, the one the purge always keeps.
    $this->addSql('CREATE INDEX snapshot_source_latest ON snapshot (source_id, id)');
    $this->addSql('ALTER TABLE snapshot ALTER COLUMN raw_data SET COMPRESSION lz4');
    $this->addSql('ALTER TABLE snapshot ALTER COLUMN data SET COMPRESSION lz4');

    // SnapshotDeduplicator::hash(): the type, as Source::getType() reads it, a line feed, the exact response.
    $this->addSql(<<<'SQL'
      UPDATE snapshot s
      SET content_hash = encode(sha256(convert_to(
        CASE WHEN src.type_code IN ('JSON_URL', 'HTML_URL', 'XML_URL', 'WEB_PAGE') THEN src.type_code ELSE 'JSON_URL' END
        || E'\n' || s.raw_data, 'UTF8')), 'hex')
      FROM source src
      WHERE src.id = s.source_id AND s.raw_data IS NOT NULL
      SQL);

    // Each run of consecutive captures of a source with the same content keeps it in its first capture only.
    $this->addSql(<<<'SQL'
      WITH keyed AS (
        -- The parsed content too, as stored: down() gives each capture back exactly what it had.
        SELECT id, source_id, content_hash, content_hash || md5(COALESCE(data::text, 'null')) AS payload
        FROM snapshot
      ), ordered AS (
        SELECT id, source_id, content_hash,
          CASE WHEN payload IS NOT NULL AND payload IS NOT DISTINCT FROM lag(payload) OVER (PARTITION BY source_id ORDER BY id) THEN 0 ELSE 1 END AS starts
        FROM keyed
      ), runs AS (
        SELECT id, source_id, content_hash, SUM(starts) OVER (PARTITION BY source_id ORDER BY id) AS run
        FROM ordered
      ), owners AS (
        SELECT id, first_value(id) OVER (PARTITION BY source_id, run ORDER BY id) AS owner
        FROM runs
        WHERE content_hash IS NOT NULL
      )
      UPDATE snapshot s
      SET payload_snapshot_id = owners.owner, raw_data = NULL, data = NULL
      FROM owners
      WHERE s.id = owners.id AND owners.owner <> s.id
      SQL);
  }

  public function down(Schema $schema): void
  {
    $this->addSql('UPDATE snapshot s SET raw_data = owner.raw_data, data = owner.data FROM snapshot owner WHERE s.payload_snapshot_id = owner.id');
    $this->addSql('ALTER TABLE snapshot ALTER COLUMN raw_data SET COMPRESSION DEFAULT');
    $this->addSql('ALTER TABLE snapshot ALTER COLUMN data SET COMPRESSION DEFAULT');
    $this->addSql('DROP INDEX snapshot_source_latest');
    $this->addSql('ALTER TABLE snapshot DROP CONSTRAINT FK_2C4D1535A641172F');
    $this->addSql('DROP INDEX IDX_2C4D1535A641172F');
    $this->addSql('ALTER TABLE snapshot DROP payload_snapshot_id');
    $this->addSql('ALTER TABLE snapshot DROP unchanged');
    $this->addSql('ALTER TABLE snapshot DROP content_hash');
    $this->addSql('ALTER TABLE source_group DROP retention_days');
  }
}
