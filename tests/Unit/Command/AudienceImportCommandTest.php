<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\AudienceImportCommand;
use App\Repository\AudienceSnapshotRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:audience:import through the real repository, over an in-memory
 * stand-in of the audience_snapshot table that applies the repository's
 * two statements (range DELETE, INSERT with the table's unique key) and
 * rolls back a failed transaction.
 */
final class AudienceImportCommandTest extends TestCase
{
    private const HEADER = 'date_debut,date_fin,granularite,source,plateforme,metrique,dimension,valeur_dimension,valeur,unite,fichier_source,note';

    /** @var list<array<string, mixed>> */
    private array $table = [];

    private function file(string ...$lines): string
    {
        return implode("\n", [self::HEADER, ...$lines]) . "\n";
    }

    private static function play(string $day, int $value, string $metric = 'play_acquisitions_appareils'): string
    {
        return sprintf('%s,%s,jour,google_play,android,%s,,TOTAL,%d,appareils,stats/installs/installs_com.bibliogenius.app_202612_overview.csv,', $day, $day, $metric, $value);
    }

    private static function apple(string $day, string $value): string
    {
        return sprintf('%s,%s,jour,app_store,ios_ipados_macos,apple_premiers_telechargements,,TOTAL,%s,telechargements,App Store Downloads,', $day, $day, $value);
    }

    private function connection(): Connection
    {
        $conn = $this->createStub(Connection::class);
        $conn->method('transactional')->willReturnCallback(function (\Closure $fn) use ($conn) {
            $saved = $this->table;
            try {
                return $fn($conn);
            } catch (\Throwable $e) {
                $this->table = $saved;
                throw $e;
            }
        });
        $conn->method('executeStatement')->willReturnCallback(function (string $sql, array $params) {
            self::assertSame('DELETE FROM audience_snapshot WHERE source = ? AND metric = ? AND period_start BETWEEN ? AND ?', $sql);
            [$source, $metric, $first, $last] = $params;
            $before = count($this->table);
            $this->table = array_values(array_filter(
                $this->table,
                static fn (array $r) => !($r['source'] === $source && $r['metric'] === $metric && $r['period_start'] >= $first && $r['period_start'] <= $last),
            ));

            return $before - count($this->table);
        });
        $conn->method('insert')->willReturnCallback(function (string $table, array $data) {
            $key = static fn (array $r) => implode('|', [$r['snapshot_date'], $r['source'], $r['platform'], $r['metric'], $r['dimension'], $r['dimension_value'], $r['granularity'], $r['period_start']]);
            foreach ($this->table as $row) {
                if ($key($row) === $key($data)) {
                    throw new \RuntimeException('unique violation');
                }
            }
            $this->table[] = $data;

            return 1;
        });

        return $conn;
    }

    private function importFile(string $content): CommandTester
    {
        $path = tempnam(sys_get_temp_dir(), 'audience-import-');
        file_put_contents($path, $content);
        try {
            $application = new Application();
            $application->add(new AudienceImportCommand(new AudienceSnapshotRepository($this->connection())));
            $tester = new CommandTester($application->find('app:audience:import'));
            $tester->execute(['file' => $path]);

            return $tester;
        } finally {
            unlink($path);
        }
    }

    /**
     * @return list<string> source|metric|period_start|value, sorted
     */
    private function figures(): array
    {
        $figures = array_map(static fn (array $r) => implode('|', [$r['source'], $r['metric'], $r['period_start'], (string) $r['value']]), $this->table);
        sort($figures);

        return $figures;
    }

    public function testValidFileIsStoredWithItsReportAndNote(): void
    {
        $tester = $this->importFile($this->file(self::play('2026-12-01', 3), self::apple('2026-12-01', '2')));

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 figure(s) imported', $tester->getDisplay());
        self::assertSame(['app_store|apple_premiers_telechargements|2026-12-01|2', 'google_play|play_acquisitions_appareils|2026-12-01|3'], $this->figures());
        self::assertSame('stats/installs/installs_com.bibliogenius.app_202612_overview.csv', $this->table[0]['source_file']);
    }

    public function testStandardInputIsRead(): void
    {
        $application = new Application();
        $application->add(new AudienceImportCommand(new AudienceSnapshotRepository($this->connection())));
        $tester = new CommandTester($application->find('app:audience:import'));
        $tester->setInputs([rtrim($this->file(self::play('2026-12-01', 3)), "\n")]);
        $tester->execute(['file' => '-']);

        $tester->assertCommandIsSuccessful();
        self::assertSame(['google_play|play_acquisitions_appareils|2026-12-01|3'], $this->figures());
    }

    public function testSameFileTwiceGivesTheSameRows(): void
    {
        $file = $this->file(self::play('2026-12-01', 3), self::play('2026-12-02', 1), self::apple('2026-12-01', '2'));

        $this->importFile($file)->assertCommandIsSuccessful();
        $first = $this->figures();
        $this->importFile($file)->assertCommandIsSuccessful();

        self::assertSame($first, $this->figures());
        self::assertCount(3, $this->table);
    }

    public function testLaterFileReplacesItsPeriodsOnlyAndNeverTheOtherSource(): void
    {
        $this->importFile($this->file(self::play('2026-11-30', 5), self::play('2026-12-01', 3), self::apple('2026-12-01', '2')))->assertCommandIsSuccessful();

        // Fresher Play report for 01/12-02/12 only, no App Store line.
        $this->importFile($this->file(self::play('2026-12-01', 4), self::play('2026-12-02', 1)))->assertCommandIsSuccessful();

        self::assertSame([
            'app_store|apple_premiers_telechargements|2026-12-01|2',
            'google_play|play_acquisitions_appareils|2026-11-30|5',
            'google_play|play_acquisitions_appareils|2026-12-01|4',
            'google_play|play_acquisitions_appareils|2026-12-02|1',
        ], $this->figures());
    }

    public function testValueMaskedInALaterReportDisappears(): void
    {
        $this->importFile($this->file(self::play('2026-12-01', 3), self::play('2026-12-02', 2), self::play('2026-12-03', 1)))->assertCommandIsSuccessful();
        $this->importFile($this->file(self::play('2026-12-01', 3), self::play('2026-12-03', 1)))->assertCommandIsSuccessful();

        self::assertNotContains('google_play|play_acquisitions_appareils|2026-12-02|2', $this->figures());
    }

    public function testInvalidLineStoresNothing(): void
    {
        $this->importFile($this->file(self::play('2026-12-01', 3)))->assertCommandIsSuccessful();
        $before = $this->figures();

        $tester = $this->importFile($this->file(self::play('2026-12-01', 9), self::apple('2026-12-01', '1,5')));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Nothing imported', $tester->getDisplay());
        self::assertStringContainsString('Line 3', $tester->getDisplay());
        self::assertSame($before, $this->figures());
    }

    public function testHubSourceIsRefused(): void
    {
        $tester = $this->importFile($this->file('2026-12-18,2026-12-18,instantane,hub,toutes,hub_profils_inscrits,,TOTAL,999,profils,x,'));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('app:audience:snapshot', $tester->getDisplay());
        self::assertSame([], $this->table);
    }

    public function testDecimalValueIsStored(): void
    {
        $this->importFile($this->file('2026-12-01,2026-12-01,jour,app_store,ios_ipados_macos,apple_taux_accord_partage,,TOTAL,1.61,pourcent,App Store Opt-in,'))->assertCommandIsSuccessful();

        self::assertSame('1.61', $this->table[0]['value']);
    }

    public function testMissingFileFails(): void
    {
        $application = new Application();
        $application->add(new AudienceImportCommand(new AudienceSnapshotRepository($this->connection())));
        $tester = new CommandTester($application->find('app:audience:import'));
        $tester->execute(['file' => '/nonexistent/audience.csv']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame([], $this->table);
    }
}
