<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AudienceSnapshotRepository;
use App\Service\Audience\AudienceRow;
use App\Service\Audience\HubAudienceMeasurer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the audience figures as the analyst's long-format CSV.
 *
 * By default the CSV goes to standard output: in production the command
 * runs inside the hub container, which cannot see the host folder served
 * at https://bibliogenius.org/stats/, so a host script redirects it there
 * and renames it into place (scripts/site-stats/publish-audience.sh).
 * --output writes the file directly, atomically (temporary file in the
 * same folder, then rename), for development and tests.
 *
 * Columns and codes are those of the extract sent to the analyst on
 * 2026-12-10: changing them breaks the analyst's tools. Hub figures name
 * the table they come from; store figures (app:audience:import) name the
 * store report and keep the note written when they were collected.
 */
#[AsCommand(
    name: 'app:audience:export',
    description: 'Write the audience figures as a long-format CSV (stdout, or --output)',
)]
class AudienceExportCommand extends Command
{
    public const HEADER = [
        'date_debut', 'date_fin', 'granularite', 'source', 'plateforme', 'metrique',
        'dimension', 'valeur_dimension', 'valeur', 'unite', 'fichier_source', 'note',
    ];

    private const FILE_SOURCE = 'audience_snapshot';

    public function __construct(
        private readonly AudienceSnapshotRepository $snapshots,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write the CSV to this file instead of standard output');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $csv = $this->buildCsv($this->snapshots->findLatestPerPeriod());

        $path = $input->getOption('output');
        if (!is_string($path) || $path === '') {
            $output->write($csv, false, OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            self::writeAtomically($path, $csv);
        } catch (\RuntimeException $e) {
            $stderr->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }
        $stderr->writeln(sprintf('Audience CSV written to %s.', $path));

        return Command::SUCCESS;
    }

    /**
     * @param list<array<string, string>> $rows
     */
    public function buildCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open a temporary stream.');
        }
        fputcsv($handle, self::HEADER, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, [
                $row['period_start'],
                $row['period_end'],
                $row['granularity'],
                $row['source'],
                $row['platform'],
                $row['metric'],
                $row['dimension'],
                $row['dimension_value'],
                self::formatNumber((string) $row['value']),
                $row['unit'],
                $row['source'] === HubAudienceMeasurer::SOURCE ? self::FILE_SOURCE : ($row['source_file'] ?? ''),
                self::note($row),
            ], ',', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /** See AudienceRow::formatNumber(). */
    public static function formatNumber(string $value): string
    {
        return AudienceRow::formatNumber($value);
    }

    /**
     * @param array<string, string> $row
     */
    private static function note(array $row): string
    {
        if ($row['source'] !== HubAudienceMeasurer::SOURCE) {
            // Store figures carry the note written when they were collected.
            return $row['note'] ?? '';
        }
        if ($row['granularity'] === AudienceRow::GRANULARITY_WEEK) {
            return sprintf(
                'profils encore presents au releve du %s : semaines anciennes sous-estimees (nettoyage des inactifs)',
                (new \DateTimeImmutable($row['snapshot_date']))->format('d/m/Y'),
            );
        }

        return sprintf('releve automatique, %s UTC', $row['taken_time']);
    }

    /**
     * Temporary file in the destination folder, then rename(): on one
     * filesystem the rename is atomic, so a reader gets either the former
     * file or the complete new one, never a partial write.
     */
    public static function writeAtomically(string $path, string $content): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException(sprintf('Folder %s does not exist or is not writable.', $dir));
        }
        // Unique and dot-prefixed: two runs never share it, Caddy never serves it.
        $tmp = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(6));
        try {
            if (file_put_contents($tmp, $content) !== strlen($content)) {
                throw new \RuntimeException(sprintf('Cannot write %s.', $tmp));
            }
            if (!rename($tmp, $path)) {
                throw new \RuntimeException(sprintf('Cannot rename %s to %s.', $tmp, $path));
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
