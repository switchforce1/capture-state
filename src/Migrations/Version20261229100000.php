<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notification channels of a user (App\Repository\NotificationChannelRepository, outside the mapping):
 * e-mail, Slack, Microsoft Teams, Discord or a signed webhook. Their address and their secret are sealed
 * with AI_CONNECTOR_KEY. A schedule lists the channels its reports go to (capture_schedule.channel_ids).
 */
final class Version20261229100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Canaux de notification (e-mail, Slack, Teams, Discord, webhook signé) et résumés périodiques';
  }

  public function up(Schema $schema): void
  {
    $this->addSql(<<<'SQL'
      CREATE TABLE notification_channel (
        id SERIAL PRIMARY KEY,
        user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
        name VARCHAR(100) NOT NULL,
        type VARCHAR(16) NOT NULL,
        sealed_target TEXT NOT NULL,
        target_hint VARCHAR(120) NOT NULL,
        sealed_secret TEXT DEFAULT NULL,
        enabled BOOLEAN NOT NULL DEFAULT TRUE,
        digest VARCHAR(8) NOT NULL DEFAULT 'none',
        digest_ai_connector_id INT DEFAULT NULL REFERENCES ai_connector(id) ON DELETE SET NULL,
        locale VARCHAR(5) NOT NULL DEFAULT 'fr',
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        last_sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
        last_error TEXT DEFAULT NULL,
        last_digest_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX notification_channel_user ON notification_channel(user_id)');
    $this->addSql("CREATE INDEX notification_channel_digest ON notification_channel(digest) WHERE digest <> 'none'");
    $this->addSql('ALTER TABLE capture_schedule ADD channel_ids JSON DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE capture_schedule DROP channel_ids');
    $this->addSql('DROP TABLE notification_channel');
  }
}
