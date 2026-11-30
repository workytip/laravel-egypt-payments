<?php

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;
use Workytip\EgyptPayments\Facades\EgyptPayments;
use Workytip\EgyptPayments\Gateways\Kashier\KashierSignature;

/**
 * A webhook as Kashier sends it, signed with the test Payment API key.
 */
function kashierWebhook(string $event, array $data, ?string $signature = null): Request
{
    $data = [...$data, 'signatureKeys' => array_keys($data)];
    $body = json_encode(['event' => $event, 'data' => $data]);

    return Request::create('/webhooks/kashier', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_KASHIER_SIGNATURE' => $signature ?? KashierSignature::sign($data, 'kashier-api-key'),
    ], content: $body);
}

it('opens a payment session with the amount in major units and both keys', function () {
    Http::fake(['test-api.kashier.io/v3/payment/sessions' => Http::response(['_id' => 'ses_123', 'sessionUrl' => 'https://payments.kashier.io/session/ses_123?mode=test'], 201)]);

    $checkout = EgyptPayments::gateway('kashier')->createCheckout(new CheckoutRequest(
        reference: 'payment-1042',
        money: new Money(15050),
        customer: new Customer('Ahmed', 'Ali', 'ahmed@example.com'),
        returnUrl: 'https://shop.example/paid',
        webhookUrl: 'https://shop.example/webhooks/kashier',
    ));

    expect($checkout->url)->toBe('https://payments.kashier.io/session/ses_123?mode=test')
        ->and($checkout->gatewayReference)->toBe('ses_123');
    Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://test-api.kashier.io/v3/payment/sessions'
        && $request->header('Authorization') === ['kashier-secret']
        && $request->header('api-key') === ['kashier-api-key']
        && $request['amount'] === '150.50'
        && $request['order'] === 'payment-1042'
        && $request['merchantId'] === 'MID-123-456'
        && $request['serverWebhook'] === 'https://shop.example/webhooks/kashier'
        && $request['merchantRedirect'] === 'https://shop.example/paid');
});

it('uses the live hosts in live mode', function () {
    config(['egypt-payments.gateways.kashier.mode' => 'live']);
    Http::fake(['api.kashier.io/*' => Http::response(['sessionUrl' => 'https://payments.kashier.io/session/ses_9'])]);

    expect(EgyptPayments::gateway('kashier')->createCheckout(new CheckoutRequest('p-1', new Money(100), new Customer('A')))->gatewayReference)->toBe('ses_9');
    Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), 'https://api.kashier.io/'));
});

it('turns a signed pay webhook into a succeeded payment with your reference', function () {
    $event = EgyptPayments::gateway('kashier')->parseWebhook(kashierWebhook('pay', [
        'merchantOrderId' => 'payment-1042', 'kashierOrderId' => 'ko-77', 'transactionId' => 'TX-1',
        'status' => 'SUCCESS', 'amount' => 150.5, 'currency' => 'EGP', 'cardMask' => '5123 45** **** 2346',
    ]));

    expect($event)
        ->status->toBe(PaymentStatus::Succeeded)
        ->reference->toBe('payment-1042')
        ->gatewayReference->toBe('ko-77')
        ->transactionId->toBe('TX-1')
        ->id->toBe('kashier-TX-1-pay')
        ->and($event->money->amount)->toBe(15050);
});

it('maps failures, refunds and events it does not use', function (string $event, string $status, PaymentStatus $expected) {
    $parsed = EgyptPayments::gateway('kashier')->parseWebhook(kashierWebhook($event, ['merchantOrderId' => 'p-1', 'transactionId' => 'TX-2', 'status' => $status]));

    expect($parsed->status)->toBe($expected);
})->with([
    'declined' => ['pay', 'FAILURE', PaymentStatus::Failed],
    'refunded' => ['refund', 'SUCCESS', PaymentStatus::Refunded],
    'authorized, not captured' => ['authorize', 'SUCCESS', PaymentStatus::Pending],
    'unknown event' => ['something_new', 'SUCCESS', PaymentStatus::Ignored],
]);

it('rejects a webhook whose signature does not match', function () {
    $forged = kashierWebhook('pay', ['merchantOrderId' => 'p-1', 'status' => 'SUCCESS', 'amount' => 1], signature: str_repeat('0', 64));

    expect(fn () => EgyptPayments::gateway('kashier')->parseWebhook($forged))->toThrow(InvalidSignatureException::class);
});

it('reads the order status, refunded total included', function () {
    Http::fake(['test-api.kashier.io/v3/payment/orders*' => Http::response(['data' => [[
        'status' => 'CAPTURED', 'kashierOrderId' => 'ko-77', 'order' => ['amount' => 150.5, 'currency' => 'EGP'],
        'totalRefundedAmount' => 50, 'transactions' => [['transactionId' => 'TX-1']],
    ]]])]);

    $info = EgyptPayments::gateway('kashier')->status('payment-1042');

    expect($info)->status->toBe(PaymentStatus::Refunded)->gatewayReference->toBe('ko-77')
        ->and($info->money->amount)->toBe(15050)
        ->and($info->refunded->amount)->toBe(5000);
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'search=payment-1042'));
});

it('refunds through the fep host with the Kashier order id', function () {
    Http::fake(['test-fep.kashier.io/v3/orders/ko-77' => Http::response(['status' => 'SUCCESS', 'response' => ['transactionId' => 'TX-R1']])]);

    $refund = EgyptPayments::gateway('kashier')->refund(new RefundRequest('ko-77', 'TX-1', new Money(5000), 'Cancelled'));

    expect($refund->id)->toBe('TX-R1');
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PUT'
        && $request['apiOperation'] === 'REFUND' && $request['transaction']['amount'] === 50.0 && $request['reason'] === 'Cancelled');
});

it('reports what Kashier answered when it refuses', function () {
    Http::fake(['*' => Http::response(['message' => 'Invalid merchant'], 401)]);

    try {
        EgyptPayments::gateway('kashier')->createCheckout(new CheckoutRequest('p-1', new Money(100), new Customer('A')));
        $this->fail('Expected an exception');
    } catch (GatewayException $e) {
        expect($e->getMessage())->toBe('kashier: Invalid merchant')->and($e->status)->toBe(401)->and($e->response)->toBe(['message' => 'Invalid merchant']);
    }
});
