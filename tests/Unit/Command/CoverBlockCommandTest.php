<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\CoverBlockCommand;
use App\Service\CoverTakedownService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The console fallback of the back office takedown page. What a block does
 * (record, delete the file, audit) is frozen in CoverTakedownServiceTest;
 * here only the command's contract: it delegates, reports what happened,
 * and refuses malformed ids before reaching the service.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class CoverBlockCommandTest extends TestCase
{
    private const NODE_ID = '94df3033-4a30-4307-8b82-1c5941474b99';
    private const BOOK_ID = '019f09b8-4a66-703e-ac96-7054b37b83d0';

    private function tester(CoverTakedownService $takedowns): CommandTester
    {
        return new CommandTester(new CoverBlockCommand($takedowns));
    }

    public function testAddBlocksWithTheReasonAndReportsTheDeletedFile(): void
    {
        $takedowns = $this->createMock(CoverTakedownService::class);
        $takedowns->expects($this->once())
            ->method('block')
            ->with(self::NODE_ID, self::BOOK_ID, 'publisher request 2026-11-17')
            ->willReturn(['created' => true, 'file_deleted' => true]);

        $tester = $this->tester($takedowns);
        $status = $tester->execute([
            'action' => 'add',
            'nodeId' => self::NODE_ID,
            'bookId' => self::BOOK_ID,
            '--reason' => 'publisher request 2026-11-17',
        ]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Blocked', $tester->getDisplay());
        self::assertStringContainsString('file deleted', $tester->getDisplay());
    }

    public function testAddReportsAnExistingBlockWithNoFile(): void
    {
        $takedowns = $this->createStub(CoverTakedownService::class);
        $takedowns->method('block')->willReturn(['created' => false, 'file_deleted' => false]);

        $tester = $this->tester($takedowns);
        $status = $tester->execute(['action' => 'add', 'nodeId' => self::NODE_ID, 'bookId' => self::BOOK_ID]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Already blocked', $tester->getDisplay());
        self::assertStringContainsString('no file stored', $tester->getDisplay());
    }

    public function testRemoveLiftsTheBlock(): void
    {
        $takedowns = $this->createMock(CoverTakedownService::class);
        $takedowns->expects($this->once())
            ->method('unblock')
            ->with(self::NODE_ID, self::BOOK_ID)
            ->willReturn(true);
        $takedowns->expects($this->never())->method('block');

        $status = $this->tester($takedowns)->execute([
            'action' => 'remove',
            'nodeId' => self::NODE_ID,
            'bookId' => self::BOOK_ID,
        ]);

        self::assertSame(Command::SUCCESS, $status);
    }

    public function testRemoveOfAnUnblockedCoverFails(): void
    {
        $takedowns = $this->createStub(CoverTakedownService::class);
        $takedowns->method('unblock')->willReturn(false);

        $status = $this->tester($takedowns)->execute([
            'action' => 'remove',
            'nodeId' => self::NODE_ID,
            'bookId' => self::BOOK_ID,
        ]);

        self::assertSame(Command::FAILURE, $status);
    }

    public function testListPrintsEveryBlock(): void
    {
        $takedowns = $this->createStub(CoverTakedownService::class);
        $takedowns->method('blocks')->willReturn([[
            'node_id' => self::NODE_ID,
            'book_id' => self::BOOK_ID,
            'reason' => 'publisher request',
            'created_at' => '2026-11-17 10:00:00',
        ]]);

        $tester = $this->tester($takedowns);
        $status = $tester->execute(['action' => 'list']);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString(self::BOOK_ID, $tester->getDisplay());
        self::assertStringContainsString('publisher request', $tester->getDisplay());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function rejectedTargets(): iterable
    {
        yield 'traversal node id' => ['..', self::BOOK_ID];
        yield 'separator in node id' => ['a/b', self::BOOK_ID];
        yield 'traversal book id' => [self::NODE_ID, '..'];
        yield 'not a book id shape' => [self::NODE_ID, 'cover'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedTargets')]
    public function testRejectsUnusableTargets(string $nodeId, string $bookId): void
    {
        $takedowns = $this->createMock(CoverTakedownService::class);
        $takedowns->expects($this->never())->method('block');

        $status = $this->tester($takedowns)->execute([
            'action' => 'add',
            'nodeId' => $nodeId,
            'bookId' => $bookId,
        ]);

        self::assertSame(Command::INVALID, $status);
    }

    public function testRejectsAnUnknownAction(): void
    {
        $status = $this->tester($this->createStub(CoverTakedownService::class))->execute([
            'action' => 'purge',
            'nodeId' => self::NODE_ID,
            'bookId' => self::BOOK_ID,
        ]);

        self::assertSame(Command::INVALID, $status);
    }
}
