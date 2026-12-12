<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Api;

use App\Controller\Api\DirectoryController;
use App\Entity\BorrowRequest;
use App\Entity\LibraryProfile;
use App\Exception\BorrowRequestLimitException;
use App\Repository\CoverBlockRepository;
use App\Repository\FollowRepository;
use App\Repository\LibraryProfileRepository;
use App\Service\CoverStorage;
use App\Service\DirectoryService;
use App\Service\HubEventLogger;
use App\Service\SidecarNotifier;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /api/directory/borrow during the ADR-076 transition: a body is clear
 * or sealed, never both; each sealed copy is bounded base64; an unexpected
 * failure answers a fixed message; the answers carry the caller's own copy.
 */
#[AllowMockObjectsWithoutExpectations]
final class DirectoryControllerBorrowBodyTest extends TestCase
{
    private const REQUESTER = '11111111-1111-4111-8111-111111111111';
    private const LENDER = '22222222-2222-4222-8222-222222222222';
    private const TOKEN = 'requester-token';

    private DirectoryService&MockObject $service;
    private LibraryProfile $requester;

    protected function setUp(): void
    {
        $this->requester = new LibraryProfile(self::REQUESTER, self::TOKEN, 'Requester');
        $this->service = $this->createMock(DirectoryService::class);
        $this->service->method('authenticate')->willReturnCallback(
            fn (string $token): ?LibraryProfile => $token === self::TOKEN ? $this->requester : null,
        );
    }

    private function controller(): DirectoryController
    {
        $controller = new DirectoryController(
            $this->service,
            $this->createStub(LibraryProfileRepository::class),
            $this->createStub(FollowRepository::class),
            $this->createStub(Connection::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(HubEventLogger::class),
            $this->createStub(SidecarNotifier::class),
            $this->createStub(CoverBlockRepository::class),
            sys_get_temp_dir(),
            $this->createStub(CoverStorage::class),
        );
        $controller->setContainer(new Container());

        return $controller;
    }

    /** @param array<string, mixed> $body */
    private function post(array $body): JsonResponse
    {
        $request = Request::create(
            '/api/directory/borrow',
            'POST',
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN],
            content: json_encode(['lender_node_id' => self::LENDER] + $body, JSON_THROW_ON_ERROR),
        );

        return $this->controller()->createBorrowRequest($request);
    }

    /** @return array<string, mixed> */
    private static function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function copy(string $byte): string
    {
        return base64_encode(str_repeat($byte, 600));
    }

    public function testSealedBodyIsCreatedAndAnswersTheRequestersCopy(): void
    {
        $lenderCopy = self::copy("\x01");
        $requesterCopy = self::copy("\x02");
        $this->service->expects(self::never())->method('createBorrowRequest');
        $this->service->expects(self::once())
            ->method('createSealedBorrowRequest')
            ->with($this->requester, self::LENDER, $lenderCopy, $requesterCopy)
            ->willReturn(BorrowRequest::sealed(self::REQUESTER, self::LENDER, $lenderCopy, $requesterCopy));

        $response = $this->post(['sealed_for_lender' => $lenderCopy, 'sealed_for_requester' => $requesterCopy]);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $data = self::decode($response);
        self::assertSame($requesterCopy, $data['sealed_payload']);
        self::assertSame('', $data['isbn']);
        self::assertSame('', $data['book_title']);
        self::assertStringNotContainsString($lenderCopy, (string) $response->getContent());
    }

    public function testClearBodyStillWorks(): void
    {
        $this->service->expects(self::never())->method('createSealedBorrowRequest');
        $this->service->expects(self::once())
            ->method('createBorrowRequest')
            ->with($this->requester, self::LENDER, '9782070360024', 'Title')
            ->willReturn(new BorrowRequest(self::REQUESTER, self::LENDER, '9782070360024', 'Title'));

        $response = $this->post(['isbn' => '9782070360024', 'book_title' => 'Title']);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertNull(self::decode($response)['sealed_payload']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedBodies(): iterable
    {
        $copy = self::copy("\x01");
        yield 'isbn with both copies' => [['isbn' => '9782070360024', 'sealed_for_lender' => $copy, 'sealed_for_requester' => $copy]];
        yield 'title with both copies' => [['book_title' => 'Title', 'sealed_for_lender' => $copy, 'sealed_for_requester' => $copy]];
        yield 'empty title with both copies' => [['book_title' => '', 'sealed_for_lender' => $copy, 'sealed_for_requester' => $copy]];
        yield 'lender copy only' => [['sealed_for_lender' => $copy]];
        yield 'requester copy only' => [['sealed_for_requester' => $copy]];
        yield 'null second copy' => [['sealed_for_lender' => $copy, 'sealed_for_requester' => null]];
        yield 'not base64' => [['sealed_for_lender' => 'not base64!', 'sealed_for_requester' => $copy]];
        yield 'url-safe alphabet' => [['sealed_for_lender' => 'AA-_AA==', 'sealed_for_requester' => $copy]];
        yield 'too long' => [['sealed_for_lender' => str_repeat('A', DirectoryService::MAX_SEALED_BORROW_LENGTH + 4), 'sealed_for_requester' => $copy]];
        yield 'not a string' => [['sealed_for_lender' => ['AAAA'], 'sealed_for_requester' => $copy]];
        yield 'no book at all' => [[]];
    }

    /** @param array<string, mixed> $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusedBodies')]
    public function testMalformedBodiesAreRefusedWith400(array $body): void
    {
        $this->service->expects(self::never())->method('createSealedBorrowRequest');
        $this->service->expects(self::never())->method('createBorrowRequest');

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->post($body)->getStatusCode());
    }

    public function testUnexpectedFailureAnswersAFixedMessage(): void
    {
        $this->service->method('createBorrowRequest')->willThrowException(
            new \RuntimeException('SQLSTATE[22001]: value too long: (9782070360024, Secret Title)'),
        );

        $response = $this->post(['isbn' => '9782070360024', 'book_title' => 'Secret Title']);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        $body = (string) $response->getContent();
        self::assertStringNotContainsString('9782070360024', $body);
        self::assertStringNotContainsString('Secret Title', $body);
        self::assertStringNotContainsString('SQLSTATE', $body);
    }

    public function testPendingBoundAnswers403WithACode(): void
    {
        $this->service->method('createSealedBorrowRequest')->willThrowException(
            new BorrowRequestLimitException('Too many requests are waiting for an answer from this library.'),
        );

        $response = $this->post(['sealed_for_lender' => self::copy("\x01"), 'sealed_for_requester' => self::copy("\x02")]);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(BorrowRequestLimitException::CODE, self::decode($response)['code']);
    }

    public function testResolveAnswersTheLendersCopy(): void
    {
        $lenderCopy = self::copy("\x01");
        $requesterCopy = self::copy("\x02");
        $request = BorrowRequest::sealed(self::REQUESTER, self::LENDER, $lenderCopy, $requesterCopy);
        $this->service->method('resolveBorrowRequest')->willReturn($request->accept());

        $response = $this->controller()->resolveBorrowRequest(7, Request::create(
            '/api/directory/borrow/7',
            'PATCH',
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN],
            content: json_encode(['resolution' => 'accept'], JSON_THROW_ON_ERROR),
        ));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame($lenderCopy, self::decode($response)['sealed_payload']);
        self::assertStringNotContainsString($requesterCopy, (string) $response->getContent());
    }
}
