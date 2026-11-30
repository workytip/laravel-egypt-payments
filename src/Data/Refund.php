<?php

namespace Workytip\EgyptPayments\Data;

/**
 * The gateway accepted the refund request. Money takes days to reach the card; the final
 * result also arrives as a webhook (PaymentStatus::Refunded).
 */
final readonly class Refund
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ?string $id,
        public array $raw = [],
    ) {}
}
