<?php

declare(strict_types=1);

namespace App\Service\Audience;

/**
 * Shapes stored snapshot figures into the back office tables: one line per
 * snapshot (weekly series), one line per month, and the version breakdown
 * of the latest snapshot.
 *
 * Monthly figures are computed from the weekly snapshots, never collected
 * apart: a count of profiles "seen over 28 days" is a state, not a flow,
 * so a month shows its LAST snapshot; new profiles are a flow, so a month
 * sums the weeks that start in it.
 */
final class AudienceSeries
{
    /** Columns of the weekly and monthly tables, in display order. */
    public const COLUMNS = [
        'hub_profils_inscrits' => 'Profiles',
        'hub_profils_vus_24h' => 'Seen 24 h',
        'hub_profils_vus_7j' => 'Seen 7 d',
        'hub_profils_vus_28j' => 'Seen 28 d',
        'hub_profils_listes_annuaire' => 'Listed',
        'hub_profils_listes_vus_28j' => 'Listed, seen 28 d',
        'hub_profils_avec_messagerie' => 'With mailbox',
        'hub_messageries' => 'Mailboxes',
        'hub_messageries_lues_24h' => 'Mailboxes read 24 h',
        'hub_messageries_lues_7j' => 'Mailboxes read 7 d',
        'hub_messageries_lues_28j' => 'Mailboxes read 28 d',
    ];

    /**
     * Columns of the daily store tables, in display order (totals only; the
     * breakdowns by country or device are in the analyst's CSV). Only the
     * metrics a store actually reported are shown.
     */
    public const STORE_COLUMNS = [
        StoreAudienceFile::SOURCE_GOOGLE_PLAY => [
            'play_audience_installee' => 'Installed audience',
            'play_appareils_actifs' => 'Active devices',
            'play_acquisitions_appareils' => 'Device acquisitions',
            'play_pertes_appareils' => 'Device losses',
            'play_acquisitions_utilisateurs' => 'User acquisitions',
            'play_perte_utilisateurs' => 'User losses',
            'play_visiteurs_fiche' => 'Listing visitors',
        ],
        StoreAudienceFile::SOURCE_APP_STORE => [
            'apple_premiers_telechargements' => 'First downloads',
            'apple_retelechargements' => 'Redownloads',
            'apple_mises_a_jour' => 'Updates',
            'apple_impressions' => 'Impressions',
            'apple_vues_page_produit' => 'Product page views',
            'apple_installations' => 'Installs (opt-in)',
            'apple_suppressions' => 'Deletions (opt-in)',
            'apple_sessions' => 'Sessions (opt-in)',
            'apple_plantages' => 'Crashes (opt-in)',
            'apple_taux_accord_partage' => 'Opt-in rate (%)',
        ],
    ];

    /**
     * @param list<array<string, string>> $rows period_start, metric, value
     *
     * @return array{columns: array<string, string>, days: array<string, array<string, string>>}
     *         the columns of $source that have data, and day => metric => value, newest first
     */
    public static function storeDays(string $source, array $rows): array
    {
        $days = [];
        foreach ($rows as $row) {
            $days[$row['period_start']][$row['metric']] = AudienceRow::formatNumber((string) $row['value']);
        }
        krsort($days);
        $present = array_unique(array_column($rows, 'metric'));
        $columns = array_filter(
            self::STORE_COLUMNS[$source] ?? [],
            static fn (string $metric) => in_array($metric, $present, true),
            ARRAY_FILTER_USE_KEY,
        );

        return ['columns' => $columns, 'days' => $days];
    }

    /**
     * @param list<array<string, string>> $instantRows snapshot_date, metric, dimension, dimension_value, value
     *
     * @return array<string, array<string, int>> snapshot date => metric => value, newest first
     */
    public static function bySnapshot(array $instantRows): array
    {
        $series = [];
        foreach ($instantRows as $row) {
            if ($row['dimension'] !== '') {
                continue;
            }
            $series[$row['snapshot_date']][$row['metric']] = (int) $row['value'];
        }
        krsort($series);

        return $series;
    }

    /**
     * @param array<string, array<string, int>> $bySnapshot as returned by bySnapshot()
     *
     * @return array<string, array{as_of: string, figures: array<string, int>}> month (YYYY-MM) => last snapshot of the month, newest first
     */
    public static function byMonth(array $bySnapshot): array
    {
        $months = [];
        foreach ($bySnapshot as $date => $figures) {
            $month = substr($date, 0, 7);
            if (!isset($months[$month]) || $date > $months[$month]['as_of']) {
                $months[$month] = ['as_of' => $date, 'figures' => $figures];
            }
        }
        krsort($months);

        return $months;
    }

    /**
     * @param list<array<string, string>> $weeks period_start, period_end, value
     *
     * @return array<string, int> month (YYYY-MM) => new profiles of the weeks starting in it, newest first
     */
    public static function newProfilesByMonth(array $weeks): array
    {
        $months = [];
        foreach ($weeks as $week) {
            $month = substr($week['period_start'], 0, 7);
            $months[$month] = ($months[$month] ?? 0) + (int) $week['value'];
        }
        krsort($months);

        return $months;
    }

    /**
     * @param list<array<string, string>> $instantRows
     *
     * @return array<string, int> version => profiles seen over 28 days, at the latest snapshot
     */
    public static function latestVersions(array $instantRows): array
    {
        $latest = null;
        foreach ($instantRows as $row) {
            if ($latest === null || $row['snapshot_date'] > $latest) {
                $latest = $row['snapshot_date'];
            }
        }
        $versions = [];
        foreach ($instantRows as $row) {
            if ($row['dimension'] === 'version_app' && $row['snapshot_date'] === $latest) {
                $versions[$row['dimension_value']] = (int) $row['value'];
            }
        }
        arsort($versions);

        return $versions;
    }
}
