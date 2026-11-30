<?php

namespace Workytip\EgyptPayments\Data;

use Carbon\CarbonImmutable;
use Workytip\EgyptPayments\Enums\PaymentStatus;

/**
 * A gateway notification, after its signature was verified, in the same shape for every
 * gateway.
 *
 * **Gateways send the same notification more than once** (they retry when your answer is
 * slow or lost). $id is stable for one notification, so store it with a unique index and
 * skip a repeat: that makes your handler safe to run twice (idempotent).
 *
 * $reference is the reference you gave in CheckoutRequest: use it to find your payment.
 */
final readonly class WebhookEvent
{
    /**
     * @param  array<string, mixed>  $raw  the full notification, to store for debugging
     */
    public function __construct(
        public string $gateway,
        public string $id,
        public PaymentStatus $status,
        public ?string $reference,
        public ?string $gatewayReference,
        public ?string $transactionId,
        public ?Money $money,
        public CarbonImmutable $occurredAt,
        public ?string $failureReason = null,
        public array $raw = [],
    ) {}
}
