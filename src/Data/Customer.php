<?php

namespace Workytip\EgyptPayments\Data;

/**
 * Who pays. Paymob requires first name, last name, email and phone on every payment
 * (billing_data); missing values are sent as "NA", which Paymob accepts.
 */
final readonly class Customer
{
    public function __construct(
        public string $firstName,
        public string $lastName = '',
        public ?string $email = null,
        public ?string $phone = null,
    ) {}

    /**
     * Splits "Ahmed Ali Hassan" into "Ahmed" and "Ali Hassan": a full name is often all an
     * application has.
     */
    public static function fromFullName(string $name, ?string $email = null, ?string $phone = null): self
    {
        $parts = preg_split('/\s+/', trim($name), 2) ?: [''];

        return new self($parts[0], $parts[1] ?? '', $email, $phone);
    }
}
