<?php

namespace Workytip\EgyptPayments\Data;

/**
 * One line on the checkout page ("Graduation 2026 · Guest ticket"). $amount is the price of
 * one unit, in minor units.
 */
final readonly class Item
{
    public function __construct(
        public string $name,
        public int $amount,
        public int $quantity = 1,
        public ?string $description = null,
    ) {}

    public function total(): int
    {
        return $this->amount * $this->quantity;
    }
}
