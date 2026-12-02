<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202164620 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add custom HTTP request options to sources';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE source ADD headers TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE source ADD cookies TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE source ADD query TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE source ADD body TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE source ADD options TEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE source DROP headers');
        $this->addSql('ALTER TABLE source DROP cookies');
        $this->addSql('ALTER TABLE source DROP query');
        $this->addSql('ALTER TABLE source DROP body');
        $this->addSql('ALTER TABLE source DROP options');
    }
}
