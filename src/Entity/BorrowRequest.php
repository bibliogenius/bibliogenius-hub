<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\BorrowRequestRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BorrowRequestRepository::class)]
#[ORM\Table(name: 'borrow_requests')]
#[ORM\Index(columns: ['lender_node_id', 'status'], name: 'idx_borrow_req_lender')]
#[ORM\Index(columns: ['requester_node_id', 'status'], name: 'idx_borrow_req_requester')]
#[ORM\Index(columns: ['expires_at'], name: 'idx_borrow_req_expires')]
class BorrowRequest
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_ACCEPTED  = 'accepted';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    /** The two readers of a request, each served its own sealed copy (ADR-076). */
    public const ROLE_LENDER    = 'lender';
    public const ROLE_REQUESTER = 'requester';

    /** Borrow requests expire after 30 days. */
    private const EXPIRY_DAYS = 30;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 128)]
    private string $requesterNodeId;

    #[ORM\Column(type: 'string', length: 128)]
    private string $lenderNodeId;

    #[ORM\Column(type: 'string', length: 20)]
    private string $isbn;

    #[ORM\Column(type: 'string', length: 500)]
    private string $bookTitle;

    #[ORM\Column(type: 'string', length: 20)]
    private string $status;

    /**
     * ADR-076: the book, sealed for the lender's published X25519 key. Opaque
     * to the hub, never decoded here. A row is sealed when this is not null;
     * its isbn and book_title are then empty strings.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $sealedForLender = null;

    /** ADR-076: the same book, sealed for the requester's own key. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $sealedForRequester = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resolvedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    public function __construct(string $requesterNodeId, string $lenderNodeId, string $isbn, string $bookTitle = '')
    {
        $this->requesterNodeId = $requesterNodeId;
        $this->lenderNodeId = $lenderNodeId;
        $this->isbn = $isbn;
        $this->bookTitle = $bookTitle;
        $this->status = self::STATUS_PENDING;
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify('+' . self::EXPIRY_DAYS . ' days');
    }

    /**
     * A request whose book the hub cannot read (ADR-076 D1): two sealed
     * copies, the clear fields left empty so older clients still parse it.
     */
    public static function sealed(
        string $requesterNodeId,
        string $lenderNodeId,
        string $sealedForLender,
        string $sealedForRequester,
    ): self {
        $request = new self($requesterNodeId, $lenderNodeId, '', '');
        $request->sealedForLender = $sealedForLender;
        $request->sealedForRequester = $sealedForRequester;

        return $request;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRequesterNodeId(): string
    {
        return $this->requesterNodeId;
    }

    public function getLenderNodeId(): string
    {
        return $this->lenderNodeId;
    }

    public function getIsbn(): string
    {
        return $this->isbn;
    }

    public function getBookTitle(): string
    {
        return $this->bookTitle;
    }

    public function isSealed(): bool
    {
        return $this->sealedForLender !== null;
    }

    public function getSealedForLender(): ?string
    {
        return $this->sealedForLender;
    }

    public function getSealedForRequester(): ?string
    {
        return $this->sealedForRequester;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function accept(): static
    {
        $this->status = self::STATUS_ACCEPTED;
        $this->resolvedAt = new \DateTimeImmutable();
        return $this;
    }

    public function reject(): static
    {
        $this->status = self::STATUS_REJECTED;
        $this->resolvedAt = new \DateTimeImmutable();
        return $this;
    }

    public function cancel(): static
    {
        $this->status = self::STATUS_CANCELLED;
        $this->resolvedAt = new \DateTimeImmutable();
        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getResolvedAt(): ?\DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /**
     * The request as one of its two parties reads it: the routing fields plus
     * the copy sealed for that party under `sealed_payload` (null on a clear
     * request). The other party's copy is never returned (ADR-076 D1).
     */
    public function toArrayFor(string $role): array
    {
        $payload = match ($role) {
            self::ROLE_LENDER    => $this->sealedForLender,
            self::ROLE_REQUESTER => $this->sealedForRequester,
            default              => throw new \InvalidArgumentException('Unknown borrow request role.'),
        };

        return $this->toArray() + ['sealed_payload' => $payload];
    }

    /** The routing fields and the clear book fields, without any sealed copy. */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'requester_node_id' => $this->requesterNodeId,
            'lender_node_id'    => $this->lenderNodeId,
            'isbn'              => $this->isbn,
            'book_title'        => $this->bookTitle,
            'status'            => $this->status,
            'created_at'        => $this->createdAt->format(\DateTimeInterface::ATOM),
            'resolved_at'       => $this->resolvedAt?->format(\DateTimeInterface::ATOM),
            'expires_at'        => $this->expiresAt->format(\DateTimeInterface::ATOM),
        ];
    }
}
