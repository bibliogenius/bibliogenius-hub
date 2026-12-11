<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\BorrowRequest;
use App\Entity\LibraryProfile;
use App\Exception\BorrowRequestLimitException;
use App\Repository\BorrowRequestRepository;
use App\Repository\FollowRepository;
use App\Repository\LibraryProfileRepository;
use App\Repository\RelayMailboxRepository;
use App\Service\DirectoryService;
use App\Service\HubEventLogger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * ADR-076: a borrow request may reach the hub sealed. The hub stores the two
 * copies as given and serves each party its own; it keeps checking who may
 * send a request, drops its duplicate check for sealed requests, and bounds
 * the pending requests of a pair instead, sealed and clear alike.
 */
#[AllowMockObjectsWithoutExpectations]
final class DirectoryServiceSealedBorrowTest extends TestCase
{
    private const REQUESTER = 'requester-node';
    private const LENDER = 'lender-node';

    private EntityManagerInterface $em;
    private LibraryProfileRepository $profiles;
    private FollowRepository $follows;
    private BorrowRequestRepository $borrows;
    private LibraryProfile $requester;
    private LibraryProfile $lender;

    /** @var list<object> */
    private array $persisted = [];

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('persist')->willReturnCallback(function (object $entity): void {
            $this->persisted[] = $entity;
        });
        $this->profiles = $this->createMock(LibraryProfileRepository::class);
        $this->follows = $this->createMock(FollowRepository::class);
        $this->borrows = $this->createMock(BorrowRequestRepository::class);

        $this->requester = new LibraryProfile(self::REQUESTER, 'tok-r', 'Requester');
        $this->lender = new LibraryProfile(self::LENDER, 'tok-l', 'Lender');
        $this->lender->setAllowBorrowing(true);

