<?php

namespace Workytip\EgyptPayments\Data;

/**
 * Give money back for a succeeded payment. Take the ids from its WebhookEvent (or
 * PaymentInfo): Paymob refunds a transaction id, Kashier an order id ($gatewayReference),
 * so pass both and each gateway uses what it needs.
 */
final readonly class RefundRequest
{
    public function __construct(
        public ?string $gatewayReference,
        public ?string $transactionId,
        public Money $money,
        public ?string $reason = null,
    ) {}
}
