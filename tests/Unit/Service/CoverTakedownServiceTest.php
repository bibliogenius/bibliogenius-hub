<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Repository\CoverBlockRepository;
use App\Service\CoverTakedownService;
use App\Service\HubEventLogger;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Freezes what the takedown lookup may reveal and what a block does.
 *
 * The ISBN search reads every clear catalog, so it would answer "which
 * libraries own this book" if left open. It therefore only returns libraries
 * whose cover for that book is actually stored on the hub: exactly the set a
 * takedown can act on. A block deletes the stored file, and is audited.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class CoverTakedownServiceTest extends TestCase
{
    private const NODE_A = '94df3033-4a30-4307-8b82-1c5941474b99';
    private const NODE_B = '0b6a3f4e-7d1c-4c2e-9a8b-2f5e6d7c8b9a';
    private const BOOK_UUID = '019f09b8-4a66-703e-ac96-7054b37b83d0';
    private const OTHER_UUID = '019f09b8-4a66-703e-ac96-7054b37b83d1';

    private string $coversDirectory;

    protected function setUp(): void
    {
        $this->coversDirectory = sys_get_temp_dir() . '/bg-takedown-' . bin2hex(random_bytes(6));
        mkdir($this->coversDirectory, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->coversDirectory . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->coversDirectory . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            rmdir($dir);
        }
        rmdir($this->coversDirectory);
    }

    private function storeCover(string $nodeId, string $bookId): string
    {
        $dir = $this->coversDirectory . '/' . $nodeId;
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir . '/' . $bookId . '.jpg';
        file_put_contents($path, "\xFF\xD8\xFF");

        return $path;
    }

    /**
     * @param list<array{node_id: string, display_name: string, catalog_payload: string}> $catalogs
     */
    private function service(
        array $catalogs = [],
        ?CoverBlockRepository $blocks = null,
        ?HubEventLogger $logger = null,
        string|false $displayName = false,
    ): CoverTakedownService {
        $conn = $this->createStub(Connection::class);
        $conn->method('iterateAssociative')->willReturn(new \ArrayIterator($catalogs));
        $conn->method('fetchOne')->willReturn($displayName);

        return new CoverTakedownService(
            $conn,
            $blocks ?? $this->createStub(CoverBlockRepository::class),
            $logger ?? $this->createStub(HubEventLogger::class),
            $this->coversDirectory,
        );
    }

    public function testIsbnSearchReturnsOnlyLibrariesWithAStoredCover(): void
    {
        $this->storeCover(self::NODE_A, self::BOOK_UUID);

        $result = $this->service([
            [
                'node_id' => self::NODE_A,
                'display_name' => 'Library A',
                'catalog_payload' => json_encode([
                    ['isbn' => '978-2-07-036822-8', 'book_uuid' => self::BOOK_UUID, 'title' => 'The Book'],
                    ['isbn' => '9782070360024', 'book_uuid' => self::OTHER_UUID, 'title' => 'Another'],
                ]),
            ],
            [
                // Owns the same book but the hub stores no cover for it:
                // must not be revealed.
                'node_id' => self::NODE_B,
                'display_name' => 'Library B',
                'catalog_payload' => json_encode([
                    ['isbn' => '9782070368228', 'book_uuid' => self::OTHER_UUID, 'title' => 'The Book'],
                ]),
            ],
        ])->search('9782070368228');

        self::assertSame('isbn', $result['kind']);
        self::assertCount(1, $result['matches']);
        self::assertSame(self::NODE_A, $result['matches'][0]['node_id']);
        self::assertSame(self::BOOK_UUID, $result['matches'][0]['book_id']);
        self::assertSame('Library A', $result['matches'][0]['library']);
        self::assertSame('The Book', $result['matches'][0]['title']);
    }

    public function testIsbn10AndIsbn13NameTheSameBook(): void
    {
        $this->storeCover(self::NODE_A, '42');

        $result = $this->service([[
            'node_id' => self::NODE_A,
            'display_name' => 'Library A',
            // Pre-uuid client: integer book id, ISBN-10 in the catalog.
            'catalog_payload' => json_encode([['isbn' => '2-07-036822-X', 'book_id' => 42, 'title' => 'Old']]),
        ]])->search('978-2-07-036822-8');

        self::assertCount(1, $result['matches']);
        self::assertSame('42', $result['matches'][0]['book_id']);
    }

    public function testMalformedCatalogsAreSkipped(): void
    {
        $result = $this->service([
            ['node_id' => self::NODE_A, 'display_name' => 'A', 'catalog_payload' => '{not json'],
            ['node_id' => self::NODE_B, 'display_name' => 'B', 'catalog_payload' => '"a string"'],
        ])->search('9782070368228');

        self::assertSame('isbn', $result['kind']);
        self::assertSame([], $result['matches']);
    }

    public function testCoverUrlNamesItsTargetDirectly(): void
    {
        $this->storeCover(self::NODE_A, self::BOOK_UUID);

        $result = $this->service(displayName: 'Library A')->search(
            'https://hub.example/api/directory/' . self::NODE_A . '/covers/' . self::BOOK_UUID . '?x=1',
        );

        self::assertSame('url', $result['kind']);
        self::assertCount(1, $result['matches']);
        self::assertSame(self::NODE_A, $result['matches'][0]['node_id']);
        self::assertSame(self::BOOK_UUID, $result['matches'][0]['book_id']);
        self::assertSame('Library A', $result['matches'][0]['library']);
        self::assertTrue($result['matches'][0]['stored']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unusableQueries(): iterable
    {
        yield 'free text' => ['the stranger'];
        yield 'traversal in url' => ['/api/directory/../covers/42'];
        yield 'short number' => ['12345'];
        yield 'empty' => ['   '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableQueries')]
    public function testUnusableQueriesFindNothing(string $query): void
    {
        $result = $this->service()->search($query);

        self::assertSame('invalid', $result['kind']);
        self::assertSame([], $result['matches']);
    }

    public function testBlockRecordsDeletesAndAudits(): void
    {
        $path = $this->storeCover(self::NODE_A, self::BOOK_UUID);

        $blocks = $this->createMock(CoverBlockRepository::class);
        $blocks->expects($this->once())
            ->method('add')
            ->with(self::NODE_A, self::BOOK_UUID, 'publisher, 2026-11-17')
            ->willReturn(true);
        $logger = $this->createMock(HubEventLogger::class);
        $logger->expects($this->once())
            ->method('audit')
            ->with('admin', 'cover_blocked', ['node_id' => self::NODE_A, 'book_id' => self::BOOK_UUID]);

        $outcome = $this->service(blocks: $blocks, logger: $logger)
            ->block(self::NODE_A, self::BOOK_UUID, '  publisher, 2026-11-17  ');

        self::assertSame(['created' => true, 'file_deleted' => true], $outcome);
        self::assertFileDoesNotExist($path);
    }

    public function testBlockDeletesTheFileEvenWhenAlreadyBlocked(): void
    {
        $path = $this->storeCover(self::NODE_A, self::BOOK_UUID);
        $blocks = $this->createStub(CoverBlockRepository::class);
        $blocks->method('add')->willReturn(false);

        $outcome = $this->service(blocks: $blocks)->block(self::NODE_A, self::BOOK_UUID, null);

        self::assertSame(['created' => false, 'file_deleted' => true], $outcome);
        self::assertFileDoesNotExist($path);
    }

    public function testBlockDeletesAStoredFileWhateverItsCase(): void
    {
        $upperPath = $this->storeCover(self::NODE_A, strtoupper(self::BOOK_UUID));
        $blocks = $this->createStub(CoverBlockRepository::class);
        $blocks->method('add')->willReturn(true);

        $outcome = $this->service(blocks: $blocks)->block(self::NODE_A, self::BOOK_UUID, null);

        self::assertTrue($outcome['file_deleted']);
        self::assertFileDoesNotExist($upperPath);
    }

    public function testBlockRefusesAnUnusableTarget(): void
    {
        $blocks = $this->createMock(CoverBlockRepository::class);
        $blocks->expects($this->never())->method('add');

        $this->expectException(\InvalidArgumentException::class);
        $this->service(blocks: $blocks)->block('..', self::BOOK_UUID, null);
    }

    public function testUnblockLiftsAndAudits(): void
    {
        $blocks = $this->createStub(CoverBlockRepository::class);
        $blocks->method('remove')->willReturn(true);
        $logger = $this->createMock(HubEventLogger::class);
        $logger->expects($this->once())
            ->method('audit')
            ->with('admin', 'cover_unblocked', ['node_id' => self::NODE_A, 'book_id' => self::BOOK_UUID]);

        self::assertTrue($this->service(blocks: $blocks, logger: $logger)->unblock(self::NODE_A, self::BOOK_UUID));
    }
}
