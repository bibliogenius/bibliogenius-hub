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
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who reads what on the four routes that answer with a profile.
 *
 * The listing and the profile route show another library only the public
 * fields. The device model and fingerprint, the app version, the last
 * contact date and the two counters go back to the library itself only:
 * on registration, on recovery, and when it asks for its own profile with
 * its own write token (the app reads its view count there).
 */
#[AllowMockObjectsWithoutExpectations]
final class DirectoryControllerProfileDisclosureTest extends TestCase
{
    private const OWNER = '11111111-1111-4111-8111-111111111111';
    private const OTHER = '22222222-2222-4222-8222-222222222222';
    private const OWNER_TOKEN = 'owner-write-token';
    private const OTHER_TOKEN = 'other-write-token';

    private const PUBLIC_KEYS = [
        'node_id',
        'display_name',
        'description',
        'book_count',
        'location_country',
        'location_city_id',
        'requires_approval',
        'allow_borrowing',
        'sealed_borrow',
        'is_listed',
        'x25519_public_key',
        'website',
        'avatar_config',
    ];

    private const OWNER_ONLY_KEYS = [
        'last_seen_at',
        'view_count',
        'hijack_attempts_total',
        'device_model',
        'device_fingerprint',
        'app_version',
    ];

    private const RELAY_KEYS = ['relay_url', 'relay_mailbox_id', 'relay_write_token'];

    private static function ownerProfile(bool $listed): LibraryProfile
    {
        $profile = new LibraryProfile(self::OWNER, self::OWNER_TOKEN, 'Owner Library');
        $profile->setIsListed($listed);
        $profile->setBookCount(12);
        $profile->setDeviceModel('Pixel 8');
        $profile->setDeviceFingerprint(str_repeat('ab', 32));
        $profile->setAppVersion('1.4.1+600');
        $profile->setRelayUrl('https://hub.example.test');
        $profile->setRelayMailboxId('mailbox-1');
        $profile->setRelayWriteToken('relay-secret');
        $profile->touchLastSeen();
        $profile->incrementViewCount();

        return $profile;
    }

    /**
     * @param array<string, mixed>|null $upsertResult
     * @param array<string, mixed>|null $recoverResult
     */
    private function controller(
        LibraryProfile $owner,
        ?LibraryProfile $existing = null,
        ?array $upsertResult = null,
        ?array $recoverResult = null,
    ): DirectoryController {
        $other = new LibraryProfile(self::OTHER, self::OTHER_TOKEN, 'Other Library');

        $directoryService = $this->createStub(DirectoryService::class);
        $directoryService->method('authenticate')->willReturnCallback(
            static fn (string $token): ?LibraryProfile => match ($token) {
                self::OWNER_TOKEN => $owner,
                self::OTHER_TOKEN => $other,
                default => null,
            },
        );
        $directoryService->method('listDirectory')->willReturn([$owner]);
        if ($upsertResult !== null) {
            $directoryService->method('upsertProfile')->willReturn($upsertResult);
        }
        $directoryService->method('recoverProfile')->willReturn($recoverResult);

        $profiles = $this->createStub(LibraryProfileRepository::class);
        $profiles->method('findByNodeId')->willReturn($existing);

        $controller = new DirectoryController(
            $directoryService,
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

        return $controller;
    }

    private static function get(string $path, ?string $token = null): Request
    {
        return Request::create(
            $path,
            'GET',
            server: $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : [],
        );
    }

    /** @param array<string, mixed> $body */
    private static function post(string $path, array $body, ?string $token = null): Request
    {
        return Request::create(
            $path,
            'POST',
            server: $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : [],
            content: json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    /** @return array<string, mixed> */
    private static function decode(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string>         $expected
     * @param array<string, mixed> $data
     */
    private static function assertKeys(array $expected, array $data): void
    {
        $actual = array_keys($data);
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
    }

    /** No value of an owner-only field may appear anywhere in the body. */
    private static function assertNoDeviceData(JsonResponse $response): void
    {
        $body = (string) $response->getContent();
        self::assertStringNotContainsString('Pixel 8', $body);
        self::assertStringNotContainsString(str_repeat('ab', 32), $body);
        self::assertStringNotContainsString('1.4.1+600', $body);
        foreach (self::OWNER_ONLY_KEYS as $key) {
            self::assertStringNotContainsString('"' . $key . '"', $body);
        }
    }

    public function testListingWithoutTokenShowsPublicFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner)->listDirectory(self::get('/api/directory'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $items = self::decode($response)['items'];
        self::assertCount(1, $items);
        self::assertKeys(self::PUBLIC_KEYS, $items[0]);
        self::assertNoDeviceData($response);
    }

    public function testListingWithTheOwnersTokenStillShowsPublicFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner)
            ->listDirectory(self::get('/api/directory', self::OWNER_TOKEN));

        self::assertKeys(self::PUBLIC_KEYS, self::decode($response)['items'][0]);
        self::assertNoDeviceData($response);
    }

    public function testListedProfileWithoutTokenShowsPublicFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, existing: $owner)
            ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertKeys(self::PUBLIC_KEYS, self::decode($response));
        self::assertNoDeviceData($response);
    }

