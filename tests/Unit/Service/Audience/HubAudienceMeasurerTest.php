<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Audience;

use App\Service\Audience\AudienceRow;
use App\Service\Audience\HubAudienceMeasurer;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Freezes what a hub snapshot measures: the metric codes of the extract
 * sent to the analyst, counts only (no query selects an identifier), the
 * version breakdown reduced to release numbers, and 12 calendar weeks of
 * new profiles with real zeros.
 */
final class HubAudienceMeasurerTest extends TestCase
{
    /** A Friday. */
    private const NOW = '2026-12-18 06:00:00';

    /**
     * @return array{0: list<AudienceRow>, 1: list<string>}
     */
    private function measure(array $versions = [], array $weeks = []): array
    {
        $sqls = [];
        $conn = $this->createStub(Connection::class);
        $conn->method('transactional')->willReturnCallback(fn (\Closure $fn) => $fn($conn));
        $conn->method('executeStatement')->willReturnCallback(function (string $sql) use (&$sqls) {
            $sqls[] = $sql;

            return 0;
        });
        $conn->method('fetchAssociative')->willReturnCallback(function (string $sql) use (&$sqls) {
            $sqls[] = $sql;

            return str_contains($sql, 'FROM library_profiles')
                ? ['total' => 513, 'seen_24h' => 13, 'seen_7d' => 56, 'seen_28d' => 166, 'listed' => 10, 'listed_seen_28d' => 3, 'with_relay' => 463]
                : ['total' => 504, 'read_24h' => 14, 'read_7d' => 55, 'read_28d' => 162];
        });
        $conn->method('fetchAllAssociative')->willReturnCallback(function (string $sql) use (&$sqls, $versions, $weeks) {
            $sqls[] = $sql;

            return str_contains($sql, 'app_version') ? $versions : $weeks;
        });

        $rows = (new HubAudienceMeasurer($conn))->measure(new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')));

        return [$rows, $sqls];
    }

    /**
     * @param list<AudienceRow> $rows
     */
    private static function total(array $rows, string $metric): int
    {
        foreach ($rows as $row) {
            if ($row->metric === $metric && $row->dimension === '') {
                return $row->value;
            }
        }
        self::fail("No total row for $metric");
    }

    public function testInstantFiguresUseTheExtractCodes(): void
    {
        [$rows] = $this->measure();

        $expected = [
            'hub_profils_inscrits' => 513,
            'hub_profils_vus_24h' => 13,
            'hub_profils_vus_7j' => 56,
            'hub_profils_vus_28j' => 166,
            'hub_profils_listes_annuaire' => 10,
            'hub_profils_listes_vus_28j' => 3,
            'hub_profils_avec_messagerie' => 463,
            'hub_messageries' => 504,
            'hub_messageries_lues_24h' => 14,
            'hub_messageries_lues_7j' => 55,
            'hub_messageries_lues_28j' => 162,
        ];
        foreach ($expected as $metric => $value) {
            self::assertSame($value, self::total($rows, $metric), $metric);
        }
        foreach ($rows as $row) {
            self::assertSame('toutes', $row->platform);
            if ($row->granularity === AudienceRow::GRANULARITY_INSTANT) {
                self::assertSame('2026-12-18', $row->periodStart);
                self::assertSame('2026-12-18', $row->periodEnd);
                self::assertSame(str_starts_with($row->metric, 'hub_messageries') ? 'messageries' : 'profils', $row->unit);
            }
        }
    }

    public function testQueriesOnlyCountAndNeverSelectAnIdentifier(): void
    {
        [, $sqls] = $this->measure();

        self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY', $sqls[0], 'All counts share one read-only snapshot.');
        foreach (array_slice($sqls, 1) as $sql) {
            $select = strtolower(substr($sql, 0, (int) stripos($sql, 'FROM')));
            foreach (['node_id', 'uuid', 'display_name', 'fingerprint', 'device_model', 'token', 'relay_mailbox_id,', 'location'] as $identifier) {
                self::assertStringNotContainsString($identifier, $select, "SELECT list must not read $identifier");
            }
        }
    }

    public function testVersionsAreMergedIntoTheirRelease(): void
    {
        [$rows] = $this->measure(versions: [
            ['app_version' => '1.5.0+506', 'n' => 20],
            ['app_version' => '1.5.0+507', 'n' => 2],
            ['app_version' => '1.5.1+508', 'n' => 17],
            ['app_version' => null, 'n' => 1],
            ['app_version' => '=HYPERLINK(x)', 'n' => 1],
            ['app_version' => '1.10.0', 'n' => 3],
        ]);

        $versions = [];
        foreach ($rows as $row) {
            if ($row->dimension === 'version_app') {
                self::assertSame('hub_profils_vus_28j', $row->metric);
                $versions[$row->dimensionValue] = $row->value;
            }
        }
        self::assertSame(['1.5.0' => 22, '1.5.1' => 17, '1.10.0' => 3, 'other' => 1, 'unknown' => 1], $versions);
    }

    #[DataProvider('versions')]
    public function testNormalizeVersion(?string $raw, string $expected): void
    {
        self::assertSame($expected, HubAudienceMeasurer::normalizeVersion($raw));
    }

    /**
     * @return iterable<array{?string, string}>
     */
    public static function versions(): iterable
    {
        yield [null, 'unknown'];
        yield ['', 'unknown'];
        yield ['1.7.0', '1.7.0'];
        yield ['1.7.0+511', '1.7.0'];
        yield ['-1.0.0', 'other'];
        yield ['1.7', 'other'];
        yield ['dev-build', 'other'];
        yield ["1.7.0\n+x", 'other'];
    }

    public function testTwelveCalendarWeeksOfNewProfilesWithRealZeros(): void
    {
        [$rows] = $this->measure(weeks: [
            ['week' => '2026-12-14', 'n' => 4],
            ['week' => '2026-10-05', 'n' => 9],
        ]);

        $weeks = array_values(array_filter($rows, static fn (AudienceRow $r) => $r->metric === 'hub_nouveaux_profils'));
        self::assertCount(12, $weeks);
        foreach ($weeks as $week) {
            self::assertSame(AudienceRow::GRANULARITY_WEEK, $week->granularity);
            self::assertSame('Monday', (new \DateTimeImmutable($week->periodStart))->format('l'));
        }
        self::assertSame('2026-09-28', $weeks[0]->periodStart);
        self::assertSame('2026-10-04', $weeks[0]->periodEnd);
        self::assertSame(0, $weeks[0]->value);
        self::assertSame(9, $weeks[1]->value);
        // The current week ends at the snapshot day, not on Sunday.
        self::assertSame('2026-12-14', $weeks[11]->periodStart);
        self::assertSame('2026-12-18', $weeks[11]->periodEnd);
        self::assertSame(4, $weeks[11]->value);
    }
}
