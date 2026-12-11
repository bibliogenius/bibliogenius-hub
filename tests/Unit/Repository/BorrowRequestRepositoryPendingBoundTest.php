<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Entity\BorrowRequest;
use App\Repository\BorrowRequestRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * The per-pair bound of ADR-076 D4 counts only what still waits for an
 * answer: one requester, one lender, status pending, not expired. A
 * resolved, cancelled or expired request frees its place.
 */
#[AllowMockObjectsWithoutExpectations]
final class BorrowRequestRepositoryPendingBoundTest extends TestCase
{
    private function repository(Connection $connection): BorrowRequestRepository
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em->method('getClassMetadata')->willReturn(new ClassMetadata(BorrowRequest::class));

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);

        return new BorrowRequestRepository($registry);
    }

    public function testCountsPendingUnexpiredRequestsOfThePairOnly(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchOne')
            ->with(
                self::callback(static fn (string $sql): bool => stripos($sql, 'FROM borrow_requests') !== false
                    && stripos($sql, 'requester_node_id = :requester') !== false
                    && stripos($sql, 'lender_node_id = :lender') !== false
                    && stripos($sql, 'status = :status') !== false
                    && stripos($sql, 'expires_at > :now') !== false),
                self::callback(static fn (array $params): bool => $params['requester'] === 'req'
                    && $params['lender'] === 'lend'
                    && $params['status'] === BorrowRequest::STATUS_PENDING
                    && is_string($params['now'])),
            )
            ->willReturn('7');

        self::assertSame(7, $this->repository($connection)->countPendingForPair('req', 'lend'));
    }
}