    public function testListedProfileWithAnInvalidTokenShowsPublicFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, existing: $owner)
            ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER, 'not-a-token'));

        self::assertKeys(self::PUBLIC_KEYS, self::decode($response));
        self::assertNoDeviceData($response);
    }

    public function testListedProfileWithAnEmptyBearerTokenShowsPublicFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, existing: $owner)
            ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER, ''));

        self::assertKeys(self::PUBLIC_KEYS, self::decode($response));
        self::assertNoDeviceData($response);
    }

    public function testUpdateWithAnotherLibrarysTokenIsRefusedWithoutAnyProfileData(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, existing: $owner)
            ->upsertProfile(self::post('/api/directory/profile', [
                'node_id' => self::OWNER,
                'display_name' => 'Owner Library',
            ], self::OTHER_TOKEN));

        self::assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        self::assertKeys(['error'], self::decode($response));
        self::assertNoDeviceData($response);
    }

    public function testListedProfileReadByAnotherLibraryAddsRelayFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, existing: $owner)
            ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER, self::OTHER_TOKEN));

        self::assertKeys([...self::PUBLIC_KEYS, ...self::RELAY_KEYS], self::decode($response));
        self::assertNoDeviceData($response);
    }

    public function testUnlistedProfileReadByAnotherLibraryAddsRelayFieldsOnly(): void
    {
        $owner = self::ownerProfile(listed: false);

        $response = $this->controller($owner, existing: $owner)
            ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER, self::OTHER_TOKEN));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertKeys([...self::PUBLIC_KEYS, ...self::RELAY_KEYS], self::decode($response));
        self::assertNoDeviceData($response);
    }

    public function testUnlistedProfileWithoutTokenIsNotFound(): void
    {
        $owner = self::ownerProfile(listed: false);

        $response = $this->controller($owner, existing: $owner)
            ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER));

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertNoDeviceData($response);
    }

    public function testOwnerReadingItsOwnProfileGetsTheOwnerFields(): void
    {
        foreach ([true, false] as $listed) {
            $owner = self::ownerProfile($listed);

            $response = $this->controller($owner, existing: $owner)
                ->getProfile(self::OWNER, self::get('/api/directory/' . self::OWNER, self::OWNER_TOKEN));

            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            $data = self::decode($response);
            self::assertKeys([...self::PUBLIC_KEYS, ...self::OWNER_ONLY_KEYS, ...self::RELAY_KEYS], $data);
            // Read back by the app every half hour for its profile screen.
            self::assertSame(1, $data['view_count']);
            self::assertSame('Pixel 8', $data['device_model']);
        }
    }

    public function testRegistrationAnswersTheOwnerFieldsAndTheOneTimeSecrets(): void
    {
        $owner = self::ownerProfile(listed: false);

        $response = $this->controller($owner, existing: null, upsertResult: [
            'profile' => $owner,
            'write_token' => self::OWNER_TOKEN,
            'recovery_code' => 'ABCD-EFGH-JKLM',
        ])->upsertProfile(self::post('/api/directory/profile', [
            'node_id' => self::OWNER,
            'display_name' => 'Owner Library',
        ]));

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $data = self::decode($response);
        self::assertKeys(
            [...self::PUBLIC_KEYS, ...self::OWNER_ONLY_KEYS, 'write_token', 'recovery_code'],
            $data,
        );
        self::assertSame(self::OWNER_TOKEN, $data['write_token']);
        self::assertSame('ABCD-EFGH-JKLM', $data['recovery_code']);
        // Settings the app mirrors after a registration.
        self::assertFalse($data['is_listed']);
        self::assertArrayHasKey('requires_approval', $data);
        self::assertArrayHasKey('allow_borrowing', $data);
    }

    public function testProfileUpdateAnswersTheOwnerFieldsWithoutSecrets(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, existing: $owner, upsertResult: [
            'profile' => $owner,
            'write_token' => null,
            'recovery_code' => null,
        ])->upsertProfile(self::post('/api/directory/profile', [
            'node_id' => self::OWNER,
            'display_name' => 'Owner Library',
        ], self::OWNER_TOKEN));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertKeys([...self::PUBLIC_KEYS, ...self::OWNER_ONLY_KEYS], self::decode($response));
    }

    public function testRecoveryAnswersTheOwnerFieldsAndTheNewSecrets(): void
    {
        $owner = self::ownerProfile(listed: true);

        $response = $this->controller($owner, recoverResult: [
            'profile' => $owner,
            'write_token' => 'new-write-token',
            'recovery_code' => 'NEWC-ODEN-EWCO',
        ])->recoverProfile(self::post('/api/directory/recover', [
            'node_id' => self::OWNER,
            'recovery_code' => 'ABCD-EFGH-JKLM',
        ]));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $data = self::decode($response);
        self::assertKeys(
            [...self::PUBLIC_KEYS, ...self::OWNER_ONLY_KEYS, 'write_token', 'recovery_code'],
            $data,
        );
        self::assertSame('new-write-token', $data['write_token']);
        self::assertTrue($data['is_listed']);
    }
}
