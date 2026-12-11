<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\LibraryProfile;
use PHPUnit\Framework\TestCase;

/**
 * Freezes what a profile shows to whom.
 *
 * toPublicArray() is served without authentication by the directory listing
 * and the profile route. Device fields, the app version, the last contact
 * date and the two counters once sat in it, readable by anyone: nothing
 * failed when they were added. The exact key list is pinned here so that a
 * new field cannot reach the public answer without this test being edited
 * on purpose.
 */
final class LibraryProfilePublicFieldsTest extends TestCase
{
    /** What another library needs to see, and nothing else. */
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

    /** Added for the library itself, on proof of its write token. */
    private const OWNER_ONLY_KEYS = [
        'last_seen_at',
        'view_count',
        'hijack_attempts_total',
        'device_model',
        'device_fingerprint',
        'app_version',
    ];

    private static function profile(): LibraryProfile
    {
        $profile = new LibraryProfile('node-abc', 'write-tok', 'Test Library');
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

    public function testPublicArrayHasExactlyThePublicKeys(): void
    {
        $expected = self::PUBLIC_KEYS;
        sort($expected);
        $actual = array_keys(self::profile()->toPublicArray());
        sort($actual);

        self::assertSame($expected, $actual);
    }

    public function testOwnerArrayIsThePublicOnePlusTheOwnerOnlyKeys(): void
    {
        $profile = self::profile();
        $owner = $profile->toOwnerArray();

        $expected = [...self::PUBLIC_KEYS, ...self::OWNER_ONLY_KEYS];
        sort($expected);
        $actual = array_keys($owner);
        sort($actual);
        self::assertSame($expected, $actual);

        // Same values as the public answer for the shared keys.
        self::assertSame($profile->toPublicArray(), array_intersect_key($owner, array_flip(self::PUBLIC_KEYS)));

        self::assertSame('Pixel 8', $owner['device_model']);
        self::assertSame(str_repeat('ab', 32), $owner['device_fingerprint']);
        self::assertSame('1.4.1+600', $owner['app_version']);
        self::assertSame(1, $owner['view_count']);
        self::assertSame(0, $owner['hijack_attempts_total']);
        self::assertNotNull($owner['last_seen_at']);
    }

    public function testNeitherArrayCarriesCredentials(): void
    {
        $profile = self::profile();

        foreach ([$profile->toPublicArray(), $profile->toOwnerArray()] as $data) {
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('write-tok', $json);
            self::assertStringNotContainsString('relay-secret', $json);
            self::assertStringNotContainsString('mailbox-1', $json);
            self::assertArrayNotHasKey('recovery_code_hash', $data);
        }
    }
}
