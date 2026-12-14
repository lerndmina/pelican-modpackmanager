<?php

namespace Cosmii02\ModpackManager\Support;

use RuntimeException;
use Throwable;

/** A request the outbound guard refused to send (or a response it refused to accept). */
class BlockedRequestException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
