<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\AudienceExportCommand;
use App\Repository\AudienceSnapshotRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Freezes the analyst's CSV: the header and codes of the extract sent on
 * 2026-12-10 (the analyst's tools are built on them), dot decimals, no
 * identifying column or value, and an atomic write with --output.
 */
final class AudienceExportCommandTest extends TestCase
{
    /** First line of _notes/analyste-metriques/audience_2026-12-10.csv. */
    private const EXTRACT_HEADER = 'date_debut,date_fin,granularite,source,plateforme,metrique,dimension,valeur_dimension,valeur,unite,fichier_source,note';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/audience-export-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir);
    }

    /**
     * @return list<array<string, string>>
     */
    private static function storedRows(): array
    {
        $instant = static fn (string $metric, string $value, string $unit, string $dimension = '', string $dimensionValue = 'TOTAL') => [
            'period_start' => '2026-12-18', 'period_end' => '2026-12-18', 'granularity' => 'instantane',
            'source' => 'hub', 'platform' => 'toutes', 'metric' => $metric, 'dimension' => $dimension,
            'dimension_value' => $dimensionValue, 'value' => $value, 'unit' => $unit,
            'snapshot_date' => '2026-12-18', 'taken_time' => '06:00',
        ];

        return [
            $instant('hub_messageries', '504.0000', 'messageries'),
            $instant('hub_profils_inscrits', '513.0000', 'profils'),
            $instant('hub_profils_vus_28j', '20.0000', 'profils', 'version_app', '1.5.0'),
            [
                'period_start' => '2026-12-14', 'period_end' => '2026-12-18', 'granularity' => 'semaine',
                'source' => 'hub', 'platform' => 'toutes', 'metric' => 'hub_nouveaux_profils', 'dimension' => '',
                'dimension_value' => 'TOTAL', 'value' => '4.0000', 'unit' => 'profils',
                'snapshot_date' => '2026-12-18', 'taken_time' => '06:00',
            ],
        ];
    }

    private function tester(): CommandTester
    {
        $repository = $this->createStub(AudienceSnapshotRepository::class);
        $repository->method('findLatestPerPeriod')->willReturn(self::storedRows());

        $application = new Application();
        $application->add(new AudienceExportCommand($repository));

        return new CommandTester($application->find('app:audience:export'));
    }

    public function testStdoutCarriesTheExtractFormat(): void
    {
        $tester = $this->tester();
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $lines = explode("\n", rtrim($tester->getDisplay(), "\n"));
        self::assertSame(self::EXTRACT_HEADER, $lines[0]);
        self::assertCount(5, $lines);
        self::assertSame(
            '2026-12-18,2026-12-18,instantane,hub,toutes,hub_profils_inscrits,,TOTAL,513,profils,audience_snapshot,"releve automatique, 06:00 UTC"',
            $lines[2],
        );
        self::assertSame(
            '2026-12-18,2026-12-18,instantane,hub,toutes,hub_profils_vus_28j,version_app,1.5.0,20,profils,audience_snapshot,"releve automatique, 06:00 UTC"',
            $lines[3],
        );
        self::assertStringStartsWith('2026-12-14,2026-12-18,semaine,hub,toutes,hub_nouveaux_profils,,TOTAL,4,profils,audience_snapshot,', $lines[4]);
        self::assertStringContainsString('sous-estimees', $lines[4]);
    }

    public function testEveryRowHasTwelveColumnsHubCodesAndNoIdentifier(): void
    {
        $tester = $this->tester();
        $tester->execute([]);

        $handle = fopen('php://memory', 'w+');
        fwrite($handle, $tester->getDisplay());
        rewind($handle);
        $header = fgetcsv($handle, null, ',', '"', '');
        while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
            self::assertCount(count($header), $fields);
            $row = array_combine($header, $fields);
            self::assertMatchesRegularExpression('/^hub_[a-z0-9_]+$/', $row['metrique']);
            self::assertMatchesRegularExpression('/^\d+(\.\d+)?$/', $row['valeur'], 'Numbers use a dot, never a comma.');
            self::assertMatchesRegularExpression('/^(TOTAL|unknown|other|\d{1,3}\.\d{1,3}\.\d{1,3})$/', $row['valeur_dimension']);
        }
        fclose($handle);
    }

    public function testStoreRowsKeepTheirReportNoteAndDotDecimal(): void
    {
        $store = static fn (string $source, string $platform, string $metric, string $value, string $unit, string $file, string $note) => [
            'period_start' => '2026-12-01', 'period_end' => '2026-12-01', 'granularity' => 'jour',
            'source' => $source, 'platform' => $platform, 'metric' => $metric, 'dimension' => '',
            'dimension_value' => 'TOTAL', 'value' => $value, 'unit' => $unit,
            'snapshot_date' => '2026-12-18', 'taken_time' => '09:12', 'source_file' => $file, 'note' => $note,
        ];
        $csv = (new AudienceExportCommand($this->createStub(AudienceSnapshotRepository::class)))->buildCsv([
            $store('google_play', 'android', 'play_acquisitions_appareils', '3.0000', 'appareils', 'stats/installs/installs_com.bibliogenius.app_202612_overview.csv', ''),
            $store('app_store', 'ios_ipados_macos', 'apple_taux_accord_partage', '1.6100', 'pourcent', 'App Store Opt-in', 'Users Opting-In / Downloading Users x 100'),
        ]);
        $lines = explode("\n", rtrim($csv, "\n"));

        self::assertSame('2026-12-01,2026-12-01,jour,google_play,android,play_acquisitions_appareils,,TOTAL,3,appareils,stats/installs/installs_com.bibliogenius.app_202612_overview.csv,', $lines[1]);
        self::assertSame('2026-12-01,2026-12-01,jour,app_store,ios_ipados_macos,apple_taux_accord_partage,,TOTAL,1.61,pourcent,"App Store Opt-in","Users Opting-In / Downloading Users x 100"', $lines[2]);
    }

    public function testFormatNumber(): void
    {
        self::assertSame('513', AudienceExportCommand::formatNumber('513.0000'));
        self::assertSame('1.61', AudienceExportCommand::formatNumber('1.6100'));
        self::assertSame('0', AudienceExportCommand::formatNumber('0.0000'));
        self::assertSame('42', AudienceExportCommand::formatNumber('42'));
    }

    public function testOutputOptionWritesTheFileAndLeavesNoTemporaryFile(): void
    {
        $path = $this->dir . '/audience.csv';
        file_put_contents($path, "previous\n");

        $tester = $this->tester();
        $tester->execute(['--output' => $path]);
        $tester->assertCommandIsSuccessful();

        self::assertStringStartsWith(self::EXTRACT_HEADER . "\n", (string) file_get_contents($path));
        self::assertSame([], glob($this->dir . '/.audience.csv.*') ?: [], 'No temporary file is left behind.');
    }

    public function testOutputIntoAMissingFolderFailsWithoutWriting(): void
    {
        $tester = $this->tester();
        $tester->execute(['--output' => $this->dir . '/missing/audience.csv']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertDirectoryDoesNotExist($this->dir . '/missing');
    }
}
