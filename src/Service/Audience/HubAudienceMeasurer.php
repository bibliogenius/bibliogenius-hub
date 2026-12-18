<?php

declare(strict_types=1);

namespace App\Service\Audience;

use Doctrine\DBAL\Connection;

/**
 * Measures the hub's audience figures at one instant, as the rows of a
 * weekly snapshot.
 *
 * Every figure is a COUNT: no profile, node, mailbox or device identifier
 * ever leaves the queries. `last_seen_at` and `last_accessed` keep only the
 * latest date, so the 24 h / 7 d / 28 d windows can only be read on the
 * day itself: a week without a snapshot is lost for good. New profiles per
 * week come from `created_at` and are recounted at every snapshot, but only
 * for profiles still present: the nightly prune of inactive unlisted
 * profiles makes older weeks undercounted.
 */
class HubAudienceMeasurer
{
    public const SOURCE = 'hub';
    public const PLATFORM = 'toutes';
    public const NEW_PROFILE_WEEKS = 12;

    /** Version buckets for values that are not a plain x.y.z release. */
    public const VERSION_UNKNOWN = 'unknown';
    public const VERSION_OTHER = 'other';

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * @return list<AudienceRow>
     */
    public function measure(\DateTimeImmutable $now): array
    {
        // One consistent view for every query: a heartbeat landing between
        // two of them must not make the version buckets disagree with the
        // 28-day total.
        return $this->connection->transactional(function (Connection $conn) use ($now): array {
            $conn->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

            return $this->measureInTransaction($now);
        });
    }

    /**
     * @return list<AudienceRow>
     */
    private function measureInTransaction(\DateTimeImmutable $now): array
    {
        $day = $now->format('Y-m-d');
        $since24h = $this->at($now, '-24 hours');
        $since7d = $this->at($now, '-7 days');
        $since28d = $this->at($now, '-28 days');

        $profiles = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE last_seen_at >= ?) AS seen_24h,
                    COUNT(*) FILTER (WHERE last_seen_at >= ?) AS seen_7d,
                    COUNT(*) FILTER (WHERE last_seen_at >= ?) AS seen_28d,
                    COUNT(*) FILTER (WHERE is_listed) AS listed,
                    COUNT(*) FILTER (WHERE is_listed AND last_seen_at >= ?) AS listed_seen_28d,
                    COUNT(*) FILTER (WHERE relay_mailbox_id IS NOT NULL) AS with_relay
             FROM library_profiles',
            [$since24h, $since7d, $since28d, $since28d],
        ) ?: [];

        $mailboxes = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS total,
                    COUNT(*) FILTER (WHERE last_accessed >= ?) AS read_24h,
                    COUNT(*) FILTER (WHERE last_accessed >= ?) AS read_7d,
                    COUNT(*) FILTER (WHERE last_accessed >= ?) AS read_28d
             FROM relay_mailboxes',
            [$since24h, $since7d, $since28d],
        ) ?: [];

        $instant = static fn (string $metric, mixed $value, string $unit): AudienceRow => AudienceRow::instant($day, $metric, (int) $value, $unit);

        $rows = [
            $instant('hub_profils_inscrits', $profiles['total'] ?? 0, 'profils'),
            $instant('hub_profils_vus_24h', $profiles['seen_24h'] ?? 0, 'profils'),
            $instant('hub_profils_vus_7j', $profiles['seen_7d'] ?? 0, 'profils'),
            $instant('hub_profils_vus_28j', $profiles['seen_28d'] ?? 0, 'profils'),
            $instant('hub_profils_listes_annuaire', $profiles['listed'] ?? 0, 'profils'),
            $instant('hub_profils_listes_vus_28j', $profiles['listed_seen_28d'] ?? 0, 'profils'),
            $instant('hub_profils_avec_messagerie', $profiles['with_relay'] ?? 0, 'profils'),
            $instant('hub_messageries', $mailboxes['total'] ?? 0, 'messageries'),
            $instant('hub_messageries_lues_24h', $mailboxes['read_24h'] ?? 0, 'messageries'),
            $instant('hub_messageries_lues_7j', $mailboxes['read_7d'] ?? 0, 'messageries'),
            $instant('hub_messageries_lues_28j', $mailboxes['read_28d'] ?? 0, 'messageries'),
        ];

        foreach ($this->versionsSeen($since28d) as $version => $count) {
            $rows[] = AudienceRow::instant($day, 'hub_profils_vus_28j', $count, 'profils', 'version_app', $version);
        }

        foreach ($this->newProfilesPerWeek($now) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Profiles seen in the window, per app version. The build number after
     * "+" is dropped (1.5.0+506 counts as 1.5.0), and anything that is not
     * a plain x.y.z release goes to one "other" bucket: the field is free
     * text from the client, it must not carry an arbitrary string into a
     * published file.
     *
     * @return array<string, int> version => count, sorted by version
     */
    private function versionsSeen(string $since): array
    {
        $raw = $this->connection->fetchAllAssociative(
            'SELECT app_version, COUNT(*) AS n
             FROM library_profiles
             WHERE last_seen_at >= ?
             GROUP BY app_version',
            [$since],
        );

        $counts = [];
        foreach ($raw as $r) {
            $version = self::normalizeVersion($r['app_version'] ?? null);
            $counts[$version] = ($counts[$version] ?? 0) + (int) $r['n'];
        }
        uksort($counts, static fn (string $a, string $b): int => strnatcmp($a, $b));

        return $counts;
    }

    public static function normalizeVersion(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return self::VERSION_UNKNOWN;
        }
        $release = explode('+', trim($raw), 2)[0];

        return preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/D', $release) === 1 ? $release : self::VERSION_OTHER;
    }

    /**
     * New profiles per calendar week (Monday to Sunday), over the current
     * week and the 11 before it. A week with no new profile is a real 0,
     * written as such. The current week ends at the snapshot day.
     *
     * @return list<AudienceRow>
     */
    private function newProfilesPerWeek(\DateTimeImmutable $now): array
    {
        $currentMonday = $now->setTime(0, 0)->modify('monday this week');
        $firstMonday = $currentMonday->modify(sprintf('-%d weeks', self::NEW_PROFILE_WEEKS - 1));

        $raw = $this->connection->fetchAllAssociative(
            "SELECT TO_CHAR(DATE_TRUNC('week', created_at), 'YYYY-MM-DD') AS week, COUNT(*) AS n
             FROM library_profiles
             WHERE created_at >= ?
             GROUP BY 1",
            [$firstMonday->format('Y-m-d H:i:s')],
        );
        $byWeek = [];
        foreach ($raw as $r) {
            $byWeek[(string) $r['week']] = (int) $r['n'];
        }

        $day = $now->format('Y-m-d');
        $rows = [];
        for ($monday = $firstMonday; $monday <= $currentMonday; $monday = $monday->modify('+1 week')) {
            $start = $monday->format('Y-m-d');
            $end = min($monday->modify('+6 days')->format('Y-m-d'), $day);
            $rows[] = AudienceRow::week($start, $end, 'hub_nouveaux_profils', $byWeek[$start] ?? 0, 'profils');
        }

        return $rows;
    }

    private function at(\DateTimeImmutable $now, string $modifier): string
    {
        return $now->modify($modifier)->format('Y-m-d H:i:s');
    }
}
