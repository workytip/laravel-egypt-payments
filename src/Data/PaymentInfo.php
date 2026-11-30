<?php

namespace Workytip\EgyptPayments\Data;

use Workytip\EgyptPayments\Enums\PaymentStatus;

/**
 * A payment as the gateway reports it when asked directly (status()), to double-check a
 * webhook or catch up on one that never arrived.
 */
final readonly class PaymentInfo
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public PaymentStatus $status,
        public string $reference,
        public ?string $gatewayReference,
        public ?string $transactionId,
        public ?Money $money,
        public ?Money $refunded = null,
        public array $raw = [],
    ) {}
}
