<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\Audience\AudienceRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Storage of the weekly audience snapshots (table audience_snapshot).
 *
 * The table holds aggregates only. One run writes the whole row set of its
 * day; a second run the same day replaces that set rather than adding to it
 * or being skipped: the later measurement is the fresher one, and a manual
 * rerun after a failed cron must leave exactly one set.
 *
 * Bounded growth: about 30 hub rows a week; store figures replace their
 * periods (replacePeriods), so one row per store figure and day.
 */
class AudienceSnapshotRepository
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * Replaces the rows of $source for the day of $takenAt, in one
     * transaction: a reader sees either the former set or the new one.
     *
     * @param list<AudienceRow> $rows
     */
    public function replaceDay(string $source, \DateTimeImmutable $takenAt, array $rows): int
    {
        $day = $takenAt->format('Y-m-d');
        $at = $takenAt->format('Y-m-d H:i:s');

        return $this->connection->transactional(function (Connection $conn) use ($source, $day, $at, $rows): int {
            $conn->executeStatement(
                'DELETE FROM audience_snapshot WHERE source = ? AND snapshot_date = ?',
                [$source, $day],
            );
            foreach ($rows as $row) {
                $conn->insert('audience_snapshot', [
                    'snapshot_date' => $day,
                    'taken_at' => $at,
                    'source' => $source,
                    'platform' => $row->platform,
                    'metric' => $row->metric,
                    'dimension' => $row->dimension,
                    'dimension_value' => $row->dimensionValue,
                    'granularity' => $row->granularity,
                    'period_start' => $row->periodStart,
                    'period_end' => $row->periodEnd,
                    'value' => $row->value,
                    'unit' => $row->unit,
                ]);
            }

            return count($rows);
        });
    }

    /**
     * Stores imported store figures (app:audience:import), all sources of
     * the file in one transaction: either the whole file is stored, or
     * nothing changes.
     *
     * For each source and metric of the file, the rows whose period starts
     * within the dates the file covers for that metric are replaced. A
     * store report covers past days, so the key is the period, not the
     * import day: importing the same file twice leaves the same rows, a
     * later file with fresher figures replaces the older ones, a value the
     * store has since masked disappears, and the table stays bounded. A
     * metric or a source absent from the file is never touched, so a
     * partial import never erases the other source.
     *
     * @param array<string, list<AudienceRow>> $rowsBySource
     */
    public function replacePeriods(array $rowsBySource, \DateTimeImmutable $takenAt): int
    {
        $day = $takenAt->format('Y-m-d');
        $at = $takenAt->format('Y-m-d H:i:s');

        return $this->connection->transactional(function (Connection $conn) use ($rowsBySource, $day, $at): int {
            $written = 0;
            foreach ($rowsBySource as $source => $rows) {
                $ranges = [];
                foreach ($rows as $row) {
                    $range = $ranges[$row->metric] ?? [$row->periodStart, $row->periodStart];
                    $ranges[$row->metric] = [min($range[0], $row->periodStart), max($range[1], $row->periodStart)];
                }
                foreach ($ranges as $metric => [$first, $last]) {
                    $conn->executeStatement(
                        'DELETE FROM audience_snapshot WHERE source = ? AND metric = ? AND period_start BETWEEN ? AND ?',
                        [$source, $metric, $first, $last],
                    );
                }
                foreach ($rows as $row) {
                    $conn->insert('audience_snapshot', [
                        'snapshot_date' => $day,
                        'taken_at' => $at,
                        'source' => $source,
                        'platform' => $row->platform,
                        'metric' => $row->metric,
                        'dimension' => $row->dimension,
                        'dimension_value' => $row->dimensionValue,
                        'granularity' => $row->granularity,
                        'period_start' => $row->periodStart,
                        'period_end' => $row->periodEnd,
                        'value' => $row->value,
                        'unit' => $row->unit,
                        'source_file' => $row->sourceFile,
                        'note' => $row->note,
                    ]);
                    ++$written;
                }
            }

            return $written;
        });
    }

    /**
     * Daily totals of a store over its last $days days of data (counted
     * back from the latest day it reported), oldest first, for the back
     * office.
     *
     * @return list<array<string, string>> period_start, metric, value
     */
    public function findRecentDailyTotals(string $source, int $days): array
    {
        /** @var list<array<string, string>> */
        return $this->connection->fetchAllAssociative(
            "SELECT DISTINCT ON (period_start, metric) period_start, metric, value
             FROM audience_snapshot
             WHERE source = ? AND granularity = 'jour' AND dimension = ''
               AND period_start > (
                   SELECT MAX(period_start) FROM audience_snapshot WHERE source = ? AND granularity = 'jour'
               ) - CAST(? AS INTEGER)
             ORDER BY period_start, metric, snapshot_date DESC",
            [$source, $source, $days],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /**
     * Every figure, once: when several snapshots measured the same period
     * (each one recounts the last 12 weeks of new profiles), the most
     * recent snapshot wins. Instant figures have one period per snapshot,
     * so all of them are kept. Ordered for a stable file.
     *
     * @return list<array<string, string>>
     */
    public function findLatestPerPeriod(): array
    {
        /** @var list<array<string, string>> */
        return $this->connection->fetchAllAssociative(
            "SELECT period_start, period_end, granularity, source, platform, metric, dimension, dimension_value, value, unit, snapshot_date,
                    source_file, note, TO_CHAR(taken_at, 'HH24:MI') AS taken_time
             FROM (
                SELECT DISTINCT ON (source, platform, metric, dimension, dimension_value, granularity, period_start) *
                FROM audience_snapshot
                ORDER BY source, platform, metric, dimension, dimension_value, granularity, period_start, snapshot_date DESC
             ) latest
             ORDER BY source, metric, dimension, dimension_value, period_start",
        );
    }

    /**
     * The instant figures of the last $limit snapshots of $source, oldest
     * snapshot first, for the back office series.
     *
     * @return list<array<string, string>>
     */
    public function findRecentInstantFigures(string $source, int $limit): array
    {
        /** @var list<array<string, string>> */
        return $this->connection->fetchAllAssociative(
            "SELECT snapshot_date, metric, dimension, dimension_value, value
             FROM audience_snapshot
             WHERE source = ? AND granularity = ?
               AND snapshot_date IN (
                   SELECT DISTINCT snapshot_date FROM audience_snapshot
                   WHERE source = ? ORDER BY snapshot_date DESC LIMIT ?
               )
             ORDER BY snapshot_date, metric, dimension, dimension_value",
            [$source, AudienceRow::GRANULARITY_INSTANT, $source, $limit],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /**
     * Weekly figures of $source (latest measurement of each week), most
     * recent week first, at most $limit weeks.
     *
     * @return list<array<string, string>>
     */
    public function findRecentWeeklyFigures(string $source, string $metric, int $limit): array
    {
        /** @var list<array<string, string>> */
        return $this->connection->fetchAllAssociative(
            'SELECT DISTINCT ON (period_start) period_start, period_end, value
             FROM audience_snapshot
             WHERE source = ? AND metric = ? AND granularity = ?
             ORDER BY period_start DESC, snapshot_date DESC
             LIMIT ?',
            [$source, $metric, AudienceRow::GRANULARITY_WEEK, $limit],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER],
        );
    }

    /** UTC time of the last snapshot of $source, null when none ran yet. */
    public function lastTakenAt(string $source): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT MAX(taken_at) FROM audience_snapshot WHERE source = ?',
            [$source],
        );

        return $value === false || $value === null ? null : (string) $value;
    }
}
