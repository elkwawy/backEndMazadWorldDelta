<?php

namespace App\Exceptions;

use Exception;

/**
 * Phase 1 - Domain error for bid placement.
 *
 * Thrown by BidService::placeBid() for business-rule failures
 * (auction ended / not started / amount not higher / client not
 * verified). The HTTP status is carried on the exception so the
 * controller can map it directly to a response. Throwing inside
 * DB::transaction() also rolls the transaction back, which is what
 * makes a rejected bid leave no partial state behind.
 */
class BidException extends Exception
{
    public function __construct(string $message, protected int $status = 400)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
