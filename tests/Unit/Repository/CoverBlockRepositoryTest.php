<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Repository\CoverBlockRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Freezes the SQL contract of the cover takedown list: parameterised
 * queries keyed by (node_id, book_id), and an idempotent add that keeps the
 * first reason when the same cover is blocked twice.
 */
final class CoverBlockRepositoryTest extends TestCase
{
    private const NODE_ID = '94df3033-4a30-4307-8b82-1c5941474b99';
    private const BOOK_ID = '019f09b8-4a66-703e-ac96-7054b37b83d0';

    public function testIsBlockedLooksUpTheExactPair(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchOne')
            ->with(
                $this->callback(fn (string $sql) => stripos($sql, 'FROM cover_blocks') !== false
                    && stripos($sql, 'node_id = ?') !== false
                    && stripos($sql, 'book_id = ?') !== false),
                [self::NODE_ID, self::BOOK_ID],
            )
            ->willReturn(1);

        self::assertTrue((new CoverBlockRepository($conn))->isBlocked(self::NODE_ID, self::BOOK_ID));
    }

    public function testKeysAreLowercasedSoCaseVariantsMatch(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchOne')
            ->with($this->anything(), [self::NODE_ID, self::BOOK_ID])
            ->willReturn(1);
        $conn->expects($this->exactly(2))
            ->method('executeStatement')
            ->with(
                $this->anything(),
                $this->callback(fn (array $params) => $params[1] === self::BOOK_ID),
            )
            ->willReturn(1);

        $repository = new CoverBlockRepository($conn);
        $upper = strtoupper(self::BOOK_ID);
        self::assertTrue($repository->isBlocked(self::NODE_ID, $upper));
        $repository->add(self::NODE_ID, $upper, null);
        $repository->remove(self::NODE_ID, $upper);
    }

    public function testIsBlockedIsFalseWithoutARow(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('fetchOne')->willReturn(false);

        self::assertFalse((new CoverBlockRepository($conn))->isBlocked(self::NODE_ID, self::BOOK_ID));
    }

    public function testAddIsAnIdempotentInsert(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->callback(fn (string $sql) => stripos($sql, 'INSERT INTO cover_blocks') !== false
                    && stripos($sql, 'ON CONFLICT (node_id, book_id) DO NOTHING') !== false),
                [self::NODE_ID, self::BOOK_ID, 'publisher request'],
            )
            ->willReturn(0);

        self::assertFalse(
            (new CoverBlockRepository($conn))->add(self::NODE_ID, self::BOOK_ID, 'publisher request'),
            'An already blocked cover reports no new row.',
        );
    }

    public function testRemoveDeletesTheExactPair(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('executeStatement')
            ->with(
                $this->callback(fn (string $sql) => stripos($sql, 'DELETE FROM cover_blocks') !== false
                    && stripos($sql, 'node_id = ?') !== false
                    && stripos($sql, 'book_id = ?') !== false),
                [self::NODE_ID, self::BOOK_ID],
            )
            ->willReturn(1);

        self::assertTrue((new CoverBlockRepository($conn))->remove(self::NODE_ID, self::BOOK_ID));
    }
}
