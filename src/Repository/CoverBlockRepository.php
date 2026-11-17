<?php

declare(strict_types=1);

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Directory covers taken down at a rights holder's request.
 *
 * One row per (node_id, book_id). The hub never learns a cover's ISBN, and
 * cannot read it from an encrypted catalog (ADR-072), so a takedown targets
 * one library's copy of one book. The upload route consults this table and
 * answers a blocked target as if it had stored the file: an error would leave
 * the owner's app with a permanent "cover not synced" badge and a retry loop.
 *
 * Rows are only ever written by hand (back office page or `app:cover-block`), so the table
 * stays tiny, and they deliberately outlive the library's profile: the same
 * installation re-registers under the same node id.
 *
 * Book ids are keyed lowercase: the upload route accepts a uuid in any case,
 * and a case variant of a blocked id must stay blocked.
 */
class CoverBlockRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function isBlocked(string $nodeId, string $bookId): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM cover_blocks WHERE node_id = ? AND book_id = ?',
            [$nodeId, strtolower($bookId)],
        ) !== false;
    }

    /**
     * Blocks a cover. Returns false when it was already blocked, in which
     * case the first reason and date are kept.
     */
    public function add(string $nodeId, string $bookId, ?string $reason): bool
    {
        return $this->connection->executeStatement(
            'INSERT INTO cover_blocks (node_id, book_id, reason, created_at) VALUES (?, ?, ?, NOW())'
            . ' ON CONFLICT (node_id, book_id) DO NOTHING',
            [$nodeId, strtolower($bookId), $reason],
        ) > 0;
    }

    /** Lifts a block. Returns false when the cover was not blocked. */
    public function remove(string $nodeId, string $bookId): bool
    {
        return $this->connection->executeStatement(
            'DELETE FROM cover_blocks WHERE node_id = ? AND book_id = ?',
            [$nodeId, strtolower($bookId)],
        ) > 0;
    }

    /**
     * @return list<array{node_id: string, book_id: string, reason: ?string, created_at: string}>
     */
    public function findAll(): array
    {
        /** @var list<array{node_id: string, book_id: string, reason: ?string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT node_id, book_id, reason, created_at FROM cover_blocks ORDER BY created_at, node_id, book_id',
        );
    }
}
