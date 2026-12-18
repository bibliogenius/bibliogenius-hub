<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Weekly audience snapshots.
 *
 * One row per figure, in the long format of the analyst's CSV: aggregates
 * only, never a profile, node, mailbox or device identifier. A run writes
 * every row of its day; the unique key keeps a second run the same day
 * from adding a copy (the command replaces the day instead). `source`
 * leaves room for store figures imported later without reshaping the table.
 *
 * A new table only: no lock is taken on any existing one.
 *
 * Mirrored in docker-entrypoint.sh (dual migration system - required, else
 * prod and dev drift apart silently).
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create audience_snapshot (weekly aggregate audience figures)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS audience_snapshot (
                id SERIAL NOT NULL,
                snapshot_date DATE NOT NULL,
                taken_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                source VARCHAR(32) NOT NULL,
                platform VARCHAR(32) NOT NULL,
                metric VARCHAR(64) NOT NULL,
                dimension VARCHAR(32) NOT NULL DEFAULT '',
                dimension_value VARCHAR(64) NOT NULL DEFAULT 'TOTAL',
                granularity VARCHAR(16) NOT NULL,
                period_start DATE NOT NULL,
                period_end DATE NOT NULL,
                value NUMERIC(18, 4) NOT NULL,
                unit VARCHAR(32) NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT uniq_audience_snapshot UNIQUE (snapshot_date, source, platform, metric, dimension, dimension_value, granularity, period_start)
            )
            SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_audience_snapshot_metric ON audience_snapshot (source, metric, period_start)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS audience_snapshot');
    }
}
