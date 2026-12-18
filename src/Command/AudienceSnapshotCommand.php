<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AudienceSnapshotRepository;
use App\Service\Audience\HubAudienceMeasurer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Weekly audience snapshot of the hub - run by the host's root crontab
 * (see scripts/site-stats/publish-audience.sh), like app:db:prune.
 *
 * Writes the day's aggregate figures to audience_snapshot. Run twice the
 * same UTC day, it replaces that day's figures: never a duplicate, and the
 * later measurement wins.
 */
#[AsCommand(
    name: 'app:audience:snapshot',
    description: 'Record today\'s aggregate audience figures of the hub',
)]
class AudienceSnapshotCommand extends Command
{
    public function __construct(
        private readonly HubAudienceMeasurer $measurer,
        private readonly AudienceSnapshotRepository $snapshots,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $rows = $this->measurer->measure($now);
        $written = $this->snapshots->replaceDay(HubAudienceMeasurer::SOURCE, $now, $rows);

        $io->success(sprintf('Audience snapshot of %s: %d figure(s) recorded.', $now->format('Y-m-d H:i'), $written));

        return Command::SUCCESS;
    }
}
