<?php

use Illuminate\Support\Facades\Http;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidConfigurationException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;
use Workytip\EgyptPayments\Facades\EgyptPayments;
use Workytip\EgyptPayments\PaymentsManager;

it('runs a whole payment on the fake gateway without any network', function () {
    Http::preventStrayRequests();
    $fake = EgyptPayments::gateway('fake');

    $checkout = $fake->createCheckout(new CheckoutRequest('payment-7', new Money(20000), new Customer('Mona')));
    $event = $fake->parseWebhook($fake->webhook('payment-7'));
    $fake->refund(new RefundRequest(null, $event->transactionId, new Money(5000)));

    expect($checkout->url)->toContain('reference=payment-7')
        ->and($event)->status->toBe(PaymentStatus::Succeeded)->reference->toBe('payment-7')
        ->and($fake->status('payment-7'))->status->toBe(PaymentStatus::Refunded)
        ->and($fake->status('payment-7')->refunded->amount)->toBe(5000);
});

it('signs fake webhooks, so tests also prove forged ones are refused', function () {
    $fake = EgyptPayments::gateway('fake');
    $fake->createCheckout(new CheckoutRequest('payment-8', new Money(100), new Customer('Mona')));
    $request = $fake->webhook('payment-8', PaymentStatus::Failed, 'Insufficient funds');
    $request->headers->set('X-Fake-Signature', 'forged');

    expect(fn () => $fake->parseWebhook($request))->toThrow(InvalidSignatureException::class);
});

it('never refunds more than was paid', function () {
    $fake = EgyptPayments::gateway('fake');
    $fake->createCheckout(new CheckoutRequest('payment-9', new Money(100), new Customer('Mona')));
    $event = $fake->parseWebhook($fake->webhook('payment-9'));

    expect(fn () => $fake->refund(new RefundRequest(null, $event->transactionId, new Money(101))))->toThrow(GatewayException::class, 'larger');
});

it('refuses the fake gateway when it is disabled', function () {
    config(['egypt-payments.gateways.fake.enabled' => false]);

    expect(fn () => EgyptPayments::gateway('fake'))->toThrow(InvalidArgumentException::class, 'disabled');
});

it('names the missing environment variable', function () {
    config(['egypt-payments.gateways.kashier.api_key' => null]);

    expect(fn () => EgyptPayments::gateway('kashier'))->toThrow(InvalidConfigurationException::class, 'KASHIER_API_KEY');
});

it('lists the gateways that are configured, and uses the default one', function () {
    config(['egypt-payments.gateways.paymob.secret_key' => null, 'egypt-payments.default' => 'kashier']);

    expect(EgyptPayments::available())->toBe(['kashier', 'fake'])
        ->and(EgyptPayments::gateway()->name())->toBe('kashier');
});

it('remembers fake payments across requests, in the cache', function () {
    EgyptPayments::gateway('fake')->createCheckout(new CheckoutRequest('payment-10', new Money(500), new Customer('Mona')));

    // A new manager is what the next HTTP request (a new PHP process) gets
    app()->forgetInstance(PaymentsManager::class);
    $fake = app(PaymentsManager::class)->gateway('fake');

    expect($fake->parseWebhook($fake->webhook('payment-10'))->reference)->toBe('payment-10')
        ->and($fake->status('payment-10')->status)->toBe(PaymentStatus::Succeeded);
});

it('puts the reference in the checkout URL where {reference} is', function () {
    config(['egypt-payments.gateways.fake.checkout_url' => 'https://app.test/fake-checkout/{reference}']);

    expect(EgyptPayments::gateway('fake')->createCheckout(new CheckoutRequest('payment 11', new Money(500), new Customer('Mona')))->url)
        ->toBe('https://app.test/fake-checkout/payment%2011');
});

it('stores plain values in the cache, which Laravel refuses to unserialize objects from', function () {
    // A real store that serializes (unlike "array"), with Laravel 13's safe default:
    // objects coming back from the cache are not rebuilt
    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => sys_get_temp_dir().'/egypt-payments-test-'.getmypid()],
        'cache.serializable_classes' => false,
    ]);
    EgyptPayments::gateway('fake')->createCheckout(new CheckoutRequest('payment-12', new Money(1500), new Customer('Mona')));

    app()->forgetInstance(PaymentsManager::class);
    app('cache')->forgetDriver('file');
    $fake = app(PaymentsManager::class)->gateway('fake');

    $event = $fake->parseWebhook($fake->webhook('payment-12'));
    $fake->refund(new RefundRequest(null, $event->transactionId, new Money(500)));

    expect($event->money)->toEqual(new Money(1500))
        ->and($fake->status('payment-12'))->status->toBe(PaymentStatus::Refunded)
        ->and($fake->status('payment-12')->refunded)->toEqual(new Money(500));
});

it('keeps the fake gateway off outside local and testing unless enabled explicitly', function (?string $env, bool $enabled) {
    // env() reads $_SERVER and $_ENV before getenv(): set (or remove) all three, then restore
    $set = function (?string $value): void {
        foreach (['_SERVER', '_ENV'] as $global) {
            if ($value === null) {
                unset($GLOBALS[$global]['APP_ENV']);
            } else {
                $GLOBALS[$global]['APP_ENV'] = $value;
            }
        }
        putenv($value === null ? 'APP_ENV' : "APP_ENV={$value}");
    };
    $set($env);
    try {
        $config = require __DIR__.'/../../config/egypt-payments.php';
    } finally {
        $set('testing');
    }

    expect($config['gateways']['fake']['enabled'])->toBe($enabled);
})->with([
    'local' => ['local', true],
    'testing' => ['testing', true],
    'staging' => ['staging', false],
    'production' => ['production', false],
    'not set' => [null, false],
]);

it('refuses a fake gateway without a signing secret', function () {
    config(['app.key' => '', 'egypt-payments.gateways.fake.secret' => null]);

    expect(fn () => EgyptPayments::gateway('fake'))->toThrow(InvalidConfigurationException::class);
});
