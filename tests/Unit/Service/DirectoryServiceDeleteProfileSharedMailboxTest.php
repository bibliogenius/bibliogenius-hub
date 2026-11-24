<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\LibraryProfile;
use App\Repository\BorrowRequestRepository;
use App\Repository\FollowRepository;
use App\Repository\LibraryProfileRepository;
use App\Repository\RelayMailboxRepository;
use App\Service\DirectoryService;
use App\Service\HubEventLogger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A profile declares a relay mailbox id; that is no proof it owns the
 * mailbox. Two profiles can reference the same one: a former profile left
 * behind when a library changed id and kept its mailbox, or a profile that
 * declared the mailbox of another library. Deleting one of them (owner
 * request, back office, nightly prune) must not take away the mailbox and
 * the pending messages of the other.
 */
#[AllowMockObjectsWithoutExpectations]
final class DirectoryServiceDeleteProfileSharedMailboxTest extends TestCase
{
    private const MAILBOX = '11111111-2222-3333-4444-555555555555';

    private Connection&MockObject $connection;
    private EntityManagerInterface&MockObject $em;
    private RelayMailboxRepository&MockObject $relayMailboxRepository;
    private DirectoryService $service;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getConnection')->willReturn($this->connection);
        $this->relayMailboxRepository = $this->createMock(RelayMailboxRepository::class);

        $this->service = new DirectoryService(
            $this->em,
            $this->createStub(LibraryProfileRepository::class),
            $this->createStub(FollowRepository::class),
            $this->createStub(BorrowRequestRepository::class),
            $this->relayMailboxRepository,
            $this->createStub(HubEventLogger::class),
            coversDirectory: sys_get_temp_dir() . '/bg-hub-shared-mailbox-test',
        );
    }

    private function profile(): LibraryProfile
    {
        $profile = new LibraryProfile('node-former', 'write-tok', 'Former Library');
        $profile->setRelayMailboxId(self::MAILBOX);

        return $profile;
    }

    /** Makes the "other profiles on this mailbox" count answer $others. */
    private function otherReferences(int $others): void
    {
        $this->connection->expects(self::once())
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql, array $params) use ($others): string {
                self::assertStringContainsStringIgnoringCase('FROM library_profiles', $sql);
                self::assertStringContainsStringIgnoringCase('relay_mailbox_id = :mailbox', $sql);
                self::assertStringContainsStringIgnoringCase('node_id <> :nid', $sql);
                self::assertSame(['mailbox' => self::MAILBOX, 'nid' => 'node-former'], $params);

                return (string) $others;
            });
    }

    public function testAMailboxAnotherProfileReferencesIsKept(): void
    {
        $profile = $this->profile();
        $this->otherReferences(1);

        $this->relayMailboxRepository->expects(self::never())->method('deleteWithMessages');
        // The profile itself still goes.
        $this->em->expects(self::once())->method('remove')->with($profile);

        $this->service->deleteProfile($profile);
    }

    public function testAMailboxNoOtherProfileReferencesGoesWithTheProfile(): void
    {
        $profile = $this->profile();
        $this->otherReferences(0);

        $this->relayMailboxRepository->expects(self::once())->method('deleteWithMessages')->with(self::MAILBOX);
        $this->em->expects(self::once())->method('remove')->with($profile);

        $this->service->deleteProfile($profile);
    }

    public function testAProfileWithoutMailboxAsksNothing(): void
    {
        $profile = new LibraryProfile('node-former', 'write-tok', 'Former Library');

        $this->connection->expects(self::never())->method('fetchOne');
        $this->relayMailboxRepository->expects(self::never())->method('deleteWithMessages');

        $this->service->deleteProfile($profile);
    }
}
