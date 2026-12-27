<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Api;

use App\Controller\Api\DirectoryController;
use App\Entity\LibraryProfile;
use App\Repository\CoverBlockRepository;
use App\Repository\FollowRepository;
use App\Repository\LibraryProfileRepository;
use App\Service\CoverStorage;
use App\Service\DirectoryService;
use App\Service\HubEventLogger;
use App\Service\SidecarNotifier;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * A node id is chosen by the caller, then shown in the back office and used
 * in URLs and file paths. A new one is limited to a safe character set. A
 * library already registered keeps its id, whatever it contains: refusing
 * its updates would cut it off from the directory.
 */
final class DirectoryControllerNodeIdCharsetTest extends TestCase
{
    private const TOKEN = 'write-token';

    #[DataProvider('unsafeNodeIds')]
    public function testANewProfileWithAnUnsafeNodeIdIsRefused(string $nodeId): void
    {
        $service = $this->createMock(DirectoryService::class);
        $service->expects(self::never())->method('upsertProfile');

        self::assertSame(400, $this->register($service, $nodeId, existing: null)->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeNodeIds(): iterable
    {
        yield 'markup' => ['<b>node'];
        yield 'path' => ['../escape'];
        yield 'dots' => ['..'];
        yield 'quote' => ['node"1'];
        yield 'space' => ['node 1'];
        yield 'trailing newline' => ["node-1\n"];
        yield 'non-ASCII' => ['nodé'];
    }

    #[DataProvider('safeNodeIds')]
    public function testANewProfileWithASafeNodeIdIsAccepted(string $nodeId): void
    {
        $service = $this->createMock(DirectoryService::class);
        $service->expects(self::once())->method('upsertProfile')->willReturn([
            'profile' => new LibraryProfile($nodeId, self::TOKEN, 'Library'),
            'write_token' => self::TOKEN,
            'recovery_code' => 'ABCD-EFGH-JKLM',
        ]);

        self::assertSame(201, $this->register($service, $nodeId, existing: null)->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function safeNodeIds(): iterable
    {
        yield 'uuid sent by the app' => ['94df3033-4a30-4307-8b82-1c5941474b99'];
        yield 'uppercase uuid' => ['94DF3033-4A30-4307-8B82-1C5941474B99'];
        yield 'id of the QA scripts' => ['qa-gc-1766800000-a1b2c3'];
        yield 'longest id' => [str_repeat('a', 128)];
    }

    public function testARegisteredLibraryKeepsUpdatingWhateverItsNodeId(): void
    {
        $profile = new LibraryProfile('old id <1>', self::TOKEN, 'Library');
        $service = $this->createMock(DirectoryService::class);
        $service->method('authenticate')->willReturn($profile);
        $service->expects(self::once())->method('upsertProfile')->willReturn([
            'profile' => $profile,
            'write_token' => null,
            'recovery_code' => null,
        ]);

        self::assertSame(200, $this->register($service, 'old id <1>', existing: $profile)->getStatusCode());
    }

    private function register(DirectoryService $service, string $nodeId, ?LibraryProfile $existing): JsonResponse
    {
        $profiles = $this->createStub(LibraryProfileRepository::class);
        $profiles->method('findByNodeId')->willReturn($existing);

        $controller = new DirectoryController(
            $service,
            $profiles,
            $this->createStub(FollowRepository::class),
            $this->createStub(Connection::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(HubEventLogger::class),
            $this->createStub(SidecarNotifier::class),
            $this->createStub(CoverBlockRepository::class),
            sys_get_temp_dir(),
            $this->createStub(CoverStorage::class),
        );
        $controller->setContainer(new Container());

        return $controller->upsertProfile(Request::create(
            '/api/directory/profile',
            'POST',
            server: $existing !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN] : [],
            content: json_encode(['node_id' => $nodeId, 'display_name' => 'Library'], JSON_THROW_ON_ERROR),
        ));
    }
}
