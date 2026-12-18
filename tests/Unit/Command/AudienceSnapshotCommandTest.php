<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\AudienceSnapshotCommand;
use App\Repository\AudienceSnapshotRepository;
use App\Service\Audience\AudienceRow;
use App\Service\Audience\HubAudienceMeasurer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The snapshot command measures once and hands the whole row set to the
 * day replacement, under the hub source and a UTC instant: that pairing
 * is what makes a second run the same day replace instead of duplicate.
 */
final class AudienceSnapshotCommandTest extends TestCase
{
    public function testARunRecordsTheMeasuredRowsAsTheDayOfTheHubSource(): void
    {
        $rows = [AudienceRow::instant('2026-12-18', 'hub_profils_inscrits', 513, 'profils')];

        $measurer = $this->createMock(HubAudienceMeasurer::class);
        $measurer->expects($this->exactly(2))->method('measure')->willReturn($rows);

        $recorded = [];
        $repository = $this->createMock(AudienceSnapshotRepository::class);
        $repository->expects($this->exactly(2))
            ->method('replaceDay')
            ->willReturnCallback(function (string $source, \DateTimeImmutable $at, array $given) use (&$recorded, $rows) {
                self::assertSame('hub', $source);
                self::assertSame('UTC', $at->getTimezone()->getName());
                self::assertSame($rows, $given);
                $recorded[] = $at->format('Y-m-d');

                return count($given);
            });

        $application = new Application();
        $application->add(new AudienceSnapshotCommand($measurer, $repository));
        $tester = new CommandTester($application->find('app:audience:snapshot'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('1 figure(s) recorded', $tester->getDisplay());

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertSame($recorded[0], $recorded[1], 'Both runs target the same day, which replaceDay() clears first.');
    }
}
