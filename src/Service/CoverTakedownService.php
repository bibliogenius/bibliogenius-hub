<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\CoverBlockRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Takes directory covers down at a rights holder's request. Shared by the
 * back office page and `app:cover-block`.
 *
 * A request names a book (ISBN) or pastes the image URL; the takedown acts
 * on (node_id, book_id) pairs, since the hub never learns a cover's ISBN.
 * The ISBN lookup reads the clear catalogs and only ever returns libraries
 * whose cover for that book is stored here: answering "who owns this book"
 * in general is not its job. Encrypted catalogs (ADR-072) cannot be
 * searched; their covers are reachable through the image URL only.
 */
class CoverTakedownService
{
    private const MAX_MATCHES = 50;
    private const MAX_REASON_LENGTH = 500;

    public function __construct(
        private readonly Connection $connection,
        private readonly CoverBlockRepository $coverBlocks,
        private readonly HubEventLogger $eventLogger,
        #[Autowire('%covers_directory%')]
        private readonly string $coversDirectory,
    ) {}

    /**
     * @return array{
     *     kind: 'url'|'isbn'|'invalid',
     *     matches: list<array{node_id: string, book_id: string, library: ?string, title: ?string, stored: bool, encrypted: bool, blocked: bool}>
     * }
     */
    public function search(string $query): array
    {
        $query = trim($query);

        if (str_contains($query, '/covers/')) {
            return $this->searchCoverUrl($query);
        }

        $isbn = self::isbn13Of($query);
        if ($isbn === null) {
            return ['kind' => 'invalid', 'matches' => []];
        }

        return ['kind' => 'isbn', 'matches' => $this->searchIsbn($isbn)];
    }

    /**
     * Blocks a cover and deletes its stored file.
     *
     * @return array{created: bool, file_deleted: bool}
     *
     * @throws \InvalidArgumentException when the ids cannot name a cover
     */
    public function block(string $nodeId, string $bookId, ?string $reason): array
    {
        $this->assertTarget($nodeId, $bookId);

        $reason = $reason !== null && trim($reason) !== ''
            ? mb_substr(trim($reason), 0, self::MAX_REASON_LENGTH)
            : null;

        $created = $this->coverBlocks->add($nodeId, $bookId, $reason);

        // Delete even when the block already existed: a file can only be
        // there if it predates the block, and it must not stay served.
        $fileDeleted = false;
        foreach ($this->storedCoverPaths($nodeId, $bookId) as $path) {
            $fileDeleted = @unlink($path) || $fileDeleted;
        }

        $this->eventLogger->audit('admin', 'cover_blocked', ['node_id' => $nodeId, 'book_id' => $bookId]);

        return ['created' => $created, 'file_deleted' => $fileDeleted];
    }

    /**
     * Lifts a block; the cover comes back at the owner's next upload.
     * Returns false when the cover was not blocked.
     *
     * @throws \InvalidArgumentException when the ids cannot name a cover
     */
    public function unblock(string $nodeId, string $bookId): bool
    {
        $this->assertTarget($nodeId, $bookId);

        $removed = $this->coverBlocks->remove($nodeId, $bookId);
        if ($removed) {
            $this->eventLogger->audit('admin', 'cover_unblocked', ['node_id' => $nodeId, 'book_id' => $bookId]);
        }

        return $removed;
    }

    /**
     * @return list<array{node_id: string, book_id: string, reason: ?string, created_at: string}>
     */
    public function blocks(): array
    {
        return $this->coverBlocks->findAll();
    }

