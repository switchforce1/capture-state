<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208170000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Migrer les clés IA chiffrées vers des connecteurs nommés propres à chaque utilisateur';
  }

  public function up(Schema $schema): void
  {
    $this->addSql(<<<'SQL'
      CREATE TABLE ai_connector (
        id SERIAL PRIMARY KEY,
        user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
        name VARCHAR(100) NOT NULL,
        provider VARCHAR(20) NOT NULL,
        model VARCHAR(160) NOT NULL,
        sealed_key TEXT NOT NULL,
        enabled BOOLEAN NOT NULL,
        preferred BOOLEAN NOT NULL DEFAULT FALSE,
        CHECK (NOT preferred OR enabled)
      )
      SQL);
    $this->addSql('CREATE INDEX ai_connector_owner ON ai_connector(user_id)');
    $this->addSql('CREATE UNIQUE INDEX ai_connector_default ON ai_connector(user_id) WHERE preferred');
    $this->addSql(<<<'SQL'
      INSERT INTO ai_connector(user_id, name, provider, model, sealed_key, enabled, preferred)
      SELECT u.id, initcap(e.key), e.key, e.value->>'model', e.value->>'key',
             (e.value->>'enabled')::boolean, (e.value->>'default')::boolean
      FROM app_user u CROSS JOIN LATERAL json_each(CASE WHEN json_typeof(u.ai_connectors) = 'object' THEN u.ai_connectors ELSE '{}'::json END) AS e
      SQL);
    $this->addSql('ALTER TABLE app_user DROP COLUMN ai_connectors');
  }

  public function down(Schema $schema): void
  {
    $this->throwIrreversibleMigrationException('Un utilisateur peut détenir plusieurs clés pour un même fournisseur.');
  }
}
