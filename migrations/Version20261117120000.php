<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Directory covers taken down at a rights holder's request.
 *
 * Keyed by (node_id, book_id): the hub never learns a cover's ISBN and cannot
 * read it from an encrypted catalog (ADR-072). Written by hand through
 * `app:cover-block`; the upload route acknowledges a blocked cover without
 * storing it. No foreign key to library_profiles on purpose: a block outlives
 * the profile, since the same installation re-registers under the same node id.
 *
 * Mirrored in docker-entrypoint.sh (dual migration system - required, else
 * prod and dev drift apart silently).
 */
final class Version20261117120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add cover_blocks (directory cover takedown list)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS cover_blocks (node_id VARCHAR(128) NOT NULL, book_id VARCHAR(64) NOT NULL, reason TEXT DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL DEFAULT NOW(), PRIMARY KEY (node_id, book_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS cover_blocks');
    }
}
