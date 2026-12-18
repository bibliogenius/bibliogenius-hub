<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Repository\AudienceSnapshotRepository;
use App\Service\Audience\AudienceRow;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Freezes the storage contract of the audience snapshots: a run replaces
 * its day inside one transaction (so a second run the same day leaves one
 * set, never two), and the export reads each period once, from its most
 * recent snapshot.
 */
final class AudienceSnapshotRepositoryTest extends TestCase
{
    public function testReplaceDayDeletesTheDayThenInsertsInOneTransaction(): void
    {
        $calls = [];
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->exactly(2))
            ->method('transactional')
            ->willReturnCallback(fn (\Closure $fn) => $fn($conn));
        $conn->method('executeStatement')->willReturnCallback(function (string $sql, array $params) use (&$calls) {
            $calls[] = ['delete', $sql, $params];

            return 0;
        });
        $conn->method('insert')->willReturnCallback(function (string $table, array $data) use (&$calls) {
            $calls[] = ['insert', $table, $data];

            return 1;
        });

        $repository = new AudienceSnapshotRepository($conn);
        $rows = [
            AudienceRow::instant('2026-12-18', 'hub_profils_inscrits', 513, 'profils'),
            AudienceRow::week('2026-12-14', '2026-12-18', 'hub_nouveaux_profils', 4, 'profils'),
        ];
        $first = new \DateTimeImmutable('2026-12-18 06:00:00');
        $second = new \DateTimeImmutable('2026-12-18 09:30:00');

        self::assertSame(2, $repository->replaceDay('hub', $first, $rows));
        self::assertSame(2, $repository->replaceDay('hub', $second, $rows));

        // Each run starts by clearing the day of its source: the second run
        // leaves exactly its own two rows.
        self::assertSame(['delete', 'insert', 'insert', 'delete', 'insert', 'insert'], array_column($calls, 0));
        foreach ([0, 3] as $i) {
            self::assertStringContainsString('DELETE FROM audience_snapshot', $calls[$i][1]);
            self::assertStringContainsString('source = ? AND snapshot_date = ?', $calls[$i][1]);
            self::assertSame(['hub', '2026-12-18'], $calls[$i][2]);
        }

        $inserted = $calls[4][2];
        self::assertSame('audience_snapshot', $calls[4][1]);
        self::assertSame('2026-12-18', $inserted['snapshot_date']);
        self::assertSame('2026-12-18 09:30:00', $inserted['taken_at']);
        self::assertSame('hub_profils_inscrits', $inserted['metric']);
        self::assertSame(513, $inserted['value']);
        self::assertSame(
            ['snapshot_date', 'taken_at', 'source', 'platform', 'metric', 'dimension', 'dimension_value', 'granularity', 'period_start', 'period_end', 'value', 'unit'],
            array_keys($inserted),
            'Only aggregate columns are written.',
        );
    }

    public function testExportReadsEachPeriodFromItsLatestSnapshot(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('fetchAllAssociative')
            ->with($this->callback(fn (string $sql) => str_contains($sql, 'DISTINCT ON (source, platform, metric, dimension, dimension_value, granularity, period_start)')
                && str_contains($sql, 'period_start, snapshot_date DESC')))
            ->willReturn([]);

        self::assertSame([], (new AudienceSnapshotRepository($conn))->findLatestPerPeriod());
    }
}
