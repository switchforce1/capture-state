<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212200000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Planifier les captures de collections et stocker la file Messenger';
  }

  public function up(Schema $schema): void
  {
    // SERIAL keeps PostgreSQL 9.6 compatible: identity columns need version 10.
    $this->addSql(<<<'SQL'
      CREATE TABLE capture_schedule (
        id SERIAL PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        source_group_id INT NOT NULL REFERENCES source_group(id) ON DELETE CASCADE,
        owner_id INT DEFAULT NULL REFERENCES app_user(id) ON DELETE SET NULL,
        cron_expression VARCHAR(64) NOT NULL,
        timezone VARCHAR(64) NOT NULL,
        enabled BOOLEAN NOT NULL,
        compare_with_previous BOOLEAN NOT NULL,
        next_run_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        last_run_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        last_status VARCHAR(16) DEFAULT NULL,
        last_message TEXT DEFAULT NULL,
        last_group_snapshot_id INT DEFAULT NULL REFERENCES source_group_snapshot(id) ON DELETE SET NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX IDX_284DDBABBD74EF95 ON capture_schedule (source_group_id)');
    $this->addSql('CREATE INDEX IDX_284DDBAB7E3C61F9 ON capture_schedule (owner_id)');
    $this->addSql('CREATE INDEX IDX_284DDBABF71BBB47 ON capture_schedule (last_group_snapshot_id)');
    $this->addSql('CREATE INDEX capture_schedule_due ON capture_schedule (next_run_at) WHERE enabled');

    // Same layout as Symfony's Doctrine transport, which runs with auto_setup disabled.
    $this->addSql(<<<'SQL'
      CREATE TABLE messenger_messages (
        id BIGSERIAL PRIMARY KEY,
        body TEXT NOT NULL,
        headers TEXT NOT NULL,
        queue_name VARCHAR(190) NOT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        delivered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 ON messenger_messages (queue_name, available_at, delivered_at, id)');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE messenger_messages');
    $this->addSql('DROP TABLE capture_schedule');
  }
}