        $this->profiles->method('findByNodeId')->willReturnCallback(
            fn (?string $nodeId): ?LibraryProfile => match ($nodeId) {
                self::LENDER => $this->lender,
                self::REQUESTER => $this->requester,
                default => null,
            },
        );
    }

    private function service(int $bound = 20): DirectoryService
    {
        return new DirectoryService(
            $this->em,
            $this->profiles,
            $this->follows,
            $this->borrows,
            $this->createStub(RelayMailboxRepository::class),
            $this->createStub(HubEventLogger::class),
            coversDirectory: sys_get_temp_dir(),
            borrowMaxPendingPerPair: $bound,
        );
    }

    private static function copy(string $byte): string
    {
        return base64_encode(str_repeat($byte, 600));
    }

    public function testSealedRequestIsStoredAsGivenWithEmptyBookFields(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->willReturn(0);

        $lenderCopy = self::copy("\x01");
        $requesterCopy = self::copy("\x02");
        $request = $this->service()->createSealedBorrowRequest($this->requester, self::LENDER, $lenderCopy, $requesterCopy);

        self::assertSame([$request], $this->persisted);
        self::assertTrue($request->isSealed());
        self::assertSame($lenderCopy, $request->getSealedForLender());
        self::assertSame($requesterCopy, $request->getSealedForRequester());
        self::assertSame('', $request->getIsbn());
        self::assertSame('', $request->getBookTitle());
    }

    public function testEachPartyIsServedItsOwnCopyOnly(): void
    {
        $lenderCopy = self::copy("\x01");
        $requesterCopy = self::copy("\x02");
        $request = BorrowRequest::sealed(self::REQUESTER, self::LENDER, $lenderCopy, $requesterCopy);

        $forLender = $request->toArrayFor(BorrowRequest::ROLE_LENDER);
        $forRequester = $request->toArrayFor(BorrowRequest::ROLE_REQUESTER);

        self::assertSame($lenderCopy, $forLender['sealed_payload']);
        self::assertSame($requesterCopy, $forRequester['sealed_payload']);
        self::assertStringNotContainsString($requesterCopy, json_encode($forLender, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($lenderCopy, json_encode($forRequester, JSON_THROW_ON_ERROR));
        // Older clients read both fields as required strings (ADR-076 fact 6).
        foreach ([$forLender, $forRequester] as $row) {
            self::assertSame('', $row['isbn']);
            self::assertSame('', $row['book_title']);
        }
    }

    public function testClearRequestCarriesANullSealedPayload(): void
    {
        $request = new BorrowRequest(self::REQUESTER, self::LENDER, '9782070360024', 'Title');

        self::assertFalse($request->isSealed());
        self::assertNull($request->toArrayFor(BorrowRequest::ROLE_LENDER)['sealed_payload']);
        self::assertNull($request->toArrayFor(BorrowRequest::ROLE_REQUESTER)['sealed_payload']);
    }

    public function testIncomingAndOutgoingListsServeTheMatchingCopy(): void
    {
        $lenderCopy = self::copy("\x01");
        $requesterCopy = self::copy("\x02");
        $request = BorrowRequest::sealed(self::REQUESTER, self::LENDER, $lenderCopy, $requesterCopy);
        $this->borrows->method('findPendingForLender')->willReturn([$request]);
        $this->borrows->method('findByRequester')->willReturn([$request]);

        $incoming = $this->service()->getIncomingBorrowRequests($this->lender);
        $outgoing = $this->service()->getOutgoingBorrowRequests($this->requester);

        self::assertSame($lenderCopy, $incoming[0]['sealed_payload']);
        self::assertSame($requesterCopy, $outgoing[0]['sealed_payload']);
    }

    public function testSealedRequestStillNeedsAnActiveFollow(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(false);
        $this->borrows->method('countPendingForPair')->willReturn(0);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('You must follow this library');
        $this->service()->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));
    }

    public function testSealedRequestStillNeedsBorrowingAllowed(): void
    {
        $this->lender->setAllowBorrowing(false);
        $this->follows->method('isActiveFollower')->willReturn(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Borrowing is disabled');
        $this->service()->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));
    }

    public function testTwoSealedRequestsOfThePairAreBothAccepted(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->willReturnOnConsecutiveCalls(0, 1);
        $this->borrows->expects(self::never())->method('findPendingDuplicate');

        $service = $this->service();
        $service->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));
        $service->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));

        self::assertCount(2, $this->persisted);
    }

    public function testClearDuplicateIsStillRefused(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->willReturn(0);
        $this->borrows->method('findPendingDuplicate')->willReturn(
            new BorrowRequest(self::REQUESTER, self::LENDER, '9782070360024'),
        );

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('A pending request already exists for this book.');
        $this->service()->createBorrowRequest($this->requester, self::LENDER, '9782070360024', 'Title');
    }

    public function testClearRequestStillWorks(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->willReturn(0);
        $this->borrows->method('findPendingDuplicate')->willReturn(null);

        $request = $this->service()->createBorrowRequest($this->requester, self::LENDER, ' 9782070360024 ', '<b>Title</b>');

        self::assertFalse($request->isSealed());
        self::assertSame('9782070360024', $request->getIsbn());
        self::assertSame('Title', $request->getBookTitle());
    }

    public function testTwentyFirstPendingSealedRequestIsRefused(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->with(self::REQUESTER, self::LENDER)->willReturn(20);

        $this->expectException(BorrowRequestLimitException::class);
        $this->service()->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));
    }

    public function testTwentyFirstPendingClearRequestIsRefused(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('findPendingDuplicate')->willReturn(null);
        $this->borrows->method('countPendingForPair')->willReturn(20);

        $this->expectException(BorrowRequestLimitException::class);
        $this->service()->createBorrowRequest($this->requester, self::LENDER, '9782070360024', 'Title');
    }

    public function testTwentiethPendingRequestIsAccepted(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->willReturn(19);

        $this->service()->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));

        self::assertCount(1, $this->persisted);
    }

    public function testTheBoundFollowsTheSetting(): void
    {
        $this->follows->method('isActiveFollower')->willReturn(true);
        $this->borrows->method('countPendingForPair')->willReturn(3);

        $this->expectException(BorrowRequestLimitException::class);
        $this->service(bound: 3)->createSealedBorrowRequest($this->requester, self::LENDER, self::copy("\x01"), self::copy("\x02"));
    }

    public function testMalformedCopiesAreRefusedBeforeAnyLookup(): void
    {
        $this->borrows->expects(self::never())->method('countPendingForPair');
        $this->em->expects(self::never())->method('persist');

        $this->expectException(\UnexpectedValueException::class);
        $this->service()->createSealedBorrowRequest($this->requester, self::LENDER, 'not base64!', self::copy("\x02"));
    }

    public function testSealedCopyValidation(): void
    {
        self::assertTrue(DirectoryService::isValidSealedBorrowCopy(self::copy("\x01")));
        self::assertTrue(DirectoryService::isValidSealedBorrowCopy(str_repeat('A', DirectoryService::MAX_SEALED_BORROW_LENGTH)));
        self::assertFalse(DirectoryService::isValidSealedBorrowCopy(str_repeat('A', DirectoryService::MAX_SEALED_BORROW_LENGTH + 1)));
        self::assertFalse(DirectoryService::isValidSealedBorrowCopy(''));
        self::assertFalse(DirectoryService::isValidSealedBorrowCopy(null));
        self::assertFalse(DirectoryService::isValidSealedBorrowCopy(['AAAA']));
        self::assertFalse(DirectoryService::isValidSealedBorrowCopy('AA-_'));
    }
}
