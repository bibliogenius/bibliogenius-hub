<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CoverTakedownService;
use App\Service\DirectoryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Takes a directory cover down at a rights holder's request, durably.
 *
 *   app:cover-block add <nodeId> <bookId> [--reason=...]  block + delete the file
 *   app:cover-block remove <nodeId> <bookId>              lift the block
 *   app:cover-block list
 *
 * Deleting the file alone does not hold: the owner's app re-sends its covers
 * on the next launch. The upload route therefore acknowledges a blocked cover
 * without storing it. A lifted block takes effect at the owner's next upload.
 * The block covers the hub directory only, never the owner's device or the
 * contacts it shares with directly. The back office page does the same
 * through the same service, and can also find the ids from an ISBN.
 */
#[AsCommand(
    name: 'app:cover-block',
    description: 'Block, unblock or list directory covers taken down at a rights holder\'s request',
)]
class CoverBlockCommand extends Command
{
    public function __construct(
        private readonly CoverTakedownService $takedowns,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'add, remove or list')
            ->addArgument('nodeId', InputArgument::OPTIONAL, 'Library node id (directory profile)')
            ->addArgument('bookId', InputArgument::OPTIONAL, 'Book id as it appears in the cover URL')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Who asked and when, for the record (add only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $action = (string) $input->getArgument('action');

        if ($action === 'list') {
            return $this->list($io);
        }

        if ($action !== 'add' && $action !== 'remove') {
            $io->error(sprintf('Unknown action "%s": expected add, remove or list.', $action));
            return Command::INVALID;
        }

        $nodeId = (string) $input->getArgument('nodeId');
        $bookId = (string) $input->getArgument('bookId');
        if (!DirectoryService::isCoverTarget($nodeId, $bookId)) {
            $io->error('Invalid node id or book id. Copy both from the cover URL: /api/directory/<nodeId>/covers/<bookId>.');
            return Command::INVALID;
        }

        return $action === 'add'
            ? $this->add($io, $nodeId, $bookId, $input->getOption('reason'))
            : $this->remove($io, $nodeId, $bookId);
    }

    private function add(SymfonyStyle $io, string $nodeId, string $bookId, mixed $reason): int
    {
        $outcome = $this->takedowns->block($nodeId, $bookId, is_string($reason) ? $reason : null);

        $io->success(sprintf(
            '%s %s/%s, %s.',
            $outcome['created'] ? 'Blocked' : 'Already blocked',
            $nodeId,
            $bookId,
            $outcome['file_deleted'] ? 'file deleted' : 'no file stored',
        ));

        return Command::SUCCESS;
    }

    private function remove(SymfonyStyle $io, string $nodeId, string $bookId): int
    {
        if (!$this->takedowns->unblock($nodeId, $bookId)) {
            $io->error(sprintf('%s/%s is not blocked.', $nodeId, $bookId));
            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Unblocked %s/%s. The cover comes back at the owner\'s next upload.',
            $nodeId,
            $bookId,
        ));

        return Command::SUCCESS;
    }

    private function list(SymfonyStyle $io): int
    {
        $rows = $this->takedowns->blocks();
        if ($rows === []) {
            $io->writeln('No blocked cover.');
            return Command::SUCCESS;
        }

        $io->table(
            ['Node id', 'Book id', 'Blocked at', 'Reason'],
            array_map(
                static fn (array $row): array => [$row['node_id'], $row['book_id'], $row['created_at'], $row['reason'] ?? ''],
                $rows,
            ),
        );

        return Command::SUCCESS;
    }
}
