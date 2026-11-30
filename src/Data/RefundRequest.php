<?php

namespace Workytip\EgyptPayments\Data;

/**
 * Give money back for a succeeded payment. Take the ids from its WebhookEvent (or
 * PaymentInfo): Paymob refunds a transaction id, Kashier an order id ($gatewayReference),
 * so pass both and each gateway uses what it needs.
 *
 * $idempotencyKey: the same key for every attempt of the same refund (e.g. "refund-{id}").
 * A gateway that supports idempotency keys (Stripe, if you add it with extend()) refunds
 * only once however many times the call is retried. Paymob and Kashier have none: they
 * ignore it, so record the refund before calling and check status() before retrying.
 */
final readonly class RefundRequest
{
    public function __construct(
        public ?string $gatewayReference,
        public ?string $transactionId,
        public Money $money,
        public ?string $reason = null,
        public ?string $idempotencyKey = null,
    ) {}
}
