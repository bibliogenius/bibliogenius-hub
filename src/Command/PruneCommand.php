<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\BorrowRequestRepository;
use App\Repository\Deposit404LogRepository;
use App\Repository\DirectoryHealthRepository;
use App\Repository\DiscoveryCacheRepository;
use App\Repository\InviteTokenRepository;
use App\Repository\LibraryProfileRepository;
use App\Repository\RelayMailboxRepository;
use App\Service\CoverStorage;
use App\Service\DirectoryService;
use App\Service\HubEventLogger;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Nightly database pruning - run via cron to keep tables lean.
 *
 * Tables covered:
 *   relay_messages        - TTL 7 days  (E2EE blobs, largest table)
 *   relay_mailboxes       - TTL 90 days (last_accessed or created_at)
 *   invite_tokens         - TTL 30 days
 *   registration_failures - TTL 90 days (audit trail)
 *   hub_events            - TTL 30 days + cap 1000 rows
 *   deposit_404_log       - TTL 30 days (aggregated, so cap is implicit)
 *   cached_catalogs       - per-row expires_at (ADR-027 catalog cache), plus
 *                           every catalog nobody may read (unlisted, no follow)
 *                           past a 7-day grace period, and its covers
 *   orphan_covers         - catalog-driven filesystem sweep (ADR-033)
 *   cover_upload_leftovers - temporary files of interrupted cover uploads,
 *                           by age (ADR-077)
 *   discovery_cache       - per-row expires_at + payload byte cap (ADR-060)
 *   borrow_requests       - per-row expires_at (ADR-018); each row says who
 *                           asked which book of whom, so it must not outlive
 *                           its expiry on a hub too quiet to hit the 1-in-50
 *                           cleanup on request creation
 */
#[AsCommand(
    name: 'app:db:prune',
    description: 'Prune stale rows from all time-bounded tables',
)]
class PruneCommand extends Command
{
    private const RELAY_MESSAGE_TTL_DAYS = 7;
    private const RELAY_MAILBOX_TTL_DAYS = 90;
    private const INVITE_TOKEN_TTL_DAYS = 30;
    private const REGISTRATION_FAILURE_TTL_DAYS = 90;
    private const HUB_EVENTS_TTL_DAYS = 30;
    private const HUB_EVENTS_MAX_ROWS = 1000;
    private const DEPOSIT_404_LOG_TTL_DAYS = 30;

    /**
     * Byte budget of the pooled discovery cache (ADR-060). The 30-day TTL
     * bounds nothing under sustained pressure, so the payloads are capped
     * too: measured, an author bibliography weighs about 26 KB and a
     * series about 5 KB, so this budget holds several thousand resolved
     * entities, far past organic need.
     *
     * This counts UNCOMPRESSED payload bytes, which is what the budget
     * query sums; on disk the table is materially smaller because
     * Postgres compresses TOASTed text, measured at about 2.6x on real
     * resolver payloads. Read 128 MB here as roughly 50 MB of VPS disk.
     */
    private const DISCOVERY_CACHE_MAX_PAYLOAD_BYTES = 128 * 1024 * 1024;

    public function __construct(
        private readonly Connection $connection,
        private readonly InviteTokenRepository $inviteTokenRepository,
        private readonly Deposit404LogRepository $deposit404LogRepository,
        private readonly DirectoryService $directoryService,
        private readonly LibraryProfileRepository $profileRepository,
        private readonly RelayMailboxRepository $relayMailboxRepository,
        private readonly DiscoveryCacheRepository $discoveryCacheRepository,
        private readonly BorrowRequestRepository $borrowRequestRepository,
        private readonly DirectoryHealthRepository $directoryHealth,
        private readonly HubEventLogger $eventLogger,
        private readonly CoverStorage $coverStorage,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(int:default:catalog_coverage_alert_threshold_default:CATALOG_COVERAGE_ALERT_THRESHOLD)%')]
        private readonly int $catalogCoverageAlertThreshold = 40,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(int:default:discovery_drift_alert_threshold_default:DISCOVERY_DRIFT_ALERT_THRESHOLD)%')]
        private readonly int $discoveryDriftAlertThreshold = 50,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('BiblioGenius DB prune');

        $perTable = [
            'relay_messages' => $this->pruneRelayMessages($io),
            'relay_mailboxes' => $this->pruneRelayMailboxes($io),
            'invite_tokens' => $this->pruneInviteTokens($io),
            'registration_failures' => $this->pruneRegistrationFailures($io),
            'hub_events' => $this->pruneHubEvents($io),
            'deposit_404_log' => $this->pruneDeposit404Log($io),
            'cached_catalogs' => $this->pruneCachedCatalogs($io),
            'unshared_catalogs' => $this->pruneUnsharedCatalogs($io),
            // After the catalog purge: it keeps every node with a catalog row.
            'unshared_covers' => $this->pruneUnsharedCovers($io),
            'orphan_covers' => $this->pruneOrphanCovers($io),
            'cover_upload_leftovers' => $this->pruneCoverUploadLeftovers($io),
            'discovery_cache' => $this->pruneDiscoveryCache($io),
            'borrow_requests' => $this->pruneBorrowRequests($io),
        ];
        $total = array_sum($perTable);

        $this->logPruneRun($total, $perTable, $io);

        $this->checkCatalogCoverage($io);
        $this->checkDuplicateLibraries($io);
        $this->checkDiscoveryDrift($io);

        $io->success(sprintf('Done — %d rows deleted.', $total));

        return Command::SUCCESS;
    }

