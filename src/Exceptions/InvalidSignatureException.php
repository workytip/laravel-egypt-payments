<?php

namespace Workytip\EgyptPayments\Exceptions;

use RuntimeException;

/**
 * A webhook whose signature does not match: it was not sent by the gateway, or was changed
 * on the way. Never act on it.
 */
final class InvalidSignatureException extends RuntimeException implements EgyptPaymentsException
{
    public static function for(string $gateway): self
    {
        return new self("The {$gateway} webhook signature is missing or invalid.");
    }
}
