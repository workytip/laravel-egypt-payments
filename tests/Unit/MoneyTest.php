<?php

use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Item;
use Workytip\EgyptPayments\Data\Money;

it('converts major units without float errors', function (float|string $major, int $minor) {
    expect(Money::fromMajor($major)->amount)->toBe($minor);
})->with([
    'a float that is not exact' => [0.29, 29],      // 0.29 * 100 = 28.999999999999996
    'a string with decimals' => ['150.50', 15050],
    'an integer amount' => [1, 100],
]);

it('formats major units the way gateways expect', function () {
    expect((new Money(15050))->toMajor())->toBe('150.50')
        ->and((new Money(100000))->toMajor())->toBe('1000.00');
});

it('refuses negative amounts and unknown currency formats', function () {
    expect(fn () => new Money(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new Money(100, 'egp'))->toThrow(InvalidArgumentException::class);
});

it('requires the items to add up to the amount charged', function () {
    $customer = new Customer('Ahmed', 'Ali');

    expect(fn () => new CheckoutRequest('p-1', new Money(30000), $customer, [new Item('Ticket', 15000, 2)]))->not->toThrow(InvalidArgumentException::class)
        ->and(fn () => new CheckoutRequest('p-1', new Money(30000), $customer, [new Item('Ticket', 15000)]))->toThrow(InvalidArgumentException::class, 'add up');
});

it('splits a full name for gateways that want first and last names', function () {
    expect(Customer::fromFullName('  Ahmed Ali Hassan '))->firstName->toBe('Ahmed')->lastName->toBe('Ali Hassan')
        ->and(Customer::fromFullName('Mona'))->lastName->toBe('');
});
