<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\CoverStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Freezes how a cover file is put in place and how the hub tells the two
 * formats apart (ADR-077).
 *
 * A cover is written to a hub-level staging directory, then renamed over the
 * stored one, so a reader never fetches half a file. That directory must sit
 * outside the covers directory: every entry of the covers directory is a
 * library's node id to the cleaners, and a leftover inside a library's own
 * directory would be listed by none of them and would block its removal.
 * Leftovers of a crashed upload are swept by age by the nightly prune.
 */
final class CoverStorageTest extends TestCase
{
    private const NODE_ID = '94df3033-4a30-4307-8b82-1c5941474b99';
    private const BOOK_ID = '019f09b8-4a66-703e-ac96-7054b37b83d0';
    private const NOW = '2026-12-12 03:00:00';

    private string $baseDirectory;
    private string $coversDirectory;
    private string $stagingDirectory;

    protected function setUp(): void
    {
        $this->baseDirectory = sys_get_temp_dir() . '/bg-cover-storage-' . bin2hex(random_bytes(6));
        $this->coversDirectory = $this->baseDirectory . '/covers';
        $this->stagingDirectory = $this->baseDirectory . '/cover-uploads';
        mkdir($this->baseDirectory, 0755, true);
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

    private function storage(): CoverStorage
    {
        return new CoverStorage($this->coversDirectory, $this->stagingDirectory);
    }

    private function coverPath(): string
    {
        return $this->coversDirectory . '/' . self::NODE_ID . '/' . self::BOOK_ID . '.jpg';
    }

    private function putLeftover(string $name, string $modifiedAt): string
    {
        if (!is_dir($this->stagingDirectory)) {
            mkdir($this->stagingDirectory, 0755, true);
        }
        $path = $this->stagingDirectory . '/' . $name;
        file_put_contents($path, 'half a cover');
        touch($path, (int) strtotime($modifiedAt));

        return $path;
    }

    // -------------------------------------------------------------------------
    // Formats
    // -------------------------------------------------------------------------

    public function testTellsTheTwoFormatsApartOnTheFirstBytes(): void
    {
        self::assertTrue(CoverStorage::isJpeg("\xFF\xD8\xFF\xE0rest"));
        self::assertFalse(CoverStorage::isEncrypted("\xFF\xD8\xFF\xE0rest"));

        self::assertTrue(CoverStorage::isEncrypted('BGK1rest'));
        self::assertTrue(CoverStorage::isEncrypted('BGK1'));
        self::assertFalse(CoverStorage::isJpeg('BGK1rest'));

        foreach (['', 'BGK', 'bgk1rest', 'BGK2rest', 'BGC1rest', ' BGK1rest', "\xFF\xD8", "\x89PNG"] as $other) {
            self::assertFalse(CoverStorage::isEncrypted($other), bin2hex($other));
            self::assertFalse(CoverStorage::isJpeg($other), bin2hex($other));
        }
    }

    public function testReadsTheFormatOfAStoredFileFromItsFirstBytes(): void
    {
        $encrypted = $this->baseDirectory . '/encrypted';
        $clear = $this->baseDirectory . '/clear';
        $short = $this->baseDirectory . '/short';
        file_put_contents($encrypted, 'BGK1' . str_repeat('x', 100));
        file_put_contents($clear, "\xFF\xD8\xFF\xE0" . 'BGK1');
        file_put_contents($short, 'BG');

        self::assertTrue(CoverStorage::isEncryptedFile($encrypted));
        self::assertFalse(CoverStorage::isEncryptedFile($clear));
        self::assertFalse(CoverStorage::isEncryptedFile($short));
        self::assertFalse(CoverStorage::isEncryptedFile($this->baseDirectory . '/missing'));
        self::assertFalse(CoverStorage::isEncryptedFile($this->baseDirectory));
    }

    public function testReadsAStoredCoverWithItsModificationTime(): void
    {
        $path = $this->baseDirectory . '/cover';
        file_put_contents($path, 'BGK1bytes');
        touch($path, (int) strtotime('2026-12-01 10:00:00'));

        self::assertSame(
            ['bytes' => 'BGK1bytes', 'modified_at' => (int) strtotime('2026-12-01 10:00:00')],
            CoverStorage::read($path),
        );
    }

    public function testReadsNothingWhereThereIsNoFile(): void
    {
        self::assertNull(CoverStorage::read($this->baseDirectory . '/missing'));
        // A directory opens without error and reads as empty: it is not a cover.
        self::assertNull(CoverStorage::read($this->baseDirectory));
    }

    // -------------------------------------------------------------------------
    // Putting a cover in place
    // -------------------------------------------------------------------------

    public function testPutsACoverInPlaceAndLeavesNothingInStaging(): void
    {
        self::assertTrue($this->storage()->replace(self::NODE_ID, self::BOOK_ID, 'BGK1first'));
        self::assertTrue($this->storage()->replace(self::NODE_ID, self::BOOK_ID, 'BGK1second'));

        self::assertSame('BGK1second', file_get_contents($this->coverPath()));
        self::assertSame(['.', '..'], scandir($this->stagingDirectory));
        self::assertSame(['.', '..', self::BOOK_ID . '.jpg'], scandir($this->coversDirectory . '/' . self::NODE_ID));
    }

    /**
     * The temporary file goes through the hub-level staging directory, not
     * through the library's own cover directory: creating and renaming it
     * away are what touch the staging directory's modification time.
     */
    public function testTheTemporaryFileIsWrittenInTheStagingDirectory(): void
    {
        mkdir($this->stagingDirectory, 0755, true);
        $longAgo = (int) strtotime('2026-01-01 00:00:00');
        touch($this->stagingDirectory, $longAgo);
        clearstatcache();
        self::assertSame($longAgo, filemtime($this->stagingDirectory));

        self::assertTrue($this->storage()->replace(self::NODE_ID, self::BOOK_ID, 'BGK1bytes'));

        clearstatcache();
        self::assertGreaterThan($longAgo, filemtime($this->stagingDirectory));
        self::assertSame(['.', '..'], scandir($this->stagingDirectory));
    }

    /**
     * The new cover takes the place of the old one in a single step: the
     * stored file is a new file, not the old one written over.
     */
    public function testAReplacementIsANewFileNotAnOverwrite(): void
    {
        $storage = $this->storage();
        $storage->replace(self::NODE_ID, self::BOOK_ID, 'BGK1' . str_repeat('a', 4096));
        $reader = fopen($this->coverPath(), 'rb');
        self::assertIsResource($reader);

        try {
            self::assertTrue($storage->replace(self::NODE_ID, self::BOOK_ID, 'BGK1new'));
            self::assertSame('BGK1' . str_repeat('a', 4096), stream_get_contents($reader));
        } finally {
            fclose($reader);
        }
    }

    public function testACoverThatCannotBeStagedIsReportedAndThePreviousOneKept(): void
    {
        $storage = $this->storage();
        $storage->replace(self::NODE_ID, self::BOOK_ID, 'BGK1previous');
        self::removeTree($this->stagingDirectory);
        file_put_contents($this->stagingDirectory, 'not a directory');

        self::assertFalse($storage->replace(self::NODE_ID, self::BOOK_ID, 'BGK1new'));
        self::assertSame('BGK1previous', file_get_contents($this->coverPath()));
        self::assertSame(['.', '..', self::BOOK_ID . '.jpg'], scandir($this->coversDirectory . '/' . self::NODE_ID));
    }

    /**
     * Both ids become path components. The routes check them first; the
     * storage refuses them again so that no other caller can write outside
     * the covers directory, or into the staging directory through a node id.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function unusableTargets(): iterable
    {
        yield 'parent as node id' => ['..', self::BOOK_ID];
        yield 'staging directory reached through the node id' => ['../cover-uploads', self::BOOK_ID];
        yield 'separator in node id' => ['a/b', self::BOOK_ID];
        yield 'empty node id' => ['', self::BOOK_ID];
        yield 'traversal book id' => [self::NODE_ID, '..'];
        yield 'free-form book id' => [self::NODE_ID, 'cover'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableTargets')]
    public function testRefusesATargetThatIsNotACover(string $nodeId, string $bookId): void
    {
        mkdir($this->stagingDirectory, 0755, true);

        try {
            $this->storage()->replace($nodeId, $bookId, 'BGK1bytes');
            self::fail('An unusable target must be refused.');
        } catch (\InvalidArgumentException) {
            // Expected.
        }

        self::assertSame(['.', '..'], scandir($this->stagingDirectory));
        self::assertDirectoryDoesNotExist($this->coversDirectory);
    }

    // -------------------------------------------------------------------------
    // Leftovers
    // -------------------------------------------------------------------------

    public function testSweepRemovesOnlyLeftoversOlderThanTheMaxAge(): void
    {
        $old = $this->putLeftover(str_repeat('a', 32) . '.part', '2026-12-11 22:00:00');
        $justPast = $this->putLeftover(str_repeat('b', 32) . '.part', '2026-12-12 01:59:59');
        $atLimit = $this->putLeftover(str_repeat('c', 32) . '.part', '2026-12-12 02:00:00');
        $inFlight = $this->putLeftover(str_repeat('d', 32) . '.part', '2026-12-12 02:59:58');

        $removed = $this->storage()->sweepStaging(new \DateTimeImmutable(self::NOW));

        self::assertSame(2, $removed);
        self::assertFileDoesNotExist($old);
        self::assertFileDoesNotExist($justPast);
        self::assertFileExists($atLimit, 'the max age is one hour, bound included');
        self::assertFileExists($inFlight, 'an upload under way keeps its temporary file');
        self::assertSame(3600, CoverStorage::STAGING_MAX_AGE_SECONDS);
    }

    public function testSweepTouchesNothingButFilesDirectlyInStaging(): void
    {
        mkdir($this->stagingDirectory . '/nested', 0755, true);
        $nested = $this->stagingDirectory . '/nested/old.part';
        file_put_contents($nested, 'x');
        touch($nested, (int) strtotime('2026-12-01 00:00:00'));
        touch($this->stagingDirectory . '/nested', (int) strtotime('2026-12-01 00:00:00'));

        // A stored cover, far older than the max age: the sweep never looks
        // at the covers directory.
        $this->storage()->replace(self::NODE_ID, self::BOOK_ID, 'BGK1stored');
        touch($this->coverPath(), (int) strtotime('2026-01-01 00:00:00'));

        self::assertSame(0, $this->storage()->sweepStaging(new \DateTimeImmutable(self::NOW)));
        self::assertFileExists($nested);
        self::assertFileExists($this->coverPath());
    }

    /**
     * The sweep claims only the names an upload stages under. Should the
     * staging directory ever be pointed at a directory that holds something
     * else, the nightly prune must not empty it.
     */
    public function testSweepLeavesFilesAnUploadCouldNotHaveStaged(): void
    {
        $longAgo = '2026-12-01 00:00:00';
        $foreign = [
            $this->putLeftover('notes.txt', $longAgo),
            $this->putLeftover('019f09b8-4a66-703e-ac96-7054b37b83d0.jpg', $longAgo),
            $this->putLeftover('short.part', $longAgo),
            $this->putLeftover(str_repeat('A', 32) . '.part', $longAgo),
            $this->putLeftover(str_repeat('a', 32) . '.part.bak', $longAgo),
            $this->putLeftover('x' . str_repeat('a', 32) . '.part', $longAgo),
        ];
        $staged = $this->putLeftover(str_repeat('a', 32) . '.part', $longAgo);

        self::assertSame(1, $this->storage()->sweepStaging(new \DateTimeImmutable(self::NOW)));
        self::assertFileDoesNotExist($staged);
        foreach ($foreign as $path) {
            self::assertFileExists($path);
        }
    }

    /**
     * What replace() stages is what the sweep claims: a leftover of a real
     * upload, here one whose rename was refused, carries a claimable name.
     */
    public function testARefusedRenameIsReportedAndLeavesNothingStaged(): void
    {
        // A directory sits where the cover file should go.
        mkdir($this->coverPath() . '/occupied', 0755, true);

        self::assertFalse($this->storage()->replace(self::NODE_ID, self::BOOK_ID, 'BGK1bytes'));
        self::assertSame(['.', '..'], scandir($this->stagingDirectory));
        self::assertDirectoryExists($this->coverPath() . '/occupied');
    }

    public function testTheNameAnUploadStagesUnderIsOneTheSweepClaims(): void
    {
        self::assertSame(1, preg_match(CoverStorage::STAGED_NAME_PATTERN, CoverStorage::newStagedName()));
        self::assertNotSame(CoverStorage::newStagedName(), CoverStorage::newStagedName());
    }

    public function testSweepOfAMissingStagingDirectoryRemovesNothing(): void
    {
        self::assertSame(0, $this->storage()->sweepStaging(new \DateTimeImmutable(self::NOW)));
        self::assertDirectoryDoesNotExist($this->stagingDirectory);
    }

    // -------------------------------------------------------------------------
    // Where the staging directory is configured
    // -------------------------------------------------------------------------

    /**
     * Any name directly under the covers directory can be a library's node
     * id (registration only bounds its length), and the nightly prune lists
     * that directory to find libraries. The staging directory is therefore
     * its sibling: on the same volume, so the rename stays atomic, and
     * unreachable through a node id, which may hold neither a separator nor
     * a parent reference.
     */
    public function testTheStagingDirectoryIsASiblingOfTheCoversDirectory(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 3) . '/config/services.yaml');
        $covers = $config['parameters']['covers_directory'] ?? null;
        $staging = $config['parameters']['cover_staging_directory'] ?? null;

        self::assertIsString($covers);
        self::assertIsString($staging);
        self::assertSame(dirname($covers), dirname($staging));
        self::assertNotSame($covers, $staging);
        self::assertStringNotContainsString('..', $staging);
        self::assertStringStartsNotWith($covers . '/', $staging);
    }
}
