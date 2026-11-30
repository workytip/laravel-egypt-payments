<?php

namespace Workytip\EgyptPayments\Data;

use InvalidArgumentException;

/**
 * Everything a gateway needs to open a hosted checkout page.
 *
 * $reference is **your** id for this payment (e.g. "payment-1042"). Gateways send it back
 * in their webhooks, which is how a webhook is matched to your payment row. It must be
 * unique per checkout: gateways refuse a reference they have seen before.
 *
 * $webhookUrl is where the gateway tells your server the result (server to server).
 * $returnUrl is where the customer's browser goes back to. Only the webhook (or
 * EgyptPayments::gateway()->status()) proves a payment: anyone can open the return URL.
 */
final readonly class CheckoutRequest
{
    /**
     * @param  list<Item>  $items  what is being paid for; when given, their total must equal $money
     * @param  array<string, string|int|bool|null>  $metadata  extra values some gateways echo back
     */
    public function __construct(
        public string $reference,
        public Money $money,
        public Customer $customer,
        public array $items = [],
        public ?string $returnUrl = null,
        public ?string $webhookUrl = null,
        public int $expiresInMinutes = 30,
        public ?string $description = null,
        public array $metadata = [],
    ) {
        if ($reference === '') {
            throw new InvalidArgumentException('The checkout needs a reference (your id for this payment).');
        }
        if ($money->amount === 0) {
            throw new InvalidArgumentException('A checkout cannot be for 0.');
        }
        // Checked here, not left to the gateway: Paymob rejects a mismatch with an unclear
        // error, and a wrong total shown on the payment page is a bug in the caller
        if ($items !== [] && array_sum(array_map(fn (Item $item) => $item->total(), $items)) !== $money->amount) {
            throw new InvalidArgumentException('The items must add up to the amount being charged.');
        }
    }

    /**
     * The items, or a single line for the whole amount when none were given (Paymob needs
     * at least one).
     *
     * @return list<Item>
     */
    public function itemsOrSingleLine(): array
    {
        return $this->items !== [] ? $this->items : [new Item($this->description ?? $this->reference, $this->money->amount)];
    }
}
