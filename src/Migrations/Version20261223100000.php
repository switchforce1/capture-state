<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Parcours web des sources « Page web », leurs exécutions et leurs captures d’écran';
  }

  public function up(Schema $schema): void
  {
    $this->addSql(<<<'SQL'
      CREATE TABLE web_journey (
        id SERIAL PRIMARY KEY,
        source_id INT NOT NULL REFERENCES source(id) ON DELETE CASCADE,
        owner_id INT DEFAULT NULL REFERENCES app_user(id) ON DELETE SET NULL,
        name VARCHAR(100) NOT NULL,
        mode VARCHAR(16) NOT NULL,
        script TEXT NOT NULL,
        ai_connector_id INT DEFAULT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX web_journey_source ON web_journey (source_id)');
    $this->addSql('CREATE INDEX web_journey_owner ON web_journey (owner_id)');
    $this->addSql(<<<'SQL'
      CREATE TABLE web_journey_run (
        id SERIAL PRIMARY KEY,
        journey_id INT NOT NULL REFERENCES web_journey(id) ON DELETE CASCADE,
        started_by_id INT DEFAULT NULL REFERENCES app_user(id) ON DELETE SET NULL,
        status VARCHAR(16) NOT NULL,
        mode VARCHAR(16) NOT NULL,
        locale VARCHAR(5) NOT NULL,
        queued_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        error TEXT DEFAULT NULL,
        steps JSON NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX web_journey_run_history ON web_journey_run (journey_id, queued_at)');
    $this->addSql('CREATE INDEX web_journey_run_started_by ON web_journey_run (started_by_id)');
    // Outside the mapping, written by WebJourneyScreenshotRepository.
    $this->addSql(<<<'SQL'
      CREATE TABLE web_journey_screenshot (
        run_id INT NOT NULL REFERENCES web_journey_run(id) ON DELETE CASCADE,
        step INT NOT NULL,
        image BYTEA NOT NULL,
        PRIMARY KEY (run_id, step)
      )
      SQL);
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE web_journey_screenshot');
    $this->addSql('DROP TABLE web_journey_run');
    $this->addSql('DROP TABLE web_journey');
    $this->addSql("UPDATE source SET type_code = 'HTML_URL' WHERE type_code = 'WEB_PAGE'");
  }
}