    /**
     * The ISBN-13 a typed or catalogued ISBN stands for, hyphens and spaces
     * ignored, ISBN-10 converted; null for anything else. Check digits of
     * ISBN-13 input are not verified: a mistyped ISBN simply finds nothing.
     */
    public static function isbn13Of(string $value): ?string
    {
        $compact = strtoupper((string) preg_replace('/[\s-]/', '', $value));

        if (preg_match('/^\d{13}$/', $compact) === 1) {
            return $compact;
        }
        if (preg_match('/^\d{9}[\dX]$/', $compact) !== 1) {
            return null;
        }

        $base = '978' . substr($compact, 0, 9);
        $sum = 0;
        foreach (str_split($base) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return $base . (string) ((10 - $sum % 10) % 10);
    }

    /**
     * @return array{kind: 'url'|'invalid', matches: list<array{node_id: string, book_id: string, library: ?string, title: ?string, stored: bool, encrypted: bool, blocked: bool}>}
     */
    private function searchCoverUrl(string $query): array
    {
        if (preg_match('#/api/directory/([^/?\#]+)/covers/([^/?\#]+)#', $query, $m) !== 1) {
            return ['kind' => 'invalid', 'matches' => []];
        }

        $nodeId = rawurldecode($m[1]);
        $bookId = strtolower(rawurldecode($m[2]));
        if (!DirectoryService::isCoverTarget($nodeId, $bookId)) {
            return ['kind' => 'invalid', 'matches' => []];
        }

        $library = $this->connection->fetchOne(
            'SELECT display_name FROM library_profiles WHERE node_id = ?',
            [$nodeId],
        );

        $stored = $this->storedCoverPaths($nodeId, $bookId);

        return ['kind' => 'url', 'matches' => [[
            'node_id' => $nodeId,
            'book_id' => $bookId,
            'library' => is_string($library) ? $library : null,
            'title' => null,
            'stored' => $stored !== [],
            'encrypted' => self::anyEncrypted($stored),
            'blocked' => $this->coverBlocks->isBlocked($nodeId, $bookId),
        ]]];
    }

    /**
     * Decodes the clear catalogs one at a time, like the cover GC does:
     * payloads go up to 2 MB each and are not guaranteed to be valid JSON.
     * The driver still buffers the whole result set, which is acceptable for
     * a rare admin lookup at the directory's current size.
     *
     * @return list<array{node_id: string, book_id: string, library: ?string, title: ?string, stored: bool, encrypted: bool, blocked: bool}>
     */
    private function searchIsbn(string $isbn13): array
    {
        $rows = $this->connection->iterateAssociative(
            'SELECT c.node_id, p.display_name, c.catalog_payload
               FROM cached_catalogs c
               JOIN library_profiles p ON p.node_id = c.node_id
              WHERE c.catalog_format IS NULL AND c.catalog_payload IS NOT NULL',
        );

        $matches = [];
        foreach ($rows as $row) {
            $nodeId = (string) ($row['node_id'] ?? '');
            $entries = json_decode((string) ($row['catalog_payload'] ?? ''), true);
            if (!is_array($entries)) {
                continue;
            }

            foreach ($entries as $entry) {
                if (!is_array($entry) || !is_string($entry['isbn'] ?? null)) {
                    continue;
                }
                if (self::isbn13Of($entry['isbn']) !== $isbn13) {
                    continue;
                }
                $bookId = DirectoryService::coverBookIdOf($entry);
                if ($bookId === null || !DirectoryService::isCoverTarget($nodeId, $bookId)) {
                    continue;
                }
                $stored = $this->storedCoverPaths($nodeId, $bookId);
                if ($stored === []) {
                    continue;
                }

                $matches[] = [
                    'node_id' => $nodeId,
                    'book_id' => $bookId,
                    'library' => isset($row['display_name']) ? (string) $row['display_name'] : null,
                    'title' => is_string($entry['title'] ?? null) ? $entry['title'] : null,
                    'stored' => true,
                    'encrypted' => self::anyEncrypted($stored),
                    'blocked' => $this->coverBlocks->isBlocked($nodeId, $bookId),
                ];
                if (count($matches) >= self::MAX_MATCHES) {
                    return $matches;
                }
            }
        }

        return $matches;
    }

    /**
     * True when a stored file is an encrypted cover (ADR-077), which the
     * page cannot display: the operator removes it from its ids alone.
     *
     * @param list<string> $paths
     */
    private static function anyEncrypted(array $paths): bool
    {
        foreach ($paths as $path) {
            if (CoverStorage::isEncryptedFile($path)) {
                return true;
            }
        }

        return false;
    }

    private function assertTarget(string $nodeId, string $bookId): void
    {
        if (!DirectoryService::isCoverTarget($nodeId, $bookId)) {
            throw new \InvalidArgumentException('Invalid node id or book id.');
        }
    }

    /**
     * The files stored for this cover. The upload route names a file after
     * the book id as sent, in whatever case, while catalogs, pasted URLs and
     * blocks are compared lowercase.
     *
     * @return list<string>
     */
    private function storedCoverPaths(string $nodeId, string $bookId): array
    {
        $dir = $this->coversDirectory . '/' . $nodeId;
        if (!is_dir($dir)) {
            return [];
        }

        $wanted = strtolower($bookId) . '.jpg';
        $paths = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (strtolower($name) === $wanted && is_file($dir . '/' . $name)) {
                $paths[] = $dir . '/' . $name;
            }
        }

        return $paths;
    }
}
