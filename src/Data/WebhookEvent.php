<?php

namespace Workytip\EgyptPayments\Data;

use Carbon\CarbonImmutable;
use Workytip\EgyptPayments\Enums\PaymentStatus;

/**
 * A gateway notification, after its signature was verified, in the same shape for every
 * gateway.
 *
 * **Not every field is covered by the gateway's signature.** $unsigned lists the properties
 * of this object whose value comes (fully or partly) from parts of the notification the
 * gateway does not sign: someone who has a real notification could change those without
 * breaking the signature. Never let an unsigned field decide anything on its own:
 *
 * - Paymob signs its own order id ($gatewayReference), not your reference: find the payment
 *   by $gatewayReference (it equals Checkout::$gatewayReference from createCheckout).
 * - Kashier does not sign the event type, so $status is partly unsigned: rely on your own
 *   payment's state (a succeeded payment cannot succeed again), or confirm with status().
 *
 * In every case, check $money against the amount you asked for before marking a payment paid.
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
     * @param  list<string>  $unsigned  properties not (fully) covered by the signature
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
        public array $unsigned = [],
    ) {}

    /**
     * Whether this property's value is covered by the gateway's signature.
     */
    public function isSigned(string $property): bool
    {
        return ! in_array($property, $this->unsigned, true);
    }
}
