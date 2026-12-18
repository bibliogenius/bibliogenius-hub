<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AudienceSnapshotRepository;
use App\Service\Audience\StoreAudienceFile;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Imports the store figures (Google Play, App Store) collected on the
 * maintainer's machine by `make audience-fetch`, in the long format of the
 * analyst's CSV. No store credential ever reaches the server: the file
 * holds aggregates only, and arrives over the SSH connection, usually on
 * standard input (`make audience-push`):
 *
 *   ssh hub-vps 'docker exec -i hub-prod php bin/console app:audience:import -' < file.csv
 *
 * The whole file is checked first (StoreAudienceFile): one invalid line
 * and nothing is stored. Importing the same file twice leaves the same
 * rows (AudienceSnapshotRepository::replacePeriods).
 */
#[AsCommand(
    name: 'app:audience:import',
    description: 'Import store audience figures (long-format CSV, "-" for standard input)',
)]
class AudienceImportCommand extends Command
{
    public function __construct(
        private readonly AudienceSnapshotRepository $snapshots,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'CSV file to import, or "-" to read standard input');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $content = $this->read((string) $input->getArgument('file'), $input);
        if ($content === null) {
            $io->error('Cannot read the file.');

            return Command::FAILURE;
        }

        try {
            $bySource = StoreAudienceFile::parse($content);
        } catch (\InvalidArgumentException $e) {
            $io->error('Nothing imported. ' . $e->getMessage());

            return Command::FAILURE;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $written = $this->snapshots->replacePeriods($bySource, $now);

        foreach ($bySource as $source => $rows) {
            $starts = array_map(static fn ($row) => $row->periodStart, $rows);
            $io->writeln(sprintf('%s: %d figure(s), %s to %s.', $source, count($rows), min($starts), max($starts)));
        }
        $io->success(sprintf('%d figure(s) imported.', $written));

        return Command::SUCCESS;
    }

    private function read(string $file, InputInterface $input): ?string
    {
        if ($file === '-') {
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            $stream ??= fopen('php://stdin', 'r');
            if ($stream === false) {
                return null;
            }
            // One byte past the limit is enough to refuse an oversized file.
            $content = stream_get_contents($stream, StoreAudienceFile::MAX_BYTES + 1);

            return $content === false ? null : $content;
        }
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $content = file_get_contents($file, false, null, 0, StoreAudienceFile::MAX_BYTES + 1);

        return $content === false ? null : $content;
    }
}
