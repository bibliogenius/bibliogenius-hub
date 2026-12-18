<?php

namespace App\Controller\Admin;

use App\Repository\Deposit404LogRepository;
use App\Repository\DirectoryHealthRepository;
use App\Repository\DiscoveryCacheRepository;
use App\Repository\FollowRepository;
use App\Repository\RelayMailboxRepository;
use App\Service\DashboardAlerts;
use App\Service\Discovery\OutboundBudget;
use App\Service\HubEventGlossary;
use App\Service\HubEventLogger;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Asset;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Locale;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
class DashboardController extends AbstractDashboardController
{
    /**
     * The page runs ~45 aggregate queries (including pg_total_relation_size
     * over every table). Their result is shared by every admin for this
     * long; the strip at the top shows when the figures were computed and
     * offers a forced recompute (POST admin_dashboard_refresh).
     */
    public const CACHE_TTL_SECONDS = 60;
    private const CACHE_KEY = 'admin_dashboard_stats';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CacheInterface $cache,
        private readonly RelayMailboxRepository $mailboxRepository,
        private readonly HubEventLogger $eventLogger,
        private readonly Deposit404LogRepository $deposit404Log,
        private readonly DirectoryHealthRepository $directoryHealth,
        private readonly DiscoveryCacheRepository $discoveryCache,
        private readonly FollowRepository $followRepository,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(int:default:catalog_coverage_alert_threshold_default:CATALOG_COVERAGE_ALERT_THRESHOLD)%')]
        private readonly int $catalogCoverageAlertThreshold = 40,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%env(int:default:discovery_drift_alert_threshold_default:DISCOVERY_DRIFT_ALERT_THRESHOLD)%')]
        private readonly int $discoveryDriftAlertThreshold = 50,
    ) {
    }

    public function index(): Response
    {
        $stats = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $this->collectStats();
        });

        return $this->render('admin/dashboard_stats.html.twig', $stats + [
            'alerts' => DashboardAlerts::build($stats),
            'cache_ttl_seconds' => self::CACHE_TTL_SECONDS,
            'event_tips' => HubEventGlossary::TIPS,
        ]);
    }

    /**
     * Every figure of the page, as the template variables. Alert emission
     * (coverage, duplicates) happens here too, so it runs at most once per
     * cache TTL from the dashboard; the nightly prune is the other path and
     * the 24h dedup inside each shouldEmit* keeps both idempotent.
     *
     * @return array<string, mixed>
     */
    private function collectStats(): array
    {
        $conn = $this->em->getConnection();
        $now = new \DateTimeImmutable();
        $yesterday = $now->modify('-24 hours')->format('Y-m-d H:i:s');

        // Profile stats
        $totalProfiles = (int) $conn->fetchOne('SELECT COUNT(*) FROM library_profiles');
        $activeProfiles = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM library_profiles WHERE last_seen_at >= ?',
            [$yesterday],
        );
        $profilesWithRelay = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM library_profiles WHERE relay_mailbox_id IS NOT NULL',
        );

        // Mailbox stats
        $totalMailboxes = (int) $conn->fetchOne('SELECT COUNT(*) FROM relay_mailboxes');
        $activeMailboxes = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM relay_mailboxes WHERE last_accessed >= ?',
            [$yesterday],
        );

        // Message stats
        $pendingMessages = (int) $conn->fetchOne('SELECT COUNT(*) FROM relay_messages');
        $staleMessages = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM relay_messages WHERE created_at < ?",
            [$yesterday],
        );

        // Integrity signals: orphan references + hijack candidates.
        // Kept out of the SQL block above because they rely on repository
        // methods that are unit-tested (shape of the SELECT is frozen).
        $orphanProfileRefs = $this->mailboxRepository->countProfilesWithOrphanMailbox();
        $orphanMailboxRefs = $this->mailboxRepository->findProfilesWithOrphanMailbox();
        $sharedMailboxRefs = $this->mailboxRepository->findProfilesWithSharedMailbox();

        // Mailbox hijack attempts (ADR-031). 24h count comes from hub_events
        // so the figure is truly rolling; the monotonic per-profile total on
        // library_profiles.hijack_attempts_total is used for the offenders
        // drill-down below, and stays accurate even when hub_events is
        // purged by TTL.
        $hijackAttempts24h = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM hub_events WHERE channel = 'directory' AND message = 'hijack_attempt' AND created_at >= ?",
            [$yesterday],
        );
        $hijackOffenders = $conn->fetchAllAssociative(
            'SELECT node_id, display_name, hijack_attempts_total, last_seen_at
             FROM library_profiles
             WHERE hijack_attempts_total > 0
             ORDER BY hijack_attempts_total DESC, last_seen_at DESC
             LIMIT 10',
        );

        // Directory health (keep-alive invariants, ADR-027). Repository
        // methods are unit-tested so the shape of each SELECT is frozen;
        // all hub_events scans are bounded by created_at (indexed).
        $catalogCoverageGaps = $this->directoryHealth->countCatalogCoverageGaps($now);
        $catalogCoverageGapRows = $catalogCoverageGaps > 0
            ? $this->directoryHealth->findCatalogCoverageGaps($now)
            : [];
        $placeholderLeaks24h = $this->directoryHealth->countPlaceholderLookups($now->modify('-24 hours'));

        // One library published under several live node ids (ADR-055). The
        // count is over hashes, the drill-down over the nodes behind them.
        $duplicateLibraries = $this->directoryHealth->countDuplicateLiveLibraries($now);
        $duplicateLibraryRows = $duplicateLibraries > 0
            ? $this->directoryHealth->findDuplicateLiveLibraries($now)
            : [];
        $ghostLookups7d = $this->directoryHealth->findGhostLookups($now->modify('-7 days'));

        // Device fingerprints carried by several profiles: registration no
        // longer deletes the former profile, the operator reviews them here.
        $sharedFingerprints = $this->directoryHealth->countSharedDeviceFingerprints();
        $sharedFingerprintRows = $sharedFingerprints > 0
            ? $this->directoryHealth->findSharedDeviceFingerprintProfiles()
            : [];

        // Share of catalogs the hub stores as ciphertext (ADR-072): the number
        // the rollout watches, informational, no alert.
        $catalogsByFormat = $this->directoryHealth->countCatalogsByFormat();

        // Escalate a coverage regression into the errors tile and the
        // log-based cron alerting, at most once per 24h. Also evaluated
        // nightly by app:db:prune so the alert fires even when nobody
        // opens the dashboard; the 24h dedup makes both paths idempotent.
        if (DirectoryHealthRepository::shouldEmitCoverageAlert(
            $catalogCoverageGaps,
            $this->catalogCoverageAlertThreshold,
            $this->directoryHealth->lastCoverageAlertAt(),
            $now,
        )) {
            $this->eventLogger->critical('maintenance', 'catalog_coverage_degraded', [
                'count' => $catalogCoverageGaps,
            ]);
        }

        // Audit trail for the duplicate case, at most once per 24h. Phase 1 is
        // observation only: the event is what tells us, over the coming weeks,
        // whether a single occurrence was an accident or a pattern worth a
        // user-facing fix. Threshold 0: one duplicated catalog is the signal.
        if (DirectoryHealthRepository::shouldEmitAlert(
            $duplicateLibraries,
            0,
            $this->directoryHealth->lastDuplicateLibraryAlertAt(),
            $now,
        )) {
            $this->eventLogger->warning('maintenance', 'duplicate_library_detected', [
                'catalogs' => $duplicateLibraries,
                'nodes' => count($duplicateLibraryRows),
            ]);
        }

        // Event stats (24h).
        // deposit_404s comes from the dedicated aggregated counter, not hub_events:
        // we SUM the per-(uuid, hour) counter so the tile keeps reporting the true
        // number of 404 hits even though the underlying table now holds one row per
        // mailbox per hour instead of one row per hit.
        $deposit404s = $this->deposit404Log->countSince($now->modify('-24 hours'));
        $recentWarnings = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM hub_events WHERE level = 'warning' AND created_at >= ?",
            [$yesterday],
        );
        $recentErrors = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM hub_events WHERE level = 'error' AND created_at >= ?",
            [$yesterday],
        );

        // Busy mailboxes (top 10) — joined with library_profiles for anonymous node_id
        $busyMailboxes = $conn->fetchAllAssociative(
            'SELECT rm.mailbox_uuid,
                    COUNT(*) AS msg_count,
                    MIN(rm.created_at) AS oldest_msg,
                    lp.node_id AS profile_node_id
             FROM relay_messages rm
             LEFT JOIN library_profiles lp ON lp.relay_mailbox_id = rm.mailbox_uuid
             GROUP BY rm.mailbox_uuid, lp.node_id
             ORDER BY msg_count DESC
             LIMIT 10',
        );

        // Recent events (last 50)
        $recentEvents = $conn->fetchAllAssociative(
            'SELECT level, channel, message, context, created_at
             FROM hub_events
             ORDER BY created_at DESC
             LIMIT 50',
        );

        // Token / failure counts
        $inviteTokenCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM invite_tokens');
        $registrationFailureCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM registration_failures');

        // Nightly prune marker (written by app:db:prune). null => never ran.
        // Stale past 48h: one missed night is tolerated, two means the cron
        // is broken. The template renders the age, the alert strip the flag.
        $lastPruneAt = $conn->fetchOne(
            "SELECT MAX(created_at) FROM hub_events WHERE channel = 'maintenance' AND message = 'prune_run'",
        ) ?: null;
        $pruneStale = $lastPruneAt === null
            || new \DateTimeImmutable($lastPruneAt) < $now->modify('-48 hours');

        // Activity stats
        $totalBooks = (int) $conn->fetchOne('SELECT COALESCE(SUM(book_count), 0) FROM library_profiles');
        $borrowingEnabledCount = (int) $conn->fetchOne('SELECT COUNT(*) FROM library_profiles WHERE allow_borrowing = true');
        $totalLoans = (int) $conn->fetchOne('SELECT COUNT(*) FROM borrow_requests');
        $acceptedLoans = (int) $conn->fetchOne("SELECT COUNT(*) FROM borrow_requests WHERE status = 'accepted'");
        $recentLoans = (int) $conn->fetchOne(
            "SELECT COUNT(*) FROM borrow_requests WHERE created_at >= NOW() - INTERVAL '30 days'",
        );

        // Loans per day — last 30 days (for chart)
        $loansPerDay = $conn->fetchAllAssociative(
            "SELECT TO_CHAR(created_at, 'YYYY-MM-DD') AS day, COUNT(*) AS count
             FROM borrow_requests
             WHERE created_at >= NOW() - INTERVAL '30 days'
             GROUP BY day
             ORDER BY day ASC",
        );

        // New libraries per week — last 8 weeks (for chart)
        $libraryGrowth = $conn->fetchAllAssociative(
            "SELECT TO_CHAR(DATE_TRUNC('week', created_at), 'YYYY-MM-DD') AS week, COUNT(*) AS count
             FROM library_profiles
             WHERE created_at >= NOW() - INTERVAL '8 weeks'
             GROUP BY week
             ORDER BY week ASC",
        );

        // Version distribution among active (24h) profiles. Diagnostic for
        // correlating hub-side anomalies with specific client builds.
        $versionDistribution = $conn->fetchAllAssociative(
            "SELECT COALESCE(app_version, 'unknown') AS version, COUNT(*) AS count
             FROM library_profiles
             WHERE last_seen_at >= ?
             GROUP BY app_version
             ORDER BY count DESC, version ASC
             LIMIT 20",
            [$yesterday],
        );

        // Discovery monitoring (ADR-060 section 3.5): read-only visibility
        // into the pooled resolution cache and its source-drift tripwire.
        // The share and the last-alert marker are reused from the same
        // repository methods the nightly prune sentinel already relies on;
        // the rest are new read-only aggregates, kept in
        // DiscoveryCacheRepository so their SELECT shapes stay unit-tested.
        $discoveryTotalRows = $this->discoveryCache->countAll();
        $discoveryByKindStatus = $this->discoveryCache->countByKindAndStatus();
        $discoveryPayloadBytes = $this->discoveryCache->totalPayloadBytes();
        $discoveryNextExpiryAt = $this->discoveryCache->nextExpiryAt();
        $discoveryExpiringSoon7d = $this->discoveryCache->countExpiringWithinDays(7, $now);
        $discoveryResolutions24h = $this->discoveryCache->countResolutionsLast24h($now);
        // Entity-stage quality: the drift tripwire. Anchor coverage is a
        // separate figure on purpose, the repository explains at length why
        // the two cannot share one ratio, and why this one alone looks back
        // further than 24h.
        $discoveryQuality = $this->discoveryCache->entityQualitySince(
            $now->modify(sprintf('-%d days', DiscoveryCacheRepository::QUALITY_WINDOW_DAYS)),
        );
        $discoveryAnchorCoverage = $this->discoveryCache->anchorCoverage($now);
        $discoveryLastDriftAlertAt = $this->discoveryCache->lastDriftAlertAt();
        $discoveryFailureReasons24h = $this->discoveryCache->countFailureReasonsLast24h($now);
        $discoveryBudgetExhausted24h = $this->discoveryCache->countBudgetExhaustionsSince($now->modify('-24 hours'));
        $discoveryBudgetExhausted7d = $this->discoveryCache->countBudgetExhaustionsSince($now->modify('-7 days'));
        // The failure RATE, which no ratio over the pool can express:
        // 'unavailable' never writes a cache row at all.
        $discoveryUnavailable24h = $this->discoveryCache->unavailableBreakdownSince($now->modify('-24 hours'));

        // DB table sizes (PostgreSQL)
        $tableSizes = $conn->fetchAllAssociative(
            "SELECT relname AS table_name,
                    pg_total_relation_size(quote_ident(relname)) AS total_bytes
             FROM pg_stat_user_tables
             WHERE schemaname = 'public'
             ORDER BY total_bytes DESC",
        );

        // Relationship shape. A follows row is directed, so the total answers
        // "how many follow gestures happened"; only the reciprocal count says
        // how many libraries are actually connected to each other, which is
        // what any exchange, group or peer-suggestion feature rests on.
        $relationships = $this->followRepository->relationshipStats();

        return [
            'computed_at' => $now,
            'total_profiles' => $totalProfiles,
            'active_profiles' => $activeProfiles,
            'profiles_with_relay' => $profilesWithRelay,
            'total_mailboxes' => $totalMailboxes,
            'active_mailboxes' => $activeMailboxes,
            'pending_messages' => $pendingMessages,
            'stale_messages' => $staleMessages,
            'orphan_profile_refs' => $orphanProfileRefs,
            'orphan_mailbox_refs' => $orphanMailboxRefs,
            'shared_mailbox_refs' => $sharedMailboxRefs,
            'hijack_attempts_24h' => $hijackAttempts24h,
            'hijack_offenders' => $hijackOffenders,
            'catalog_coverage_gaps' => $catalogCoverageGaps,
            'duplicate_libraries' => $duplicateLibraries,
            'duplicate_library_rows' => $duplicateLibraryRows,
            'catalog_coverage_gap_rows' => $catalogCoverageGapRows,
            'catalog_coverage_alert_threshold' => $this->catalogCoverageAlertThreshold,
            'placeholder_leaks_24h' => $placeholderLeaks24h,
            'ghost_lookups_7d' => $ghostLookups7d,
            'shared_fingerprints' => $sharedFingerprints,
            'shared_fingerprint_rows' => $sharedFingerprintRows,
            'catalogs_total' => $catalogsByFormat['total'],
            'catalogs_encrypted' => $catalogsByFormat['encrypted'],
            'deposit_404s' => $deposit404s,
            'recent_warnings' => $recentWarnings,
            'recent_errors' => $recentErrors,
            'busy_mailboxes' => $busyMailboxes,
            'recent_events' => $recentEvents,
            'invite_token_count' => $inviteTokenCount,
            'registration_failure_count' => $registrationFailureCount,
            'last_prune_at' => $lastPruneAt,
            'prune_stale' => $pruneStale,
            'table_sizes' => $tableSizes,
            'total_books' => $totalBooks,
            'borrowing_enabled_count' => $borrowingEnabledCount,
            'follows_total' => $relationships['total'],
            'follows_by_status' => $relationships['by_status'],
            'reciprocal_pairs' => $relationships['reciprocal_pairs'],
            'libraries_with_active_edge' => $relationships['libraries_with_active_edge'],
            'libraries_with_active_follower' => $relationships['libraries_with_active_follower'],
            'libraries_sharing_contact' => $relationships['libraries_sharing_contact'],
            'total_loans' => $totalLoans,
            'accepted_loans' => $acceptedLoans,
            'recent_loans' => $recentLoans,
            'loans_per_day' => $loansPerDay,
            'library_growth' => $libraryGrowth,
            'version_distribution' => $versionDistribution,
            'discovery_total_rows' => $discoveryTotalRows,
            'discovery_by_kind_status' => $discoveryByKindStatus,
            'discovery_payload_bytes' => $discoveryPayloadBytes,
            'discovery_next_expiry_at' => $discoveryNextExpiryAt,
            'discovery_expiring_soon_7d' => $discoveryExpiringSoon7d,
            'discovery_resolutions_24h' => $discoveryResolutions24h,
            'discovery_quality' => $discoveryQuality,
            'discovery_quality_window_days' => DiscoveryCacheRepository::QUALITY_WINDOW_DAYS,
            'discovery_anchor_coverage' => $discoveryAnchorCoverage,
            'discovery_drift_alert_threshold' => $this->discoveryDriftAlertThreshold,
            'discovery_last_drift_alert_at' => $discoveryLastDriftAlertAt,
            'discovery_failure_reasons_24h' => $discoveryFailureReasons24h,
            'discovery_budget_exhausted_24h' => $discoveryBudgetExhausted24h,
            'discovery_budget_exhausted_7d' => $discoveryBudgetExhausted7d,
            'discovery_drift_min_samples' => DiscoveryCacheRepository::DRIFT_MIN_SAMPLES,
            'discovery_unavailable_24h' => $discoveryUnavailable24h,
            'discovery_resolution_deadline_seconds' => OutboundBudget::RESOLUTION_DEADLINE_SECONDS,
        ];
    }

    /**
     * Forced recompute from the status strip. A POST with a CSRF token
     * like the mailbox deletion below: the effect is only a cache purge,
     * but a GET with a side effect is not a pattern to leave lying around.
     */
    #[Route('/admin/dashboard/refresh', name: 'admin_dashboard_refresh', methods: ['POST'])]
    public function refresh(Request $request): Response
    {
        if ($this->isCsrfTokenValid('dashboard-refresh', $request->request->get('_token'))) {
            $this->cache->delete(self::CACHE_KEY);
        } else {
            $this->addFlash('danger', 'Invalid CSRF token.');
        }

        return $this->redirectToRoute('admin');
    }

    #[Route('/admin/mailbox/{uuid}/delete', name: 'admin_mailbox_delete', methods: ['POST'])]
    public function deleteMailbox(string $uuid, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('delete-mailbox-' . $uuid, $request->request->get('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');
            return $this->redirectToRoute('admin');
        }

        $mailbox = $this->mailboxRepository->findByUuid($uuid);
        if ($mailbox === null) {
            $this->addFlash('warning', 'Mailbox not found (already deleted?).');
            return $this->redirectToRoute('admin');
        }

        $this->mailboxRepository->deleteWithMessages($uuid);
        $this->eventLogger->warning('relay', 'mailbox purged from dashboard (inactive)', ['uuid' => $uuid]);
        // The admin lands back on the dashboard: show the mailbox gone now.
        $this->cache->delete(self::CACHE_KEY);
        $this->addFlash('success', sprintf('Mailbox %s... and its messages deleted.', substr($uuid, 0, 8)));

        return $this->redirectToRoute('admin');
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('BiblioGenius Hub')
            // Renders the language switcher in the header user menu. Only
            // the discovery monitoring section is translated so far; every
            // other section stays English whichever locale is picked.
            ->setLocales([
                Locale::new('en', 'English'),
                Locale::new('fr', 'Français'),
            ]);
    }

    public function configureAssets(): Assets
    {
        // Everything is served from public/static: the back office must not
        // depend on a third-party CDN being reachable (or unchanged).
        // Chart.js and the chart script are deferred so they run once the
        // canvases and their JSON data blocks exist; deferred scripts keep
        // their declaration order.
        return Assets::new()
            ->addCssFile('static/css/dashboard.css')
            // Rewrites every [data-utc] timestamp to the admin's local timezone.
            ->addJsFile('static/js/local-time.js')
            ->addJsFile(Asset::new('static/js/chart.umd.min.js')->defer())
            ->addJsFile(Asset::new('static/js/dashboard-charts.js')->defer());
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Dashboard', 'fa fa-home');
        yield MenuItem::section('Directory');
        yield MenuItem::linkToCrud('Library Profiles', 'fas fa-book', \App\Entity\LibraryProfile::class);
        yield MenuItem::linkToCrud('Follows', 'fas fa-user-friends', \App\Entity\Follow::class);
        yield MenuItem::linkToCrud('Cached Catalogs', 'fas fa-database', \App\Entity\CachedCatalog::class);
        yield MenuItem::linkToCrud('Reg. Failures', 'fas fa-exclamation-triangle', \App\Entity\RegistrationFailure::class);
        yield MenuItem::linkToRoute('Cover takedown', 'fas fa-ban', 'admin_cover_takedown_index');
        yield MenuItem::section('Relay');
        yield MenuItem::linkToCrud('Mailboxes', 'fas fa-envelope', \App\Entity\RelayMailbox::class);
        yield MenuItem::section('Monitoring');
        yield MenuItem::linkToCrud('Hub Events', 'fas fa-clipboard-list', \App\Entity\HubEvent::class);
        yield MenuItem::linkToRoute('Audience', 'fas fa-chart-line', 'admin_audience_index');
        // The website's password-protected files (access log archive,
        // audience.csv): a separate site with its own basic_auth accounts.
        yield MenuItem::linkToUrl('Site stats files', 'fas fa-file-csv', 'https://bibliogenius.org/stats/')
            ->setLinkTarget('_blank')
            ->setLinkRel('noopener noreferrer');
        yield MenuItem::section('System');
        yield MenuItem::linkToCrud('Users', 'fas fa-users', \App\Entity\User::class);
    }
}
