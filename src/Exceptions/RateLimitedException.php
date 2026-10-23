<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Exceptions;

class RateLimitedException extends CrmException
{
    public function __construct(string $message, public readonly int $retryAfter = 10)
    {
        parent::__construct($message, 429);
    }
}
