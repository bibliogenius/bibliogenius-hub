<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\AudienceSnapshotRepository;
use App\Service\Audience\AudienceSeries;
use App\Service\Audience\HubAudienceMeasurer;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Back office page of the weekly audience snapshots (app:audience:snapshot):
 * read only, aggregates only. The same figures are published to the
 * analyst as a CSV by app:audience:export.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute('/audience', name: 'audience')]
class AudienceController extends AbstractController
{
    /** One year of weekly snapshots: the page stays bounded. */
    private const SNAPSHOT_LIMIT = 53;
    private const WEEK_LIMIT = 53;

    /** The cron runs weekly: past 8 days one run was missed. */
    public const STALE_AFTER_DAYS = 8;

    public function __construct(
        private readonly AudienceSnapshotRepository $snapshots,
    ) {}

    #[AdminRoute('/', name: 'index', options: ['methods' => ['GET']])]
    public function index(): Response
    {
        $source = HubAudienceMeasurer::SOURCE;
        $instant = $this->snapshots->findRecentInstantFigures($source, self::SNAPSHOT_LIMIT);
        $weeks = $this->snapshots->findRecentWeeklyFigures($source, 'hub_nouveaux_profils', self::WEEK_LIMIT);
        $bySnapshot = AudienceSeries::bySnapshot($instant);
        $newProfilesByMonth = AudienceSeries::newProfilesByMonth($weeks);
        if (count($weeks) === self::WEEK_LIMIT) {
            // The oldest month may be cut by the week limit: drop it rather
            // than show a partial sum as a month total.
            array_pop($newProfilesByMonth);
        }
        $lastTakenAt = $this->snapshots->lastTakenAt($source);

        return $this->render('admin/audience.html.twig', [
            'columns' => AudienceSeries::COLUMNS,
            'by_snapshot' => $bySnapshot,
            'by_month' => AudienceSeries::byMonth($bySnapshot),
            'weeks' => $weeks,
            'new_profiles_by_month' => $newProfilesByMonth,
            'versions' => AudienceSeries::latestVersions($instant),
            'last_taken_at' => $lastTakenAt,
            'stale' => $lastTakenAt === null
                || new \DateTimeImmutable($lastTakenAt, new \DateTimeZone('UTC'))
                    < new \DateTimeImmutable(sprintf('-%d days', self::STALE_AFTER_DAYS), new \DateTimeZone('UTC')),
            'stale_after_days' => self::STALE_AFTER_DAYS,
        ]);
    }
}
