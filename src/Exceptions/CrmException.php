<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Exceptions;

use AmjadIqbal\FilamentCrmSync\Support\Secrets;
use RuntimeException;
use Throwable;

/**
 * A CRM error whose message is safe to show and store: tokens are masked before it is built.
 */
class CrmException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, ?Throwable $previous = null)
    {
        parent::__construct(Secrets::mask($message), $status ?? 0, $previous);
    }
}
