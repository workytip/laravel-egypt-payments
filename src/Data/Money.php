<?php

namespace Workytip\EgyptPayments\Data;

use InvalidArgumentException;

/**
 * An amount of money in **minor units** (piastres, cents): EGP 150.50 is Money(15050, 'EGP').
 *
 * Why integers: floats cannot store most decimal numbers exactly (0.1 + 0.2 is
 * 0.30000000000000004 in PHP and JavaScript). Summing prices or comparing amounts with
 * floats eventually gives a wrong piastre. Integers are exact. Gateways that want major
 * units ("150.50", like Kashier) get them from toMajor(), only at the edge.
 */
final readonly class Money
{
    public function __construct(
        public int $amount,
        public string $currency = 'EGP',
    ) {
        if ($amount < 0) {
            throw new InvalidArgumentException('An amount cannot be negative.');
        }
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException("The currency must be a 3-letter ISO code like EGP, not \"{$currency}\".");
        }
    }

    /**
     * From major units as a gateway sends them (150.5 or "150.50"). round() first: 150.50 * 100
     * may be 15049.999999999998 as a float, and (int) alone would cut it to 15049.
     */
    public static function fromMajor(float|int|string $amount, string $currency = 'EGP'): self
    {
        return new self((int) round(((float) $amount) * 100), strtoupper($currency));
    }

    /** "150.50": two decimals, a dot, no thousands separator. */
    public function toMajor(): string
    {
        return number_format($this->amount / 100, 2, '.', '');
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount && $this->currency === $other->currency;
    }
}
