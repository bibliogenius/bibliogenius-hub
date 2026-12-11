<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Raised by DirectoryService when a requester already holds the maximum
 * number of pending, unexpired borrow requests toward one lender (ADR-076
 * D4, BORROW_MAX_PENDING_PER_PAIR).
 *
 * Extends \LogicException so it stays a 403; the controller catches it first
 * to add the machine-readable code the app translates.
 */
final class BorrowRequestLimitException extends \LogicException
{
    public const CODE = 'borrow_pending_limit';
}