    /**
     * Duplicate-library check (ADR-055 phase 1): one catalog published under
     * two or more live node ids. Evaluated nightly for the same reason as the
     * coverage check, so the audit trail builds up whether or not anyone opens
     * the dashboard; that trail is the whole point of phase 1, which decides
     * later whether the case deserves a user-facing fix. Best-effort: a
     * monitoring failure must never fail the prune.
     */
    private function checkDuplicateLibraries(SymfonyStyle $io): void
    {
        try {
            $now = new \DateTimeImmutable();
            $duplicates = $this->directoryHealth->countDuplicateLiveLibraries($now);

            if (DirectoryHealthRepository::shouldEmitAlert(
                $duplicates,
                0,
                $this->directoryHealth->lastDuplicateLibraryAlertAt(),
                $now,
            )) {
                $this->eventLogger->warning('maintenance', 'duplicate_library_detected', [
                    'catalogs' => $duplicates,
                ]);
            }

            $io->writeln(sprintf(
                '  duplicate libraries: <info>%d catalog(s) on 2+ live nodes</info>',
                $duplicates,
            ));
        } catch (\Throwable $e) {
            $io->warning(sprintf('Duplicate library check failed: %s', $e->getMessage()));
        }
    }

    /**
     * Directory-health invariant check (ADR-027 keep-alive chain): the
     * dashboard evaluates it on render only, so this nightly pass makes the
     * coverage alert autonomous; the 24h dedup inside shouldEmitCoverageAlert
     * makes the double evaluation harmless. Runs after pruneCachedCatalogs so
     * the gap count reflects the post-prune state. Best-effort: a monitoring
     * failure must never fail the prune itself.
     */
    private function checkCatalogCoverage(SymfonyStyle $io): void
    {
        try {
            $now = new \DateTimeImmutable();
            $gaps = $this->directoryHealth->countCatalogCoverageGaps($now);

            if (DirectoryHealthRepository::shouldEmitCoverageAlert(
                $gaps,
                $this->catalogCoverageAlertThreshold,
                $this->directoryHealth->lastCoverageAlertAt(),
                $now,
            )) {
                $this->eventLogger->critical('maintenance', 'catalog_coverage_degraded', [
                    'count' => $gaps,
                ]);
            }

            $io->writeln(sprintf(
                '  catalog coverage: <info>%d gap(s)</info> (alert threshold %d)',
                $gaps,
                $this->catalogCoverageAlertThreshold,
            ));
        } catch (\Throwable $e) {
            $io->warning(sprintf('Catalog coverage check failed: %s', $e->getMessage()));
        }
    }

    /**
     * Record a marker event so the admin dashboard can display the age of the
     * last successful prune — the primary way to detect a broken VPS cron.
     *
     * Written with a direct INSERT rather than via HubEventLogger because the
     * logger sanitizes context to an allowlist that would strip per_table.
     */
    private function logPruneRun(int $total, array $perTable, SymfonyStyle $io): void
    {
        try {
            $this->connection->insert('hub_events', [
                'level' => 'info',
                'channel' => 'maintenance',
                'message' => 'prune_run',
                'context' => json_encode(
                    ['total_deleted' => $total, 'per_table' => $perTable],
                    JSON_UNESCAPED_UNICODE,
                ),
            ]);
        } catch (\Throwable $e) {
            $io->warning(sprintf('Failed to log prune_run event: %s', $e->getMessage()));
        }
    }

