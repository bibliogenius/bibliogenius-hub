<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sealed hub borrow requests (ADR-076).
 *
 * borrow_requests gains the two sealed copies of the book, opaque text the
 * hub never decodes; a row is sealed when sealed_for_lender is not null, and
 * its isbn and book_title are then empty strings. library_profiles gains the
 * declared capability to open them, false until a registration says true.
 *
 * Mirrored in docker-entrypoint.sh (dual migration system - required, else
 * prod and dev drift apart silently).
 */
final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add sealed copies to borrow_requests and sealed_borrow to library_profiles (ADR-076)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE borrow_requests ADD COLUMN IF NOT EXISTS sealed_for_lender TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE borrow_requests ADD COLUMN IF NOT EXISTS sealed_for_requester TEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE library_profiles ADD COLUMN IF NOT EXISTS sealed_borrow BOOLEAN NOT NULL DEFAULT false');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE borrow_requests DROP COLUMN IF EXISTS sealed_for_lender');
        $this->addSql('ALTER TABLE borrow_requests DROP COLUMN IF EXISTS sealed_for_requester');
        $this->addSql('ALTER TABLE library_profiles DROP COLUMN IF EXISTS sealed_borrow');
    }
}
