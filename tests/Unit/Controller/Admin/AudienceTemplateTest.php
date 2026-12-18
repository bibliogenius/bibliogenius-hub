<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Admin;

use App\Service\Audience\AudienceSeries;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;

/**
 * Renders the real audience page from stored rows shaped by AudienceSeries:
 * weekly and monthly series, the visible warning that older new-profile
 * counts are underestimated, and the stale-cron notice.
 */
final class AudienceTemplateTest extends TestCase
{
    /**
     * @return list<array<string, string>>
     */
    private static function instantRows(): array
    {
        return [
            ['snapshot_date' => '2026-12-11', 'metric' => 'hub_profils_vus_28j', 'dimension' => '', 'dimension_value' => 'TOTAL', 'value' => '170.0000'],
            ['snapshot_date' => '2026-12-18', 'metric' => 'hub_profils_vus_28j', 'dimension' => '', 'dimension_value' => 'TOTAL', 'value' => '166.0000'],
            ['snapshot_date' => '2026-12-18', 'metric' => 'hub_profils_vus_28j', 'dimension' => 'version_app', 'dimension_value' => '1.7.0', 'value' => '40.0000'],
            ['snapshot_date' => '2026-11-27', 'metric' => 'hub_profils_vus_28j', 'dimension' => '', 'dimension_value' => 'TOTAL', 'value' => '179.0000'],
        ];
    }

    private function render(bool $stale, ?string $lastTakenAt = '2026-12-18 06:00:00'): string
    {
        $twig = new Environment(
            new ChainLoader([
                new ArrayLoader(['@EasyAdmin/page/content.html.twig' => '{% block main %}{% endblock %}']),
                new FilesystemLoader(dirname(__DIR__, 4) . '/templates'),
            ]),
            ['strict_variables' => true, 'autoescape' => 'html'],
        );
        $bySnapshot = AudienceSeries::bySnapshot(self::instantRows());
        $weeks = [
            ['period_start' => '2026-12-14', 'period_end' => '2026-12-18', 'value' => '4.0000'],
            ['period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'value' => '6.0000'],
            ['period_start' => '2026-11-23', 'period_end' => '2026-11-29', 'value' => '5.0000'],
        ];

        return $twig->render('admin/audience.html.twig', [
            'columns' => AudienceSeries::COLUMNS,
            'by_snapshot' => $bySnapshot,
            'by_month' => AudienceSeries::byMonth($bySnapshot),
            'weeks' => $weeks,
            'new_profiles_by_month' => AudienceSeries::newProfilesByMonth($weeks),
            'versions' => AudienceSeries::latestVersions(self::instantRows()),
            'last_taken_at' => $lastTakenAt,
            'stale' => $stale,
            'stale_after_days' => 8,
            'stores' => [
                'google_play' => AudienceSeries::storeDays('google_play', [
                    ['period_start' => '2026-12-01', 'metric' => 'play_acquisitions_appareils', 'value' => '3.0000'],
                    ['period_start' => '2026-12-02', 'metric' => 'play_acquisitions_appareils', 'value' => '1.0000'],
                ]) + ['imported_at' => '2026-12-18 09:12:00'],
                'app_store' => AudienceSeries::storeDays('app_store', [
                    ['period_start' => '2026-12-01', 'metric' => 'apple_taux_accord_partage', 'value' => '1.6100'],
                ]) + ['imported_at' => null],
            ],
        ]);
    }

    public function testSeriesAndUndercountNoticeAreShown(): void
    {
        $html = $this->render(false);

        self::assertStringContainsString('<th scope="row">2026-12-18</th>', $html);
        self::assertStringContainsString('underestimated', $html);
        self::assertStringContainsString('data-utc="2026-12-18T06:00:00Z"', $html);
        self::assertStringNotContainsString('cron is probably not running', $html);
        self::assertStringContainsString('<th scope="row">1.7.0</th><td class="text-end">40</td>', $html);
    }

    public function testStoreSectionsShowDailyTotalsOfReportedMetricsOnly(): void
    {
        $html = $this->render(false);

        self::assertStringContainsString('Google Play (Android)', $html);
        self::assertStringContainsString('<th scope="col" class="text-end">Device acquisitions</th>', $html);
        self::assertStringNotContainsString('Device losses', $html, 'A metric the store did not report has no empty column.');
        self::assertStringContainsString('<th scope="row">2026-12-02</th>', $html);
        self::assertLessThan(strpos($html, '<th scope="row">2026-12-01</th>'), strpos($html, '<th scope="row">2026-12-02</th>'), 'Newest day first.');
        self::assertStringContainsString('<td class="text-end">1.61</td>', $html);
        self::assertStringContainsString('No import yet.', $html);
        self::assertStringContainsString('data-utc="2026-12-18T09:12:00Z"', $html);
    }

    public function testMonthShowsItsLastSnapshotAndSumsNewProfilesByWeekStart(): void
    {
        $bySnapshot = AudienceSeries::bySnapshot(self::instantRows());
        $months = AudienceSeries::byMonth($bySnapshot);

        self::assertSame(['2026-12', '2026-11'], array_keys($months));
        self::assertSame('2026-12-18', $months['2026-12']['as_of']);
        self::assertSame(166, $months['2026-12']['figures']['hub_profils_vus_28j']);
        self::assertArrayNotHasKey('version_app', $months['2026-12']['figures']);

        self::assertSame(
            ['2026-12' => 4, '2026-11' => 11],
            AudienceSeries::newProfilesByMonth([
                ['period_start' => '2026-12-14', 'period_end' => '2026-12-18', 'value' => '4.0000'],
                ['period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'value' => '6.0000'],
                ['period_start' => '2026-11-23', 'period_end' => '2026-11-29', 'value' => '5.0000'],
            ]),
        );
    }

    public function testVersionsComeFromTheLatestSnapshotEvenWhenItHasNone(): void
    {
        $rows = self::instantRows();
        $rows[] = ['snapshot_date' => '2026-12-25', 'metric' => 'hub_profils_vus_28j', 'dimension' => '', 'dimension_value' => 'TOTAL', 'value' => '0.0000'];

        self::assertSame([], AudienceSeries::latestVersions($rows));
        self::assertSame(['1.7.0' => 40], AudienceSeries::latestVersions(self::instantRows()));
    }

    public function testStaleAndMissingSnapshotsAreFlagged(): void
    {
        self::assertStringContainsString('cron is probably not running', $this->render(true));
        self::assertStringContainsString('No snapshot yet', $this->render(true, null));
    }
}
