<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Repository\DirectoryHealthRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Guards the directory-health monitoring contract (ADR-027 keep-alive
 * invariants surfaced on the admin dashboard):
 *
 *  - coverage queries MUST treat "expired row" the same as "no row"
 *    (LEFT JOIN bounded by expires_at) and only look at alive libraries
 *    with books, all through bound parameters;
 *  - the placeholder counter MUST match the JSON context with an escaped
 *    underscore so `peer_X` matches but `peersomething` does not, and MUST
 *    stay bounded by created_at (indexed) for dashboard-render performance;
 *  - ghost detection MUST require repetition (>= 2 lookups), exclude
 *    placeholders, and exclude node ids present in library_profiles;
 *  - the coverage alert MUST fire only strictly above the threshold and
 *    at most once per 24h (deduplicated via the last emission instant).
 */
// Stub-only Connection collaborators in some tests; opt out of PHPUnit
// 12.5's no-expectations notice.
#[AllowMockObjectsWithoutExpectations]
final class DirectoryHealthRepositoryTest extends TestCase
{
    private const NOW = '2026-07-02 12:00:00';

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }

    // -------------------------------------------------------------------
    // Catalog coverage
    // -------------------------------------------------------------------

    public function testCountCatalogCoverageGapsShape(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return '31';
            });

        $count = (new DirectoryHealthRepository($conn))->countCatalogCoverageGaps($this->now());

        $this->assertSame(31, $count);
        // Absent row and expired row must count the same: the expires_at
        // bound lives in the JOIN condition, not in the WHERE clause.
        $this->assertStringContainsStringIgnoringCase('LEFT JOIN cached_catalogs', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('c.expires_at >= ?', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('c.node_id IS NULL', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('p.book_count > 0', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('p.last_seen_at >= ?', $capturedSql);
        // A library nobody may read (unlisted, no follow) has its catalog
        // purged on purpose: it is not a coverage gap.
        $this->assertStringContainsStringIgnoringCase('is_listed = true', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('followed_node_id = p.node_id', $capturedSql);
        // Bound parameters only: now (TTL validity) then now-7d (liveness).
        $this->assertSame(['2026-07-02 12:00:00', '2026-06-25 12:00:00'], $capturedParams);
    }

    public function testFindCatalogCoverageGapsShape(): void
    {
        $capturedSql = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                $capturedSql = $sql;
                return [];
            });

        (new DirectoryHealthRepository($conn))->findCatalogCoverageGaps($this->now());

        // The drill-down carries the columns the admin needs to identify
        // pre-fix clients, biggest libraries first, and stays bounded.
        foreach (['node_id', 'display_name', 'book_count', 'last_seen_at', 'app_version'] as $column) {
            $this->assertStringContainsStringIgnoringCase($column, $capturedSql);
        }
        $this->assertStringContainsStringIgnoringCase('is_listed = true', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('ORDER BY p.book_count DESC', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('LIMIT 10', $capturedSql);
    }

    // -------------------------------------------------------------------
    // Placeholder leaks
    // -------------------------------------------------------------------

    public function testCountPlaceholderLookupsShape(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return '0';
            });

        $since = $this->now()->modify('-24 hours');
        $count = (new DirectoryHealthRepository($conn))->countPlaceholderLookups($since);

        $this->assertSame(0, $count);
        // Time-bounded scan (idx_hub_events_created) with the pattern bound
        // as a parameter, never interpolated.
        $this->assertStringContainsStringIgnoringCase('created_at >= ?', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('context LIKE ?', $capturedSql);
        $this->assertSame(
            [
                'profile lookup: not found',
                '2026-07-01 12:00:00',
                // Backslash-escaped underscore: `peer_` must not match `peerX`.
                '%"node_id":"peer\_%',
            ],
            $capturedParams,
        );
    }

    // -------------------------------------------------------------------
    // Ghost lookups
    // -------------------------------------------------------------------

    public function testFindGhostLookupsShape(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return [['node_id' => 'gone-uuid', 'lookup_count' => 4]];
            });

        $since = $this->now()->modify('-7 days');
        $rows = (new DirectoryHealthRepository($conn))->findGhostLookups($since);

        $this->assertSame([['node_id' => 'gone-uuid', 'lookup_count' => 4]], $rows);
        // Repetition required, placeholders excluded (their own tile),
        // known profiles excluded, top-N bounded.
        $this->assertStringContainsStringIgnoringCase('HAVING COUNT(*) >= 2', $capturedSql);
        $this->assertStringContainsStringIgnoringCase("NOT LIKE 'peer\_%'", $capturedSql);
        $this->assertStringContainsStringIgnoringCase('NOT EXISTS', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('FROM library_profiles', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('created_at >= ?', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('LIMIT 5', $capturedSql);
        $this->assertSame(['profile lookup: not found', '2026-06-25 12:00:00'], $capturedParams);
    }

    // -------------------------------------------------------------------
    // Coverage alert: threshold + 24h dedup
    // -------------------------------------------------------------------

    public function testAlertNotEmittedAtOrBelowThreshold(): void
    {
        $now = $this->now();

        // Strictly-above semantics: the baseline itself must not alert.
        $this->assertFalse(DirectoryHealthRepository::shouldEmitCoverageAlert(0, 40, null, $now));
        $this->assertFalse(DirectoryHealthRepository::shouldEmitCoverageAlert(31, 40, null, $now));
        $this->assertFalse(DirectoryHealthRepository::shouldEmitCoverageAlert(40, 40, null, $now));
    }

    public function testAlertEmittedAboveThresholdWhenNeverEmitted(): void
    {
        $this->assertTrue(
            DirectoryHealthRepository::shouldEmitCoverageAlert(41, 40, null, $this->now()),
        );
    }

    public function testAlertDeduplicatedWithin24Hours(): void
    {
        $now = $this->now();

        $oneHourAgo = $now->modify('-1 hour');
        $this->assertFalse(
            DirectoryHealthRepository::shouldEmitCoverageAlert(50, 40, $oneHourAgo, $now),
        );

        $twentyThreeHoursAgo = $now->modify('-23 hours');
        $this->assertFalse(
            DirectoryHealthRepository::shouldEmitCoverageAlert(50, 40, $twentyThreeHoursAgo, $now),
        );
    }

    public function testAlertReEmittedAfter24Hours(): void
    {
        $now = $this->now();

        $exactly24hAgo = $now->modify('-24 hours');
        $this->assertTrue(
            DirectoryHealthRepository::shouldEmitCoverageAlert(50, 40, $exactly24hAgo, $now),
        );

        $twoDaysAgo = $now->modify('-2 days');
        $this->assertTrue(
            DirectoryHealthRepository::shouldEmitCoverageAlert(50, 40, $twoDaysAgo, $now),
        );
    }

    public function testLastCoverageAlertAtParsesTimestampAndHandlesEmpty(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchOne')->willReturn('2026-07-01 09:30:00');
        $at = (new DirectoryHealthRepository($conn))->lastCoverageAlertAt();
        $this->assertInstanceOf(\DateTimeImmutable::class, $at);
        $this->assertSame('2026-07-01 09:30:00', $at->format('Y-m-d H:i:s'));

        // MAX() over zero rows yields NULL: must map to "never emitted".
        $empty = $this->createMock(Connection::class);
        $empty->method('fetchOne')->willReturn(null);
        $this->assertNull((new DirectoryHealthRepository($empty))->lastCoverageAlertAt());
    }

    // -------------------------------------------------------------------
    // Duplicate live libraries (same catalog on two node ids)
    // -------------------------------------------------------------------

    public function testCountDuplicateLiveLibrariesShape(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return '2';
            });

        $count = (new DirectoryHealthRepository($conn))->countDuplicateLiveLibraries($this->now());

        $this->assertSame(2, $count);
        // Only hashes actually stored can be compared.
        $this->assertStringContainsStringIgnoringCase('catalog_hash IS NOT NULL', $capturedSql);
        // An empty library hashes to the same digest as any other empty one:
        // without this guard every pair of fresh installs is a false positive.
        $this->assertStringContainsStringIgnoringCase('book_count > 0', $capturedSql);
        // Both nodes must be alive: replacing a lost phone leaves the old
        // profile behind and must never be reported as a duplicate.
        $this->assertStringContainsStringIgnoringCase('last_seen_at >= ?', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('HAVING COUNT(*) >= 2', $capturedSql);
        // Liveness window: 7 days, bound as a parameter.
        $this->assertSame(['2026-06-25 12:00:00'], $capturedParams);
    }

    public function testFindDuplicateLiveLibrariesShape(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql, array $params) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return [];
            });

        (new DirectoryHealthRepository($conn))->findDuplicateLiveLibraries($this->now());

        // The drill-down must let an admin tell the two nodes apart and see
        // which one the peers are following (the oldest).
        foreach (['catalog_hash', 'node_id', 'display_name', 'book_count', 'created_at', 'last_seen_at', 'app_version'] as $column) {
            $this->assertStringContainsStringIgnoringCase($column, $capturedSql);
        }
        // Same guards as the counter, plus a stable grouping order.
        $this->assertStringContainsStringIgnoringCase('catalog_hash IS NOT NULL', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('book_count > 0', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('HAVING COUNT(*) >= 2', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('ORDER BY', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('LIMIT 20', $capturedSql);
        // The window is bound twice: once for the outer rows, once for the
        // grouping sub-select. Both must use the same instant.
        $this->assertSame(['2026-06-25 12:00:00', '2026-06-25 12:00:00'], $capturedParams);
    }

    public function testDuplicateAlertFiresOnceThenDeduplicatesFor24Hours(): void
    {
        $now = $this->now();

        // A single duplicated catalog is worth an event: phase 1 exists to
        // find out whether the case recurs, so the threshold is 0.
        $this->assertTrue(DirectoryHealthRepository::shouldEmitAlert(1, 0, null, $now));
        $this->assertFalse(DirectoryHealthRepository::shouldEmitAlert(0, 0, null, $now));

        $this->assertFalse(
            DirectoryHealthRepository::shouldEmitAlert(1, 0, $now->modify('-1 hour'), $now),
        );
        $this->assertTrue(
            DirectoryHealthRepository::shouldEmitAlert(1, 0, $now->modify('-24 hours'), $now),
        );
    }

    public function testLastDuplicateAlertAtReadsTheMaintenanceMarker(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->method('fetchOne')->willReturnCallback(
            function (string $sql, array $params) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return '2026-07-01 09:30:00';
            },
        );

        $at = (new DirectoryHealthRepository($conn))->lastDuplicateLibraryAlertAt();

        $this->assertSame('2026-07-01 09:30:00', $at?->format('Y-m-d H:i:s'));
        $this->assertStringContainsStringIgnoringCase("channel = 'maintenance'", $capturedSql);
        // The marker name travels as a bound parameter, never interpolated.
        $this->assertSame(['duplicate_library_detected'], $capturedParams);
    }

    // -------------------------------------------------------------------
    // Encrypted catalogs (ADR-072): the share the rollout watches
    // -------------------------------------------------------------------

    // -------------------------------------------------------------------
    // Shared device fingerprints
    // -------------------------------------------------------------------

    public function testCountSharedDeviceFingerprintsShape(): void
    {
        $capturedSql = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                $capturedSql = $sql;
                return '3';
            });

        $count = (new DirectoryHealthRepository($conn))->countSharedDeviceFingerprints();

        $this->assertSame(3, $count);
        // A profile without a fingerprint must never be grouped with the
        // other profiles without one.
        $this->assertStringContainsStringIgnoringCase('device_fingerprint IS NOT NULL', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('GROUP BY p.device_fingerprint', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('HAVING COUNT(*) >= 2', $capturedSql);
        // No liveness window: the abandoned profile is the one to find.
        $this->assertStringNotContainsStringIgnoringCase('last_seen_at', $capturedSql);
    }

    public function testFindSharedDeviceFingerprintProfilesShape(): void
    {
        $capturedSql = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use (&$capturedSql) {
                $capturedSql = $sql;
                return [];
            });

        (new DirectoryHealthRepository($conn))->findSharedDeviceFingerprintProfiles();

        // What lets an admin tell the abandoned profile from the live one.
        foreach (['device_fingerprint', 'node_id', 'display_name', 'book_count', 'is_listed', 'created_at', 'last_seen_at', 'app_version', 'follower_count'] as $column) {
            $this->assertStringContainsStringIgnoringCase($column, $capturedSql);
        }
        $this->assertStringContainsStringIgnoringCase('device_fingerprint IS NOT NULL', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('HAVING COUNT(*) >= 2', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('ORDER BY p.device_fingerprint, p.created_at ASC', $capturedSql);
        $this->assertStringContainsStringIgnoringCase('LIMIT 40', $capturedSql);
    }

    public function testCountCatalogsByFormatShape(): void
    {
        $capturedSql = null;
        $capturedParams = null;

        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params = []) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return ['total' => '159', 'encrypted' => '25'];
            });

        $counts = (new DirectoryHealthRepository($conn))->countCatalogsByFormat();

        $this->assertSame(['total' => 159, 'encrypted' => 25], $counts);
        $this->assertStringContainsStringIgnoringCase('FROM cached_catalogs', $capturedSql);
        // The format label is bound, never interpolated, and the count is
        // over every stored catalog so the two numbers share one scan.
        $this->assertStringContainsStringIgnoringCase('catalog_format = ?', $capturedSql);
        $this->assertSame(['e2ee-v1'], $capturedParams);
    }

    public function testCountCatalogsByFormatTreatsAMissingRowAsZero(): void
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('fetchAssociative')->willReturn(false);

        $this->assertSame(
            ['total' => 0, 'encrypted' => 0],
            (new DirectoryHealthRepository($conn))->countCatalogsByFormat(),
        );
    }
}