    private function pruneRelayMessages(SymfonyStyle $io): int
    {
        $deleted = (int) $this->connection->executeStatement(
            sprintf(
                "DELETE FROM relay_messages WHERE created_at < NOW() - INTERVAL '%d days'",
                self::RELAY_MESSAGE_TTL_DAYS,
            ),
        );
        $io->writeln(sprintf('  relay_messages   (%d-day TTL): <info>%d deleted</info>', self::RELAY_MESSAGE_TTL_DAYS, $deleted));

        return $deleted;
    }

    private function pruneRelayMailboxes(SymfonyStyle $io): int
    {
        $deleted = (int) $this->connection->executeStatement(
            sprintf(
                "DELETE FROM relay_mailboxes WHERE last_accessed IS NOT NULL AND last_accessed < NOW() - INTERVAL '%d days'",
                self::RELAY_MAILBOX_TTL_DAYS,
            ),
        );
        $deleted += (int) $this->connection->executeStatement(
            sprintf(
                "DELETE FROM relay_mailboxes WHERE last_accessed IS NULL AND created_at < NOW() - INTERVAL '%d days'",
                self::RELAY_MAILBOX_TTL_DAYS,
            ),
        );
        $io->writeln(sprintf('  relay_mailboxes  (%d-day TTL): <info>%d deleted</info>', self::RELAY_MAILBOX_TTL_DAYS, $deleted));

        // The profile side of the reference is soft (no FK): clear the
        // relay_mailbox_id of profiles whose mailbox was just deleted (or
        // vanished earlier), otherwise they pile up as orphan references on
        // the dashboard and never qualify for purgeStaleProfiles. Not counted
        // in the return value: these are cleared references, not deleted rows.
        $cleared = $this->relayMailboxRepository->clearDanglingProfileReferences();
        $io->writeln(sprintf('  profile mailbox refs (dangling): <info>%d cleared</info>', $cleared));

        return $deleted;
    }

    private function pruneInviteTokens(SymfonyStyle $io): int
    {
        $deleted = $this->inviteTokenRepository->deleteExpired(self::INVITE_TOKEN_TTL_DAYS);
        $io->writeln(sprintf('  invite_tokens    (%d-day TTL): <info>%d deleted</info>', self::INVITE_TOKEN_TTL_DAYS, $deleted));

        return $deleted;
    }

    private function pruneRegistrationFailures(SymfonyStyle $io): int
    {
        $deleted = (int) $this->connection->executeStatement(
            sprintf(
                "DELETE FROM registration_failures WHERE created_at < NOW() - INTERVAL '%d days'",
                self::REGISTRATION_FAILURE_TTL_DAYS,
            ),
        );
        $io->writeln(sprintf('  registration_failures (%d-day TTL): <info>%d deleted</info>', self::REGISTRATION_FAILURE_TTL_DAYS, $deleted));

        return $deleted;
    }

    private function pruneHubEvents(SymfonyStyle $io): int
    {
        $deleted = (int) $this->connection->executeStatement(
            sprintf(
                "DELETE FROM hub_events WHERE created_at < NOW() - INTERVAL '%d days'",
                self::HUB_EVENTS_TTL_DAYS,
            ),
        );

        // Secondary cap: keep at most MAX_ROWS newest entries.
        // Maintenance markers (e.g. prune_run) are exempt so that a noisy relay cannot
        // evict the observability signals the dashboard depends on.
        $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM hub_events');
        $capDeleted = 0;
        if ($count > self::HUB_EVENTS_MAX_ROWS) {
            $excess = $count - self::HUB_EVENTS_MAX_ROWS;
            $capDeleted = (int) $this->connection->executeStatement(
                "DELETE FROM hub_events WHERE id IN (SELECT id FROM hub_events WHERE channel <> 'maintenance' ORDER BY created_at ASC LIMIT $excess)",
            );
            if ($capDeleted > 0) {
                // State the frontier this cut landed on, so a monitoring
                // window can tell deleted events from events that never
                // happened. Same recorder as the logger's own cleanup,
                // which applies this very cap far more often than nightly.
                $this->eventLogger->recordCapCut($capDeleted);
            }
        }

        $io->writeln(sprintf(
            '  hub_events       (%d-day TTL, cap %d): <info>%d deleted</info>',
            self::HUB_EVENTS_TTL_DAYS,
            self::HUB_EVENTS_MAX_ROWS,
            $deleted + $capDeleted,
        ));

        return $deleted + $capDeleted;
    }

    private function pruneDeposit404Log(SymfonyStyle $io): int
    {
        $deleted = $this->deposit404LogRepository->pruneOlderThanDays(self::DEPOSIT_404_LOG_TTL_DAYS);
        $io->writeln(sprintf('  deposit_404_log  (%d-day TTL): <info>%d deleted</info>', self::DEPOSIT_404_LOG_TTL_DAYS, $deleted));

        return $deleted;
    }

