<?php

namespace Workytip\EgyptPayments\Data;

use Carbon\CarbonImmutable;

/**
 * An opened checkout: send the customer to $url.
 *
 * $gatewayReference is the gateway's own id for it (Paymob's order id, Kashier's session
 * id). Store it with your payment: it identifies the payment in the gateway's dashboard.
 */
final readonly class Checkout
{
    /**
     * @param  array<string, mixed>  $raw  the gateway's full response, for logs and debugging
     */
    public function __construct(
        public string $url,
        public string $gatewayReference,
        public ?CarbonImmutable $expiresAt,
        public array $raw = [],
    ) {}
}
