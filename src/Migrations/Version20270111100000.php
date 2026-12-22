<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The single async queue becomes three: captures, browser and ai. The messages waiting in it move to the
 * queue of their class, so that nothing queued before the update is lost.
 */
final class Version20270111100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Split the async Messenger queue into captures, browser and ai';
  }

  public function up(Schema $schema): void
  {
    $this->addSql("UPDATE messenger_messages SET queue_name = 'browser' WHERE queue_name = 'async' AND (headers LIKE '%RunWebJourney%' OR headers LIKE '%RunScenario%')");
    $this->addSql("UPDATE messenger_messages SET queue_name = 'captures' WHERE queue_name = 'async'");
  }

  public function down(Schema $schema): void
  {
    // The AI analyses stay in their queue: the previous code has no handler for them.
    $this->addSql("UPDATE messenger_messages SET queue_name = 'async' WHERE queue_name IN ('captures', 'browser')");
  }
}
