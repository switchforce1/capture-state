<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Network exceptions of organizations: internal hosts, IPs or subnets that the
 * captures of their collections and the webhooks of their members may reach,
 * within CAPTURE_ORGANIZATION_RANGES, see App\Http\NetworkExceptions.
 */
final class Version20270104100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Network exceptions of organizations';
  }

  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE organization ADD network_exceptions JSON DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE organization DROP network_exceptions');
  }
}
