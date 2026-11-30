<?php

namespace Workytip\EgyptPayments\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The gateway refused a request or could not be reached. $response is its answer, when there
 * was one (for logs: it can explain a refusal).
 */
final class GatewayException extends RuntimeException implements EgyptPaymentsException
{
    /**
     * @param  array<string, mixed>|null  $response
     */
    public function __construct(
        public readonly string $gateway,
        string $message,
        public readonly ?int $status = null,
        public readonly ?array $response = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct("{$gateway}: {$message}", 0, $previous);
    }
}
