<?php

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Notifications persistantes, dont les rapports des planifications';
  }

  public function up(Schema $schema): void
  {
    // A notification outlives its schedule and its run: the name, status and summary are copied.
    $this->addSql(<<<'SQL'
      CREATE TABLE notification (
        id SERIAL PRIMARY KEY,
        user_id INT NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
        type VARCHAR(32) NOT NULL,
        schedule_id INT DEFAULT NULL REFERENCES capture_schedule(id) ON DELETE SET NULL,
        run_id INT DEFAULT NULL REFERENCES capture_schedule_run(id) ON DELETE SET NULL,
        subject VARCHAR(255) NOT NULL,
        status VARCHAR(16) DEFAULT NULL,
        body TEXT DEFAULT NULL,
        created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
        read_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
      )
      SQL);
    $this->addSql('CREATE INDEX notification_user ON notification(user_id, created_at)');
    $this->addSql('CREATE INDEX notification_unread ON notification(user_id) WHERE read_at IS NULL');
    $this->addSql('CREATE INDEX notification_schedule ON notification(schedule_id)');
    $this->addSql('CREATE INDEX notification_run ON notification(run_id)');
    $this->addSql("ALTER TABLE capture_schedule ADD notify VARCHAR(16) DEFAULT 'always' NOT NULL");
  }

  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE notification');
    $this->addSql('ALTER TABLE capture_schedule DROP notify');
  }
}