    /**
     * Drops cached_catalogs rows whose per-row expires_at is in the past AND
     * whose owning profile has been inactive past the owner-inactivity window
     * (365 days, see LibraryProfileRepository): 1.0.x clients skip the
     * re-push of an unchanged catalog, so an active device can legitimately
     * sit behind an expired row.
     * Backstop for the in-process probabilistic cleanup
     * (DirectoryService::probabilisticCleanup): on a low-write hub the 1/50
     * roll rarely fires and expired rows accumulate. Production audit on
     * 2026-04-28 found 18/61 rows past their expires_at, the oldest by 4
     * days. This nightly prune guarantees an upper bound regardless of
     * write traffic.
     */
    private function pruneCachedCatalogs(SymfonyStyle $io): int
    {
        $deleted = $this->profileRepository->pruneExpiredCatalogs(new \DateTimeImmutable());
        $io->writeln(sprintf('  cached_catalogs  (per-row expires_at): <info>%d deleted</info>', $deleted));

        return $deleted;
    }

    /**
     * Drops the clear-text catalogs of unlisted libraries without any follow
     * row whose last push is older than the grace period
     * (LibraryProfileRepository::pruneUnsharedCatalogs): dormant and
     * abandoned installs, since active clients re-push on every launch.
     */
    private function pruneUnsharedCatalogs(SymfonyStyle $io): int
    {
        $deleted = $this->profileRepository->pruneUnsharedCatalogs(new \DateTimeImmutable());
        $io->writeln(sprintf(
            '  unshared_catalogs (no listing, no follow, %d-day grace): <info>%d deleted</info>',
            LibraryProfileRepository::UNSHARED_CATALOG_GRACE_DAYS,
            $deleted,
        ));

        return $deleted;
    }

    /**
     * Removes the cover directories left without catalog or audience
     * (DirectoryService::pruneUnsharedCovers). Counts directories, not files.
     * Best-effort like the orphan sweep: a filesystem or query failure must
     * not abort the other prune steps, and it deletes nothing.
     */
    private function pruneUnsharedCovers(SymfonyStyle $io): int
    {
        try {
            $deleted = $this->directoryService->pruneUnsharedCovers(new \DateTimeImmutable());
        } catch (\Throwable $e) {
            $io->warning(sprintf('Unshared cover sweep failed: %s', $e->getMessage()));
            $deleted = 0;
        }
        $io->writeln(sprintf('  unshared_covers  (directories, same rule): <info>%d deleted</info>', $deleted));

        return $deleted;
    }

    /**
     * Sweeps the staging directory of the cover uploads (ADR-077): a cover is
     * written there before being renamed into place, and an interrupted
     * upload leaves its temporary file behind, in a directory no other
     * cleaner lists. Best-effort like the other filesystem sweeps.
     */
    private function pruneCoverUploadLeftovers(SymfonyStyle $io): int
    {
        try {
            $deleted = $this->coverStorage->sweepStaging(new \DateTimeImmutable());
        } catch (\Throwable $e) {
            $io->warning(sprintf('Cover upload leftover sweep failed: %s', $e->getMessage()));
            $deleted = 0;
        }
        $io->writeln(sprintf(
            '  cover_upload_leftovers (older than %d min): <info>%d deleted</info>',
            intdiv(CoverStorage::STAGING_MAX_AGE_SECONDS, 60),
            $deleted,
        ));

        return $deleted;
    }

    /**
     * Expired discovery-cache rows (ADR-060): both TTL classes (30-day
     * resolved, 7-day negative) share the per-row expires_at. Expired rows
     * are already ignored at serve time; this sweep only keeps the table
     * lean.
     */
    private function pruneBorrowRequests(SymfonyStyle $io): int
    {
        $deleted = $this->borrowRequestRepository->pruneExpired();
        $io->writeln(sprintf('  borrow_requests  (expires_at): <info>%d deleted</info>', $deleted));

        return $deleted;
    }

