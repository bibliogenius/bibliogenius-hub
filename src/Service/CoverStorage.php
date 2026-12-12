<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Puts cover files in place and tells their two formats apart (ADR-077).
 *
 * A cover is either a clear JPEG or a blob encrypted for the readers of the
 * library's catalog, which starts with the 4-byte magic "BGK1". The hub
 * stores both at the same path and never decodes the second.
 *
 * A cover is replaced atomically: written to a staging directory, then
 * renamed over the stored file. A reader that fetches during a plain
 * overwrite would get a truncated blob, which fails authentication where a
 * truncated JPEG used to display. The staging directory is hub-level and a
 * sibling of the covers directory:
 *   - on the same filesystem, or the rename would silently become a copy
 *     and stop being atomic;
 *   - outside the covers directory, whose every entry is a library's node
 *     id to the cleaners, and outside each library's own directory, where a
 *     leftover would be listed by no cleaner (they list *.jpg only) and
 *     would block the removal of the directory.
 * Leftovers of an interrupted upload are swept by age by `app:db:prune`.
 */
class CoverStorage
{
    public const ENCRYPTED_MAGIC = 'BGK1';

    /**
     * Age past which a staged file is a leftover. An upload stages at most
     * 100 KB and renames it at once, so an hour is far past any write under
     * way.
     */
    public const STAGING_MAX_AGE_SECONDS = 3600;

    /**
     * The names replace() stages under. The sweep claims these only, so it
     * can never empty a directory that holds anything else.
     */
    public const STAGED_NAME_PATTERN = '/^[0-9a-f]{32}\.part$/';

    private const JPEG_MAGIC = "\xFF\xD8\xFF";

    public function __construct(
        #[Autowire('%covers_directory%')]
        private readonly string $coversDirectory,
        #[Autowire('%cover_staging_directory%')]
        private readonly string $stagingDirectory,
    ) {}

    public static function isJpeg(string $bytes): bool
    {
        return str_starts_with($bytes, self::JPEG_MAGIC);
    }

    public static function isEncrypted(string $bytes): bool
    {
        return str_starts_with($bytes, self::ENCRYPTED_MAGIC);
    }

    /**
     * True when the file starts with the encrypted cover magic. Reads its
     * first bytes only; a missing or unreadable file is not encrypted.
     */
    public static function isEncryptedFile(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }
        $head = @file_get_contents($path, false, null, 0, strlen(self::ENCRYPTED_MAGIC));

        return is_string($head) && self::isEncrypted($head);
    }

    /**
     * Reads a stored cover through a single file handle, so that the bytes
     * and the modification time belong to the same file even when the cover
     * is replaced or withdrawn meanwhile. Null when there is no such file.
     *
     * @return array{bytes: string, modified_at: int}|null
     */
    public static function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $stat = fstat($handle);
            $bytes = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
        if ($stat === false || $bytes === false) {
            return null;
        }

        return ['bytes' => $bytes, 'modified_at' => (int) $stat['mtime']];
    }

    public static function newStagedName(): string
    {
        return bin2hex(random_bytes(16)) . '.part';
    }

    /**
     * Stores $body as the cover of this book, replacing any previous one in
     * a single step. Returns false when it could not be put in place; the
     * previous cover, if any, is then left untouched.
     *
     * @throws \InvalidArgumentException when the ids cannot name a cover
     */
    public function replace(string $nodeId, string $bookId, string $body): bool
    {
        if (!DirectoryService::isCoverTarget($nodeId, $bookId)) {
            throw new \InvalidArgumentException('Invalid node id or book id.');
        }

        $dir = $this->coversDirectory . '/' . $nodeId;
        if (!self::ensureDirectory($dir) || !self::ensureDirectory($this->stagingDirectory)) {
            return false;
        }

        $staged = $this->stagingDirectory . '/' . self::newStagedName();
        if (@file_put_contents($staged, $body) !== strlen($body)) {
            @unlink($staged);

            return false;
        }
        if (!@rename($staged, $dir . '/' . $bookId . '.jpg')) {
            @unlink($staged);

            return false;
        }

        return true;
    }

    /**
     * Deletes the staged files older than STAGING_MAX_AGE_SECONDS: what an
     * interrupted upload left behind. Only regular files directly inside
     * the staging directory and named as replace() names them are
     * considered. Returns the number deleted.
     */
    public function sweepStaging(\DateTimeImmutable $now): int
    {
        if (!is_dir($this->stagingDirectory)) {
            return 0;
        }

        $cutoff = $now->getTimestamp() - self::STAGING_MAX_AGE_SECONDS;
        $removed = 0;
        foreach (scandir($this->stagingDirectory) ?: [] as $entry) {
            if (preg_match(self::STAGED_NAME_PATTERN, $entry) !== 1) {
                continue;
            }
            $path = $this->stagingDirectory . '/' . $entry;
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $modifiedAt = @filemtime($path);
            if ($modifiedAt === false || $modifiedAt >= $cutoff) {
                continue;
            }
            if (@unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    private static function ensureDirectory(string $dir): bool
    {
        // The second is_dir covers a concurrent request creating it first.
        return is_dir($dir) || @mkdir($dir, 0755, true) || is_dir($dir);
    }
}
