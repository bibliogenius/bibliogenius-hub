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
 * A first registration needs no token, and a device fingerprint is not a
 * secret: it is a stable hash any party that once read it can replay. So a
 * registration that carries the fingerprint of another profile must never
 * touch that profile. The hub used to delete it (follows, borrow requests,
 * relay mailbox and messages, covers, catalog), which let anyone who knew a
 * fingerprint destroy the library behind it.
 *
 * What remains is a trace for the operator: an audit row, and the shared
 * fingerprints listed on the admin dashboard.
 */
#[AllowMockObjectsWithoutExpectations]
final class DirectoryServiceSharedFingerprintTest extends TestCase
{
    private const FINGERPRINT = 'abababababababababababababababababababababababababababababababab';

    private EntityManagerInterface&MockObject $em;
    private Connection&MockObject $connection;
    private LibraryProfileRepository&MockObject $profileRepository;
    private RelayMailboxRepository&MockObject $relayMailboxRepository;
    private HubEventLogger&MockObject $eventLogger;
    private DirectoryService $service;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getConnection')->willReturn($this->connection);
        $this->profileRepository = $this->createMock(LibraryProfileRepository::class);
        $this->profileRepository->method('findByNodeId')->willReturn(null);
        $this->relayMailboxRepository = $this->createMock(RelayMailboxRepository::class);
        $this->eventLogger = $this->createMock(HubEventLogger::class);

        $this->service = new DirectoryService(
            $this->em,
            $this->profileRepository,
            $this->createStub(FollowRepository::class),
            $this->createStub(BorrowRequestRepository::class),
            $this->relayMailboxRepository,
            $this->eventLogger,
            coversDirectory: sys_get_temp_dir() . '/bg-hub-shared-fingerprint-test',
        );
    }

    private function existingProfile(): LibraryProfile
    {
        $existing = new LibraryProfile('node-existing', 'write-tok', 'Existing Library');
        $existing->setDeviceFingerprint(self::FINGERPRINT);
        $existing->setRelayMailboxId('11111111-2222-3333-4444-555555555555');

        return $existing;
    }

    /** @return array{profile: LibraryProfile, write_token: string|null, recovery_code: string|null} */
    private function register(string $fingerprint = self::FINGERPRINT): array
    {
        return $this->service->upsertProfile([
            'node_id' => 'node-new',
            'display_name' => 'New Library',
            'device_fingerprint' => $fingerprint,
        ], null);
    }

    public function testRegistrationWithAKnownFingerprintLeavesTheOtherProfileUntouched(): void
    {
        $this->profileRepository->method('findByDeviceFingerprint')
            ->with(self::FINGERPRINT)
            ->willReturn([$this->existingProfile()]);

        // Nothing of the other profile goes: not the row, not its follows or
        // borrow requests (raw statements), not its relay mailbox.
        $this->em->expects(self::never())->method('remove');
        $this->connection->expects(self::never())->method('executeStatement');
        $this->relayMailboxRepository->expects(self::never())->method('deleteWithMessages');

        $persisted = [];
        $this->em->method('persist')->willReturnCallback(function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $result = $this->register();

        self::assertCount(1, $persisted, 'only the new profile is written');
        self::assertSame('node-new', $result['profile']->getNodeId());
        self::assertSame(self::FINGERPRINT, $result['profile']->getDeviceFingerprint());
    }

    public function testTheFingerprintIsMatchedCaseInsensitively(): void
    {
        $this->profileRepository->expects(self::once())
            ->method('findByDeviceFingerprint')
            ->with(self::FINGERPRINT)
            ->willReturn([$this->existingProfile()]);
        $this->em->expects(self::never())->method('remove');
        $this->eventLogger->expects(self::once())->method('audit');

        $this->register(strtoupper(self::FINGERPRINT));
    }

    public function testASharedFingerprintLeavesAnAuditRowWithoutTheFingerprint(): void
    {
        $this->profileRepository->method('findByDeviceFingerprint')
            ->willReturn([$this->existingProfile()]);

        $this->eventLogger->expects(self::once())
            ->method('audit')
            ->with(
                'directory',
                'registration shares a device fingerprint',
                self::callback(function (array $context): bool {
                    self::assertSame(['node_id' => 'node-new'], $context);
                    self::assertStringNotContainsString(self::FINGERPRINT, (string) json_encode($context));

                    return true;
                }),
            );
        // Not a warning: a reinstall is the ordinary cause, and warnings feed
        // the alert counters of the dashboard.
        $this->eventLogger->expects(self::never())->method('warning');

        $this->register();
    }

    /**
     * The row marks the moment a fingerprint becomes shared, once. Without
     * that bound, replaying a known fingerprint on a route that takes no
     * token would write a row per call and push real warnings out of the
     * capped journal. The later registrations still show on the dashboard.
     */
    public function testAFingerprintAlreadySharedLeavesNoFurtherAuditRow(): void
    {
        $second = new LibraryProfile('node-second', 'write-tok', 'Second Library');
        $second->setDeviceFingerprint(self::FINGERPRINT);
        $this->profileRepository->method('findByDeviceFingerprint')
            ->willReturn([$this->existingProfile(), $second]);

        $this->eventLogger->expects(self::never())->method('audit');
        $this->em->expects(self::never())->method('remove');

        $this->register();
    }

    public function testAnUnknownFingerprintLeavesNoAuditRow(): void
    {
        $this->profileRepository->method('findByDeviceFingerprint')->willReturn([]);
        $this->eventLogger->expects(self::never())->method('audit');

        $this->register();
    }

    public function testTheAnswerDoesNotTellWhetherTheFingerprintWasKnown(): void
    {
        $this->profileRepository->method('findByDeviceFingerprint')
            ->willReturnOnConsecutiveCalls([], [$this->existingProfile()]);

        $unknown = $this->register();
        $known = $this->register();

        $shape = static function (array $result): array {
            $owner = $result['profile']->toOwnerArray();
            // Per-call values: creation instants, and the secrets handed back.
            unset($owner['created_at'], $owner['updated_at'], $owner['last_seen_at']);

            return [
                'profile' => $owner,
                'has_write_token' => $result['write_token'] !== null,
                'has_recovery_code' => $result['recovery_code'] !== null,
                'keys' => array_keys($result),
            ];
        };

        self::assertSame($shape($unknown), $shape($known));
    }
}