    private function pruneDiscoveryCache(SymfonyStyle $io): int
    {
        $deleted = $this->discoveryCacheRepository->pruneExpired(new \DateTimeImmutable());

        // Secondary cap, by payload bytes: the pool is shared by every
        // reader and only the outbound budget limits how fast it can be
        // written, so a thirty-day TTL is not a size guarantee.
        $capDeleted = $this->discoveryCacheRepository->pruneOverBudget(
            self::DISCOVERY_CACHE_MAX_PAYLOAD_BYTES,
        );
        if ($capDeleted > 0) {
            // Reaching the cap is either real fleet growth or someone
            // flooding the resolver: both deserve to be visible in /admin
            // rather than inferred from a shrinking pool.
            $this->eventLogger->warning('maintenance', 'discovery_cache_over_budget', [
                'count' => $capDeleted,
            ]);
        }

        $io->writeln(sprintf(
            '  discovery_cache  (per-row expires_at, cap %d MB): <info>%d deleted</info>',
            intdiv(self::DISCOVERY_CACHE_MAX_PAYLOAD_BYTES, 1024 * 1024),
            $deleted + $capDeleted,
        ));

        return $deleted + $capDeleted;
    }

    /**
     * Source-drift tripwire (ADR-060 section 3.5): SPARQL schemas and API
     * shapes change silently, so a hub_events warning fires nightly past
     * the threshold and a quality regression shows up in /admin within a
     * day instead of as weeks of silently empty external cards.
     *
     * What it watches, since 2026-09-01, is the share of entities that
     * were identified at the source and came back empty, over the last
     * QUALITY_WINDOW_DAYS days rather than the last 24h: cold entity
     * fetches are rare, and a window too short leaves the alarm disarmed
     * for want of samples. The alert itself stays deduplicated to once per
     * 24h, so a lasting regression pages once a night, not once a week. It used to be the
     * share of non-resolved cache writes, which counted every anchor ISBN
     * the sources do not index and therefore alerted every single night on
     * a healthy pipeline; entityQualitySince() carries the full reasoning,
     * including why the anchor-stage failures are deliberately not in it.
     * Best-effort: a monitoring failure must never fail the prune.
     */
    private function checkDiscoveryDrift(SymfonyStyle $io): void
    {
        try {
            $now = new \DateTimeImmutable();
            $quality = $this->discoveryCacheRepository->entityQualitySince(
                $now->modify(sprintf('-%d days', DiscoveryCacheRepository::QUALITY_WINDOW_DAYS)),
            );
            $share = $quality['share_percent'];
            if ($quality['truncated']) {
                // The journal no longer covers the window, so any ratio over
                // it would under-report failures and read reassuringly low.
                // Silence beats a comforting number: the /admin card says the
                // same thing, in orange.
                $io->writeln(sprintf(
                    '  discovery quality: <comment>hub_events trimmed past the %dd window, not judging</comment>',
                    DiscoveryCacheRepository::QUALITY_WINDOW_DAYS,
                ));

                return;
            }
            if ($share === null) {
                $io->writeln(sprintf(
                    '  discovery quality: <info>not enough samples</info> (%d cold entity resolution%s in %dd)',
                    $quality['total'],
                    $quality['total'] === 1 ? '' : 's',
                    DiscoveryCacheRepository::QUALITY_WINDOW_DAYS,
                ));

                return;
            }

            if (DirectoryHealthRepository::shouldEmitAlert(
                $share,
                $this->discoveryDriftAlertThreshold,
                $this->discoveryCacheRepository->lastDriftAlertAt(),
                $now,
            )) {
                // 'count' stays the share, the shape the alert dedup and
                // the /admin marker already read; the raw pair rides along
                // so the event says how many outcomes it judged.
                $this->eventLogger->warning('maintenance', 'discovery_drift_degraded', [
                    'count' => $share,
                    'failed' => $quality['failed'],
                    'total' => $quality['total'],
                ]);
            }

            $io->writeln(sprintf(
                '  discovery quality: <info>%d%% empty entities</info> (%d of %d over %dd, alert threshold %d%%)',
                $share,
                $quality['failed'],
                $quality['total'],
                DiscoveryCacheRepository::QUALITY_WINDOW_DAYS,
                $this->discoveryDriftAlertThreshold,
            ));
        } catch (\Throwable $e) {
            $io->warning(sprintf('Discovery quality check failed: %s', $e->getMessage()));
        }
    }

    /**
     * Catalog-driven orphan cover sweep (ADR-033, Option 3 safety net).
     * Delegates to DirectoryService which applies the 50% threshold guard
     * per node. Failures are swallowed so the observability marker still
     * fires with orphan_covers=0 and the dashboard does not wedge.
     */
    private function pruneOrphanCovers(SymfonyStyle $io): int
    {
        try {
            $deleted = $this->directoryService->pruneOrphanCoversForAllNodes();
        } catch (\Throwable $e) {
            $io->warning(sprintf('Orphan cover sweep failed: %s', $e->getMessage()));
            $deleted = 0;
        }
        $io->writeln(sprintf('  orphan_covers    (catalog-driven): <info>%d deleted</info>', $deleted));

        return $deleted;
    }
}
