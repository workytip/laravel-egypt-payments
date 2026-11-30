<?php

namespace Workytip\EgyptPayments\Exceptions;

use InvalidArgumentException;

/**
 * A key the gateway needs is missing from config/egypt-payments.php (usually from .env).
 */
final class InvalidConfigurationException extends InvalidArgumentException implements EgyptPaymentsException
{
    public static function missing(string $gateway, string $key, string $env): self
    {
        return new self("{$gateway}: set {$env} (egypt-payments.gateways.{$gateway}.{$key}).");
    }
}
