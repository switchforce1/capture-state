<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Visual regression of web journeys: the comparison of each test's screenshots with
 * an earlier test's, its threshold, the reference test, and the highlight images.
 */
final class Version20270105100000 extends AbstractMigration
{
  public function getDescription(): string
  {
    return 'Visual regression of web journeys';
  }

  public function up(Schema $schema): void
  {
    $this->addSql("ALTER TABLE web_journey ADD visual_check VARCHAR(8) DEFAULT 'off' NOT NULL");
    $this->addSql('ALTER TABLE web_journey ADD visual_threshold DOUBLE PRECISION DEFAULT 1 NOT NULL');
    $this->addSql('ALTER TABLE web_journey ADD reference_run_id INT DEFAULT NULL');
    $this->addSql('ALTER TABLE web_journey ADD CONSTRAINT FK_20B9683C99824FC0 FOREIGN KEY (reference_run_id) REFERENCES web_journey_run (id) ON DELETE SET NULL NOT DEFERRABLE');
    $this->addSql('CREATE INDEX IDX_20B9683C99824FC0 ON web_journey (reference_run_id)');
    $this->addSql('ALTER TABLE web_journey_run ADD visual JSON DEFAULT NULL');
    // Outside the mapping, written by WebJourneyScreenshotRepository: the highlight of the changed pixels.
    $this->addSql('ALTER TABLE web_journey_screenshot ADD diff BYTEA DEFAULT NULL');
  }

  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE web_journey_screenshot DROP diff');
    $this->addSql('ALTER TABLE web_journey_run DROP visual');
    $this->addSql('ALTER TABLE web_journey DROP CONSTRAINT FK_20B9683C99824FC0');
    $this->addSql('DROP INDEX IDX_20B9683C99824FC0');
    $this->addSql('ALTER TABLE web_journey DROP reference_run_id');
    $this->addSql('ALTER TABLE web_journey DROP visual_threshold');
    $this->addSql('ALTER TABLE web_journey DROP visual_check');
  }
}
