<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LibraryProfileRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LibraryProfileRepository::class)]
#[ORM\Table(name: 'library_profiles')]
#[ORM\Index(columns: ['is_listed'], name: 'idx_library_profiles_listed')]
#[ORM\Index(columns: ['last_seen_at'], name: 'idx_library_profiles_last_seen')]
class LibraryProfile
{
    /** Cryptographic node identity (public key fingerprint). Immutable after creation. */
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 128)]
    private string $nodeId;

    /** Shared secret returned once at registration. Required for all write operations. */
    #[ORM\Column(type: 'string', length: 64)]
    private string $writeToken;

    #[ORM\Column(type: 'string', length: 255)]
    private string $displayName;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: 'integer')]
    private int $bookCount = 0;

    #[ORM\Column(type: 'string', length: 5, nullable: true)]
    private ?string $locationCountry = null;

    /**
     * GeoNames populated-place ID (feature class P) opted into by the user.
     * Closed-list client-side; hub stores without FK (see ADR-035).
     */
    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $locationCityId = null;

    /**
     * When true: A's follow request stays pending until B manually approves it.
     * When false: follow requests are auto-approved and the catalog is served publicly.
     */
    #[ORM\Column(type: 'boolean')]
    private bool $requiresApproval = true;

    /**
     * Limits who can send follow requests.
     * Allowed values: 'everyone' | 'individuals_only' | 'institutions_only'
     */
    #[ORM\Column(type: 'string', length: 20)]
    private string $acceptFrom = 'everyone';

    /**
     * Whether this library accepts borrow requests from followers via the hub.
     * Default is `false` (opt-in): publishing a library should not
     * automatically expose the owner to unsolicited physical-loan requests.
     */
    #[ORM\Column(type: 'boolean')]
    private bool $allowBorrowing = false;

    /**
     * ADR-076 D5: the library runs a build that opens sealed borrow requests.
     * Unlike the other flags it is rewritten by every registration, absent
     * meaning false, so a device back on an older build stops receiving
     * sealed requests.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $sealedBorrow = false;

    /** Whether this library appears in the public directory. */
    #[ORM\Column(type: 'boolean')]
    private bool $isListed = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    /** X25519 public key (hex-encoded, 64 chars). Required for E2EE contact sharing. */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $x25519PublicKey = null;

    /** Public website URL. Visible to all directory visitors. */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $website = null;

    /** Hardware model name (e.g. "SM-A405FN", "iPhone14,2"). Informational only. */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $deviceModel = null;

    /** SHA-256 hash of a platform-specific device identifier. Helps detect duplicate profiles after reinstall. */
    #[ORM\Column(type: 'string', length: 128, nullable: true)]
    private ?string $deviceFingerprint = null;

    /** Client app version reported at last register/heartbeat (e.g. "0.9.0-alpha.1+422"). Informational. */
    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $appVersion = null;

    /** Relay hub URL (e.g. "https://hub.bibliogenius.org"). Enables credential refresh for relay-only peers. */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $relayUrl = null;

    /** Relay mailbox UUID. Peers deposit encrypted messages here. */
    #[ORM\Column(type: 'string', length: 128, nullable: true)]
    private ?string $relayMailboxId = null;

    /** Relay mailbox write token. Allows peers to deposit messages (NOT to read them). */
    #[ORM\Column(type: 'string', length: 128, nullable: true)]
    private ?string $relayWriteToken = null;

    /** JSON avatar configuration (DiceBear style + seed + customisation). Opaque to hub. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $avatarConfig = null;

    /**
     * BCrypt hash of the one-time recovery code (KAN-286). Legacy rows from
     * before the migration may still hold a raw SHA-256 hex digest; the
     * verify path accepts both formats and the service upgrades them on
     * next successful use. Never exposed via API.
     *
     * Column length 64 fits both: BCrypt is 60 chars, SHA-256 hex is 64.
     */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $recoveryCodeHash = null;

    /** Total number of catalog views (incremented with 15-min cooldown per visitor). */
    #[ORM\Column(type: 'integer')]
    private int $viewCount = 0;

    /**
     * Monotonic count of mailbox hijack attempts caught by the service-level
     * ownership check (ADR-031). The 24h-rolling figure shown on the
     * dashboard is computed from hub_events; this column is the authoritative
     * cumulative total kept even if hub_events rows are purged by TTL.
     */
    #[ORM\Column(type: 'integer')]
    private int $hijackAttemptsTotal = 0;

    public function __construct(string $nodeId, string $writeToken, string $displayName)
    {
        $this->nodeId = $nodeId;
        $this->writeToken = $writeToken;
        $this->displayName = $displayName;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function __toString(): string
    {
        return sprintf('%s (%s)', $this->displayName, substr($this->nodeId, 0, 8));
    }

    public function getNodeId(): string
    {
        return $this->nodeId;
    }

    public function getWriteToken(): string
    {
        return $this->writeToken;
    }

    public function getDisplayName(): string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): static
    {
        $this->displayName = $displayName;
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;
        return $this;
    }

    public function getBookCount(): int
    {
        return $this->bookCount;
    }

    public function setBookCount(int $bookCount): static
    {
        $this->bookCount = $bookCount;
        return $this;
    }

    public function getLocationCountry(): ?string
    {
        return $this->locationCountry;
    }

    public function setLocationCountry(?string $locationCountry): static
    {
        $this->locationCountry = $locationCountry;
        return $this;
    }

    public function getLocationCityId(): ?int
    {
        return $this->locationCityId;
    }

    public function setLocationCityId(?int $locationCityId): static
    {
        $this->locationCityId = $locationCityId;
        return $this;
    }

    public function isRequiresApproval(): bool
    {
        return $this->requiresApproval;
    }

    public function setRequiresApproval(bool $requiresApproval): static
    {
        $this->requiresApproval = $requiresApproval;
        return $this;
    }

    public function getAcceptFrom(): string
    {
        return $this->acceptFrom;
    }

    public function setAcceptFrom(string $acceptFrom): static
    {
        $this->acceptFrom = $acceptFrom;
        return $this;
    }

    public function isSealedBorrow(): bool
    {
        return $this->sealedBorrow;
    }

    public function setSealedBorrow(bool $sealedBorrow): static
    {
        $this->sealedBorrow = $sealedBorrow;
        return $this;
    }

    public function isAllowBorrowing(): bool
    {
        return $this->allowBorrowing;
    }

    public function setAllowBorrowing(bool $allowBorrowing): static
    {
        $this->allowBorrowing = $allowBorrowing;
        return $this;
    }

    public function isListed(): bool
    {
        return $this->isListed;
    }

    public function setIsListed(bool $isListed): static
    {
        $this->isListed = $isListed;
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastSeenAt(): ?\DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function touchLastSeen(): static
    {
        $this->lastSeenAt = new \DateTimeImmutable();
        return $this;
    }

    public function getViewCount(): int
    {
        return $this->viewCount;
    }

    public function incrementViewCount(): static
    {
        $this->viewCount++;
        return $this;
    }

    public function getHijackAttemptsTotal(): int
    {
        return $this->hijackAttemptsTotal;
    }

    public function getX25519PublicKey(): ?string
    {
        return $this->x25519PublicKey;
    }

    public function setX25519PublicKey(?string $x25519PublicKey): static
    {
        $this->x25519PublicKey = $x25519PublicKey;
        return $this;
    }

    public function getWebsite(): ?string
    {
        return $this->website;
    }

    public function setWebsite(?string $website): static
    {
        $this->website = $website;
        return $this;
    }

    public function getDeviceModel(): ?string
    {
        return $this->deviceModel;
    }

    public function setDeviceModel(?string $deviceModel): static
    {
        $this->deviceModel = $deviceModel;
        return $this;
    }

    public function getDeviceFingerprint(): ?string
    {
        return $this->deviceFingerprint;
    }

    public function setDeviceFingerprint(?string $deviceFingerprint): static
    {
        $this->deviceFingerprint = $deviceFingerprint;
        return $this;
    }

    public function getAppVersion(): ?string
    {
        return $this->appVersion;
    }

    public function setAppVersion(?string $appVersion): static
    {
        $this->appVersion = $appVersion;
        return $this;
    }

    public function getRelayUrl(): ?string
    {
        return $this->relayUrl;
    }

    public function setRelayUrl(?string $relayUrl): static
    {
        $this->relayUrl = $relayUrl;
        return $this;
    }

    public function getRelayMailboxId(): ?string
    {
        return $this->relayMailboxId;
    }

    public function setRelayMailboxId(?string $relayMailboxId): static
    {
        $this->relayMailboxId = $relayMailboxId;
        return $this;
    }

    public function getRelayWriteToken(): ?string
    {
        return $this->relayWriteToken;
    }

    public function setRelayWriteToken(?string $relayWriteToken): static
    {
        $this->relayWriteToken = $relayWriteToken;
        return $this;
    }

    public function getAvatarConfig(): ?string
    {
        return $this->avatarConfig;
    }

    public function setAvatarConfig(?string $avatarConfig): static
    {
        $this->avatarConfig = $avatarConfig;
        return $this;
    }

    public function getRecoveryCodeHash(): ?string
    {
        return $this->recoveryCodeHash;
    }

    public function setRecoveryCodeHash(?string $hash): static
    {
        $this->recoveryCodeHash = $hash;
        return $this;
    }

    /** Regenerates the write_token. Returns the new raw token. */
    public function resetWriteToken(): string
    {
        $this->writeToken = bin2hex(random_bytes(32));
        return $this->writeToken;
    }

    /**
     * Verifies a plaintext recovery code against the stored hash.
     *
     * Dual-format aware (KAN-286):
     *   - BCrypt hash (current): delegate to password_verify (timing-safe).
     *   - Legacy SHA-256 hex digest: timing-safe hash_equals fallback.
     *
     * Pure read: a successful match against a legacy hash does NOT mutate
     * the entity. Callers must check recoveryCodeNeedsRehash() and persist
     * a fresh BCrypt hash themselves so the upgrade window stays explicit.
     */
    public function verifyRecoveryCode(string $code): bool
    {
        if ($this->recoveryCodeHash === null) {
            return false;
        }
        if ($this->isLegacyRecoveryCodeHash()) {
            return hash_equals($this->recoveryCodeHash, hash('sha256', $code));
        }
        return password_verify($code, $this->recoveryCodeHash);
    }

    /**
     * Returns true when the stored hash is in the legacy SHA-256 format and
     * should be upgraded to BCrypt on next successful verification (KAN-286).
     */
    public function recoveryCodeNeedsRehash(): bool
    {
        return $this->isLegacyRecoveryCodeHash();
    }

    /**
     * Legacy SHA-256 digests are exactly 64 lowercase hex chars. BCrypt
     * hashes always begin with $2y$/$2a$/$2b$, so the patterns never collide.
     */
    private function isLegacyRecoveryCodeHash(): bool
    {
        return $this->recoveryCodeHash !== null
            && preg_match('/^[0-9a-f]{64}$/', $this->recoveryCodeHash) === 1;
    }

    /**
     * What any visitor may read: the directory listing and the profile route
     * serve this without authentication. Keep it to what another library
     * needs to find, follow and reach this one. Relay credentials and the
     * recovery hash are excluded (OWASP A01), and so is everything that
     * describes the device or its activity: see toOwnerArray(). The key list
     * is pinned by LibraryProfilePublicFieldsTest.
     */
    public function toPublicArray(): array
    {
        return [
            'node_id'           => $this->nodeId,
            'display_name'      => $this->displayName,
            'description'       => $this->description,
            'book_count'        => $this->bookCount,
            'location_country'  => $this->locationCountry,
            'location_city_id'  => $this->locationCityId,
            'requires_approval' => $this->requiresApproval,
            'allow_borrowing'   => $this->allowBorrowing,
            // One bit, not a version: a follower seals its borrow request
            // only when the lender says it can open one (ADR-076 D5).
            'sealed_borrow'     => $this->sealedBorrow,
            // Returned so a client that re-registers without the flag (relay
            // refresh, rename, silent registration after a purge) mirrors
            // the hub instead of a local default. Not a disclosure: a
            // profile outside the directory listing is unlisted by
            // construction.
            'is_listed'         => $this->isListed,
            'x25519_public_key' => $this->x25519PublicKey,
            'website'           => $this->website,
            'avatar_config'     => $this->avatarConfig,
        ];
    }

    /**
     * The profile as the library itself reads it: the public fields plus
     * what it sent about its device and what the hub counted for it. Only
     * for answers to a caller that proved it owns this profile (registration,
     * recovery, or its own write token on the profile route). The app reads
     * its view count here.
     */
    public function toOwnerArray(): array
    {
        return $this->toPublicArray() + [
            'last_seen_at'          => $this->lastSeenAt?->format(\DateTimeInterface::ATOM),
            'view_count'            => $this->viewCount,
            'hijack_attempts_total' => $this->hijackAttemptsTotal,
            'device_model'          => $this->deviceModel,
            'device_fingerprint'    => $this->deviceFingerprint,
            'app_version'           => $this->appVersion,
        ];
    }
}
