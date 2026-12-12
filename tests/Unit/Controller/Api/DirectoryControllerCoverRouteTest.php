<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Api;

use App\Controller\Api\DirectoryController;
use App\Entity\LibraryProfile;
use App\Repository\CoverBlockRepository;
use App\Repository\FollowRepository;
use App\Repository\LibraryProfileRepository;
use App\Service\CoverStorage;
use App\Service\DirectoryService;
use App\Service\HubEventLogger;
use App\Service\SidecarNotifier;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Freezes the identifier contract of the three cover routes.
 *
 * They gated the book id on `ctype_digit` alone, which was the whole contract
 * while clients keyed books by an integer row id. Clients moved to uuid primary
 * keys and kept naming cover files after the book id, so every custom cover was
 * answered 400 on upload, fetch and delete: owners saw a permanent "cover not
 * synced" badge, and the cover URLs their catalogs advertise pointed at a route
 * that refused to serve them. The cover GC had already been taught both shapes.
 *
 * Both generations therefore have to pass, and everything else has to keep
 * failing: both segments name a path component under the covers directory.
 *
 * Also freezes the two cover formats (ADR-077): a clear JPEG, and an encrypted
 * blob the hub stores and serves without ever decoding it. Same route, same
 * authentication, same cap, same block list, same file path for both.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class DirectoryControllerCoverRouteTest extends TestCase
{
    private const NODE_ID = '94df3033-4a30-4307-8b82-1c5941474b99';
    private const UUID_BOOK_ID = '019f09b8-4a66-703e-ac96-7054b37b83d0';
    private const WRITE_TOKEN = 'write-token';

    /** A minimal valid JPEG payload: the magic bytes the route checks, plus a body. */
    private const JPEG = "\xFF\xD8\xFF\xE0" . 'payload';

    /**
     * An encrypted cover as the hub sees it (ADR-077): the 4-byte magic, then
     * bytes it cannot read. The 0xFF 0xD8 0xFF inside proves the route looks
     * at the first bytes only.
     */
    private const ENCRYPTED = 'BGK1' . "\x00\x01\xFF\xD8\xFF" . 'opaque bytes';

    private string $baseDirectory;
    private string $coversDirectory;
    private string $stagingDirectory;

    protected function setUp(): void
    {
        $this->baseDirectory = sys_get_temp_dir() . '/bg-covers-' . bin2hex(random_bytes(6));
        $this->coversDirectory = $this->baseDirectory . '/covers';
        $this->stagingDirectory = $this->baseDirectory . '/cover-uploads';
        mkdir($this->coversDirectory, 0755, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->baseDirectory);
    }

    private static function removeTree(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::removeTree($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    private function coverPath(string $bookId = self::UUID_BOOK_ID): string
    {
        return $this->coversDirectory . '/' . self::NODE_ID . '/' . $bookId . '.jpg';
    }

    /**
     * @return list<string>
     */
    private static function entriesOf(string $dir): array
    {
        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    private function controller(
        bool $blocked = false,
        ?CoverBlockRepository $coverBlocks = null,
        ?HubEventLogger $eventLogger = null,
    ): DirectoryController {
        if ($coverBlocks === null) {
            $coverBlocks = $this->createStub(CoverBlockRepository::class);
            $coverBlocks->method('isBlocked')->willReturn($blocked);
        }

        $profile = new LibraryProfile(self::NODE_ID, self::WRITE_TOKEN, 'Test library');

        $directoryService = $this->createStub(DirectoryService::class);
        $directoryService->method('authenticate')->willReturn($profile);

        $controller = new DirectoryController(
            $directoryService,
            $this->createStub(LibraryProfileRepository::class),
            $this->createStub(FollowRepository::class),
            $this->createStub(Connection::class),
            $this->createStub(EntityManagerInterface::class),
            $eventLogger ?? $this->createStub(HubEventLogger::class),
            $this->createStub(SidecarNotifier::class),
            $coverBlocks,
            $this->coversDirectory,
            new CoverStorage($this->coversDirectory, $this->stagingDirectory),
        );
        // AbstractController::json() falls back to new JsonResponse() when the
        // container has no 'serializer' service, so an empty container
        // exercises the same code path as production.
        $controller->setContainer(new Container());

        return $controller;
    }

    private function authenticatedUpload(string $body = self::JPEG): Request
    {
        return Request::create(
            '/api/directory/' . self::NODE_ID . '/covers/' . self::UUID_BOOK_ID,
            'POST',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . self::WRITE_TOKEN],
            $body,
        );
    }

    public function testUploadAcceptsAUuidBookId(): void
    {
        $response = $this->controller()->uploadCover(
            self::NODE_ID,
            self::UUID_BOOK_ID,
            $this->authenticatedUpload(),
        );

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertFileExists(
            $this->coversDirectory . '/' . self::NODE_ID . '/' . self::UUID_BOOK_ID . '.jpg',
        );
    }

    public function testUploadStillAcceptsAnIntegerBookId(): void
    {
        $request = Request::create(
            '/api/directory/' . self::NODE_ID . '/covers/42',
            'POST',
            [],
            [],
            [],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . self::WRITE_TOKEN],
            self::JPEG,
        );

        $response = $this->controller()->uploadCover(self::NODE_ID, '42', $request);

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertFileExists($this->coversDirectory . '/' . self::NODE_ID . '/42.jpg');
    }

    /**
     * A cover taken down at a rights holder's request is answered exactly as a
     * stored one, so the owner's app records it as synced: an error would turn
     * into a permanent "cover not synced" badge and a retry on every launch.
     */
    public function testUploadToABlockedCoverIsAcknowledgedButNotStored(): void
    {
        $controller = $this->controller(blocked: true);

        $response = $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload());

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertSame(['status' => 'ok'], json_decode((string) $response->getContent(), true));
        self::assertFileDoesNotExist(
            $this->coversDirectory . '/' . self::NODE_ID . '/' . self::UUID_BOOK_ID . '.jpg',
        );
        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $controller->getCover(self::NODE_ID, self::UUID_BOOK_ID)->getStatusCode(),
        );
    }

    /**
     * A block landing while an upload is in flight: the upload checked
     * before the block existed, the block found no file to delete, then the
     * upload wrote. The second check after writing must remove it.
     */
    public function testABlockLandingDuringTheUploadLeavesNoFile(): void
    {
        $coverBlocks = $this->createMock(CoverBlockRepository::class);
        $coverBlocks->method('isBlocked')->willReturnOnConsecutiveCalls(false, true);

        $response = $this->controller(coverBlocks: $coverBlocks)
            ->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload());

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertFileDoesNotExist(
            $this->coversDirectory . '/' . self::NODE_ID . '/' . self::UUID_BOOK_ID . '.jpg',
        );
    }

    public function testUploadStillRefusesAnotherLibrarysNodeId(): void
    {
        $otherNode = '0b6a3f4e-7d1c-4c2e-9a8b-2f5e6d7c8b9a';

        $response = $this->controller()->uploadCover($otherNode, self::UUID_BOOK_ID, $this->authenticatedUpload());

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertDirectoryDoesNotExist($this->coversDirectory . '/' . $otherNode);
    }

    public function testUploadStillRefusesACoverOver100Kb(): void
    {
        $body = self::JPEG . str_repeat('x', 102400);

        $response = $this->controller()->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload($body));

        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $response->getStatusCode());
    }

    public function testUploadStillRequiresAJpeg(): void
    {
        $response = $this->controller()->uploadCover(
            self::NODE_ID,
            self::UUID_BOOK_ID,
            $this->authenticatedUpload("\x89PNG\r\n"),
        );

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testFetchAcceptsAUuidBookId(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload());

        $response = $controller->getCover(self::NODE_ID, self::UUID_BOOK_ID);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::JPEG, $response->getContent());
    }

    public function testDeleteAcceptsAUuidBookId(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload());

        $response = $controller->deleteCover(
            self::NODE_ID,
            self::UUID_BOOK_ID,
            $this->authenticatedUpload(),
        );

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertFileDoesNotExist(
            $this->coversDirectory . '/' . self::NODE_ID . '/' . self::UUID_BOOK_ID . '.jpg',
        );
    }

    // -------------------------------------------------------------------------
    // Encrypted covers (ADR-077)
    // -------------------------------------------------------------------------

    public function testUploadAcceptsAnEncryptedCoverAndStoresItUnchanged(): void
    {
        $response = $this->controller()->uploadCover(
            self::NODE_ID,
            self::UUID_BOOK_ID,
            $this->authenticatedUpload(self::ENCRYPTED),
        );

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        // Same path as a clear cover: the GC, the prune, the profile deletion
        // and the takedown find the file without knowing its format.
        self::assertFileExists($this->coverPath());
        self::assertSame(self::ENCRYPTED, file_get_contents($this->coverPath()));
    }

    public function testAnEncryptedCoverIsServedAsOpaqueBytes(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        $response = $controller->getCover(self::NODE_ID, self::UUID_BOOK_ID);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::ENCRYPTED, $response->getContent());
        self::assertSame((string) strlen(self::ENCRYPTED), $response->headers->get('Content-Length'));
        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        // A cache placed in front of the hub must not serve the blob of an
        // older key after a rotation: the address does not change with the key.
        self::assertTrue($response->headers->hasCacheControlDirective('no-cache'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('max-age'));
    }

    public function testAClearCoverIsStillServedAsAJpeg(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload());

        $response = $controller->getCover(self::NODE_ID, self::UUID_BOOK_ID);

        self::assertSame(self::JPEG, $response->getContent());
        self::assertSame((string) strlen(self::JPEG), $response->headers->get('Content-Length'));
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertFalse($response->headers->has('X-Content-Type-Options'));
        self::assertStringContainsString('inline', (string) $response->headers->get('Content-Disposition'));
        self::assertNotNull($response->getLastModified());
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertSame('86400', $response->headers->getCacheControlDirective('max-age'));
    }

    /**
     * The answer is built from one read of the file: its type, its length
     * and its body describe the same bytes. A cover replaced, or withdrawn,
     * once the answer is built changes nothing to it. Reading the format
     * first and streaming the file afterwards would let a replacement in
     * between send an encrypted blob labelled as a cacheable JPEG, or a body
     * cut at the previous file's length.
     */
    public function testAnAnswerBuiltBeforeAReplacementStillDescribesTheBytesItCarries(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::JPEG));

        $response = $controller->getCover(self::NODE_ID, self::UUID_BOOK_ID);
        $longer = 'BGK1' . str_repeat('x', 500);
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload($longer));
        $response->prepare(Request::create('/api/directory/' . self::NODE_ID . '/covers/' . self::UUID_BOOK_ID));

        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame((string) strlen(self::JPEG), $response->headers->get('Content-Length'));
        self::assertSame(self::JPEG, $response->getContent());

        // And the other way round, with the file withdrawn in between.
        $encrypted = $controller->getCover(self::NODE_ID, self::UUID_BOOK_ID);
        unlink($this->coverPath());
        $encrypted->prepare(Request::create('/api/directory/' . self::NODE_ID . '/covers/' . self::UUID_BOOK_ID));

        self::assertSame('application/octet-stream', $encrypted->headers->get('Content-Type'));
        self::assertSame('nosniff', $encrypted->headers->get('X-Content-Type-Options'));
        self::assertSame((string) strlen($longer), $encrypted->headers->get('Content-Length'));
        self::assertSame($longer, $encrypted->getContent());
    }

    /**
     * One cap for both formats: an encrypted cover weighs 48 bytes more than
     * its image, and the cap was not raised for it.
     */
    public function testAnEncryptedCoverAtTheCapIsAcceptedAndOneByteOverIsRefused(): void
    {
        $atCap = 'BGK1' . str_repeat('x', 102400 - 4);

        $accepted = $this->controller()->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload($atCap));
        self::assertSame(Response::HTTP_CREATED, $accepted->getStatusCode());
        self::assertSame(102400, filesize($this->coverPath()));

        $refused = $this->controller()->uploadCover(self::NODE_ID, '42', $this->authenticatedUpload($atCap . 'x'));
        self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $refused->getStatusCode());
        self::assertFileDoesNotExist($this->coverPath('42'));
    }

    public function testAnEncryptedUploadToABlockedCoverIsAcknowledgedButNotStored(): void
    {
        // Asked once: a blocked cover is turned away before anything is
        // written, not written and then removed by the check after the write.
        $coverBlocks = $this->createMock(CoverBlockRepository::class);
        $coverBlocks->expects($this->once())->method('isBlocked')->willReturn(true);
        $controller = $this->controller(coverBlocks: $coverBlocks);

        $response = $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertSame(['status' => 'ok'], json_decode((string) $response->getContent(), true));
        self::assertFileDoesNotExist($this->coverPath());
        self::assertSame([], self::entriesOf($this->stagingDirectory));
    }

    /**
     * Same race as for a clear cover, on the atomic path: the block is read
     * again once the file is in place, so a takedown that landed during the
     * write is not undone.
     */
    public function testABlockLandingDuringAnEncryptedUploadLeavesNoFile(): void
    {
        $coverBlocks = $this->createMock(CoverBlockRepository::class);
        $coverBlocks->expects($this->exactly(2))
            ->method('isBlocked')
            ->willReturnOnConsecutiveCalls(false, true);

        $response = $this->controller(coverBlocks: $coverBlocks)
            ->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertFileDoesNotExist($this->coverPath());
    }

    /**
     * The block list compares ids in lowercase while the file is named after
     * the id as sent: the file removed after the write is the one just
     * written, whatever its case.
     */
    public function testABlockLandingDuringAnUploadUnderAnUppercaseIdLeavesNoFile(): void
    {
        $upper = strtoupper(self::UUID_BOOK_ID);
        $coverBlocks = $this->createMock(CoverBlockRepository::class);
        $coverBlocks->method('isBlocked')->willReturnOnConsecutiveCalls(false, true);

        $response = $this->controller(coverBlocks: $coverBlocks)
            ->uploadCover(self::NODE_ID, $upper, $this->authenticatedUpload(self::ENCRYPTED));

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        self::assertSame([], self::entriesOf($this->coversDirectory . '/' . self::NODE_ID));
    }

    public function testAnEncryptedUploadStillRefusesAnotherLibrarysNodeId(): void
    {
        $otherNode = '0b6a3f4e-7d1c-4c2e-9a8b-2f5e6d7c8b9a';

        $response = $this->controller()->uploadCover(
            $otherNode,
            self::UUID_BOOK_ID,
            $this->authenticatedUpload(self::ENCRYPTED),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertDirectoryDoesNotExist($this->coversDirectory . '/' . $otherNode);
    }

    public function testAnEncryptedUploadStillRequiresTheWriteToken(): void
    {
        $directoryService = $this->createStub(DirectoryService::class);
        $directoryService->method('authenticate')->willReturn(null);
        $controller = new DirectoryController(
            $directoryService,
            $this->createStub(LibraryProfileRepository::class),
            $this->createStub(FollowRepository::class),
            $this->createStub(Connection::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(HubEventLogger::class),
            $this->createStub(SidecarNotifier::class),
            $this->createStub(CoverBlockRepository::class),
            $this->coversDirectory,
            new CoverStorage($this->coversDirectory, $this->stagingDirectory),
        );
        $controller->setContainer(new Container());

        $response = $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertFileDoesNotExist($this->coverPath());
    }

    /**
     * The magic is exact: four bytes, this case, at offset zero.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function bodiesOfNoKnownFormat(): iterable
    {
        yield 'png' => ["\x89PNG\r\n\x1a\n"];
        yield 'truncated magic' => ['BGK'];
        yield 'lowercase magic' => ['bgk1' . 'opaque bytes'];
        yield 'another version of the magic' => ['BGK2' . 'opaque bytes'];
        yield 'catalog magic' => ['BGC1' . 'opaque bytes'];
        yield 'magic not at the start' => [' BGK1' . 'opaque bytes'];
        yield 'two jpeg bytes' => ["\xFF\xD8"];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bodiesOfNoKnownFormat')]
    public function testUploadRefusesABodyThatIsNeitherAJpegNorAnEncryptedCover(string $body): void
    {
        $response = $this->controller()->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload($body));

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertFileDoesNotExist($this->coverPath());
    }

    public function testDeleteRemovesAnEncryptedCover(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        $response = $controller->deleteCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload());

        self::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        self::assertFileDoesNotExist($this->coverPath());
    }

    // -------------------------------------------------------------------------
    // Atomic replacement (ADR-077)
    // -------------------------------------------------------------------------

    /**
     * A reader that fetches while the owner re-sends must get a whole file,
     * the old one or the new one. A truncated encrypted blob fails
     * authentication, where a truncated JPEG used to display. The handle
     * opened before the upload stands for that reader: it must still read
     * the previous cover in full, which holds only if the new one was put in
     * place by a rename and not written over the same file.
     */
    public function testAReaderThatOpenedTheCoverBeforeAReplacementStillReadsItWhole(): void
    {
        $controller = $this->controller();
        $previous = 'BGK1' . str_repeat('a', 4096);
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload($previous));

        $reader = fopen($this->coverPath(), 'rb');
        self::assertIsResource($reader);
        try {
            $response = $controller->uploadCover(
                self::NODE_ID,
                self::UUID_BOOK_ID,
                $this->authenticatedUpload('BGK1' . str_repeat('b', 64)),
            );

            self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
            self::assertSame($previous, stream_get_contents($reader));
        } finally {
            fclose($reader);
        }
        self::assertSame('BGK1' . str_repeat('b', 64), file_get_contents($this->coverPath()));
    }

    /**
     * The temporary file lives in the hub-level staging directory, never in
     * the library's cover directory, and nothing of it is left once the
     * cover is in place.
     */
    public function testAnUploadLeavesOnlyTheCoverBehind(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        // Creating the temporary file and renaming it away are what touch
        // the staging directory's modification time.
        $longAgo = (int) strtotime('2026-01-01 00:00:00');
        touch($this->stagingDirectory, $longAgo);
        clearstatcache();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::JPEG));

        clearstatcache();
        self::assertGreaterThan($longAgo, filemtime($this->stagingDirectory));
        self::assertSame([self::UUID_BOOK_ID . '.jpg'], self::entriesOf($this->coversDirectory . '/' . self::NODE_ID));
        self::assertSame([], self::entriesOf($this->stagingDirectory));
        self::assertSame(['cover-uploads', 'covers'], self::entriesOf($this->baseDirectory));
        self::assertSame([self::NODE_ID], self::entriesOf($this->coversDirectory));
    }

    /**
     * A cover that could not be put in place is not acknowledged: the app
     * then shows the upload as failed and sends it again, instead of
     * believing the hub holds it. The cover already stored is left as it was.
     */
    public function testAnUploadThatCannotBeStoredIsNotAcknowledgedAndKeepsThePreviousCover(): void
    {
        $controller = $this->controller();
        $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::JPEG));

        // The staging directory cannot be used: a file sits at its path.
        self::removeTree($this->stagingDirectory);
        file_put_contents($this->stagingDirectory, 'not a directory');

        // Left in the event log: a hub that can no longer store covers
        // would otherwise fail every upload without showing it anywhere.
        $logger = $this->createMock(HubEventLogger::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('directory', 'cover store failed', [
                'node_id' => substr(self::NODE_ID, 0, 12),
                'size' => strlen(self::ENCRYPTED),
            ]);
        $controller = $this->controller(eventLogger: $logger);

        $response = $controller->uploadCover(self::NODE_ID, self::UUID_BOOK_ID, $this->authenticatedUpload(self::ENCRYPTED));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(self::JPEG, file_get_contents($this->coverPath()));
        self::assertSame([self::UUID_BOOK_ID . '.jpg'], self::entriesOf($this->coversDirectory . '/' . self::NODE_ID));
    }

    /**
     * A uuid that reaches the route must be the canonical shape, and anything
     * that could climb out of the covers directory stays refused. The guard is
     * what lets both segments be joined onto a path.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function rejectedTargets(): iterable
    {
        yield 'traversal book id' => [self::NODE_ID, '..'];
        yield 'separator in book id' => [self::NODE_ID, 'a/b'];
        yield 'truncated uuid' => [self::NODE_ID, '019f09b8-4a66-703e-ac96'];
        yield 'uuid with a non-hex char' => [self::NODE_ID, '019f09b8-4a66-703e-ac96-7054b37b83dz'];
        yield 'empty book id' => [self::NODE_ID, ''];
        yield 'traversal node id' => ['..', self::UUID_BOOK_ID];
        yield 'empty node id' => ['', self::UUID_BOOK_ID];
        yield 'integer book id longer than the block key' => [self::NODE_ID, str_repeat('9', 65)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedTargets')]
    public function testRejectsUnusableTargets(string $nodeId, string $bookId): void
    {
        $upload = $this->controller()->uploadCover($nodeId, $bookId, $this->authenticatedUpload());
        self::assertSame(Response::HTTP_BAD_REQUEST, $upload->getStatusCode());

        $fetch = $this->controller()->getCover($nodeId, $bookId);
        self::assertSame(Response::HTTP_BAD_REQUEST, $fetch->getStatusCode());

        $delete = $this->controller()->deleteCover($nodeId, $bookId, $this->authenticatedUpload());
        self::assertSame(Response::HTTP_BAD_REQUEST, $delete->getStatusCode());
    }
}
