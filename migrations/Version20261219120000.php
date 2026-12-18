<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Store figures in audience_snapshot (app:audience:import).
 *
 * source_file names the store report a value comes from, note says how it
 * was computed: both are written on the maintainer's machine and published
 * as is in the analyst's CSV. Hub rows keep them empty. Adding a column
 * with a constant default does not rewrite the table in PostgreSQL.
 *
 * Mirrored in docker-entrypoint.sh (dual migration system - required, else
 * prod and dev drift apart silently).
 */
final class Version20261219120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add source_file and note to audience_snapshot (store figures)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE audience_snapshot ADD COLUMN IF NOT EXISTS source_file VARCHAR(160) NOT NULL DEFAULT ''");
        $this->addSql("ALTER TABLE audience_snapshot ADD COLUMN IF NOT EXISTS note VARCHAR(255) NOT NULL DEFAULT ''");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE audience_snapshot DROP COLUMN IF EXISTS note');
        $this->addSql('ALTER TABLE audience_snapshot DROP COLUMN IF EXISTS source_file');
    }
}
