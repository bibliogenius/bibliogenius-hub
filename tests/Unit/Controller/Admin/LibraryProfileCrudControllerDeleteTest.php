<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Admin;

use App\Controller\Admin\LibraryProfileCrudController;
use App\Entity\LibraryProfile;
use App\Repository\LibraryProfileRepository;
use App\Service\DirectoryService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A profile deleted from the back office must leave nothing behind. The
 * stock EasyAdmin removal drops the row alone (the cached catalog follows
 * by foreign key); follows, borrow requests, the relay mailbox with its
 * messages and the cover files stayed orphaned. Single and batch deletes
 * both end in deleteEntity, so that is the one place to guard.
 */
final class LibraryProfileCrudControllerDeleteTest extends TestCase
{
    public function testDeletingAProfileGoesThroughTheServiceDeletion(): void
    {
        $profile = new LibraryProfile('node-to-delete', 'write-tok', 'Former Library');

        $directoryService = $this->createMock(DirectoryService::class);
        $directoryService->expects(self::once())->method('deleteProfile')->with($profile);

        // The service removes the row itself: a second, bare removal here
        // would be the stock behaviour coming back.
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('remove');
        $entityManager->expects(self::never())->method('flush');

        $controller = new LibraryProfileCrudController(
            $this->createStub(LibraryProfileRepository::class),
            $directoryService,
        );
        $controller->deleteEntity($entityManager, $profile);
    }
}
