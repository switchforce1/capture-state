<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201152300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restore PostgreSQL sequences for auto-generated entity identifiers';
    }

    public function up(Schema $schema): void
    {
        foreach ([
            'comparison',
            'snapshot',
            'source',
            'source_group',
            'source_group_comparison',
            'source_group_snapshot',
            'tag',
        ] as $table) {
            $sequence = $table.'_id_seq';

            $this->addSql(sprintf('CREATE SEQUENCE IF NOT EXISTS %s', $sequence));
            $this->addSql(sprintf('ALTER SEQUENCE %s OWNED BY %s.id', $sequence, $table));
            $this->addSql(sprintf(
                "ALTER TABLE %s ALTER COLUMN id SET DEFAULT nextval('%s')",
                $table,
                $sequence,
            ));
            $this->addSql(sprintf(
                "SELECT setval('%s', COALESCE(MAX(id), 1), MAX(id) IS NOT NULL) FROM %s",
                $sequence,
                $table,
            ));
        }
    }

    public function down(Schema $schema): void
    {
        foreach ([
            'comparison',
            'snapshot',
            'source',
            'source_group',
            'source_group_comparison',
            'source_group_snapshot',
            'tag',
        ] as $table) {
            $sequence = $table.'_id_seq';

            $this->addSql(sprintf('ALTER TABLE %s ALTER COLUMN id DROP DEFAULT', $table));
            $this->addSql(sprintf('DROP SEQUENCE IF EXISTS %s', $sequence));
        }
    }
}
