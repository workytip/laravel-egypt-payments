<?php

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Customer;
use Workytip\EgyptPayments\Data\Item;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidConfigurationException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;
use Workytip\EgyptPayments\Facades\EgyptPayments;
use Workytip\EgyptPayments\Gateways\Paymob\PaymobSignature;

/** A transaction callback `obj` with every signed field. */
function paymobTransaction(array $changes = []): array
{
    return array_replace_recursive([
        'id' => 192036465, 'pending' => false, 'amount_cents' => 15050, 'success' => true, 'is_auth' => false,
        'is_capture' => false, 'is_standalone_payment' => true, 'is_voided' => false, 'is_refunded' => false,
        'is_3d_secure' => true, 'integration_id' => 4321, 'has_parent_transaction' => false, 'error_occured' => false,
        'currency' => 'EGP', 'owner' => 302852, 'created_at' => '2026-12-28T15:42:10.123456',
        'order' => ['id' => 217503754, 'merchant_order_id' => 'payment-1042'],
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
        'data' => ['message' => 'Approved'],
    ], $changes);
}

function paymobCallback(array $obj, ?string $hmac = null, string $type = 'TRANSACTION'): Request
{
    return Request::create('/webhooks/paymob?hmac='.($hmac ?? PaymobSignature::sign($obj, 'hmac-secret')), 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['type' => $type, 'obj' => $obj]));
}

it('creates an intention and sends the customer to Unified Checkout', function () {
    Http::fake(['accept.paymob.com/v1/intention/' => Http::response(['id' => 'pi_test_1', 'client_secret' => 'egy_csk_test_abc', 'intention_order_id' => 217503754], 201)]);

    $checkout = EgyptPayments::gateway('paymob')->createCheckout(new CheckoutRequest(
        reference: 'payment-1042',
        money: new Money(30000),
        customer: new Customer('Ahmed', 'Ali', 'ahmed@example.com'),
        items: [new Item('Guest ticket', 15000, 2)],
        webhookUrl: 'https://shop.example/webhooks/paymob',
    ));

    expect($checkout->url)->toBe('https://accept.paymob.com/unifiedcheckout/?publicKey=egy_pk_test_public&clientSecret=egy_csk_test_abc')
        ->and($checkout->gatewayReference)->toBe('217503754');
    Http::assertSent(fn (HttpRequest $request) => $request->header('Authorization') === ['Token sk_test_secret']
        && $request['amount'] === 30000
        && $request['payment_methods'] === [4321, 'card']
        && $request['items'][0] === ['name' => 'Guest ticket', 'amount' => 15000, 'quantity' => 2]
        && $request['billing_data'] === ['first_name' => 'Ahmed', 'last_name' => 'Ali', 'email' => 'ahmed@example.com', 'phone_number' => 'NA']
        && $request['special_reference'] === 'payment-1042'
        && $request['notification_url'] === 'https://shop.example/webhooks/paymob'
        && $request['expiration'] === 1800);
});

it('turns a signed transaction callback into a payment with your reference', function () {
    $event = EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback(paymobTransaction()));

    expect($event)
        ->status->toBe(PaymentStatus::Succeeded)
        ->reference->toBe('payment-1042')
        ->gatewayReference->toBe('217503754')
        ->transactionId->toBe('192036465')
        ->id->toBe('paymob-192036465-succeeded')
        ->and($event->money)->toEqual(new Money(15050, 'EGP'));
});

it('maps declined, pending, refunded and voided transactions', function (array $changes, PaymentStatus $expected) {
    expect(EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback(paymobTransaction($changes)))->status)->toBe($expected);
})->with([
    'declined' => [['success' => false], PaymentStatus::Failed],
    'pending (wallet, kiosk)' => [['success' => false, 'pending' => true], PaymentStatus::Pending],
    'refunded (success stays true)' => [['is_refunded' => true], PaymentStatus::Refunded],
    'voided' => [['is_voided' => true], PaymentStatus::Voided],
]);

it('rejects a callback whose hmac does not match, or a changed amount', function () {
    $obj = paymobTransaction();
    $hmac = PaymobSignature::sign($obj, 'hmac-secret');

    expect(fn () => EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback([...$obj, 'amount_cents' => 1], $hmac)))->toThrow(InvalidSignatureException::class)
        ->and(fn () => EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback($obj, '')))->toThrow(InvalidSignatureException::class);
});

it('ignores the saved-card TOKEN callback instead of trusting it', function () {
    expect(EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback(['token' => 'x'], 'none', 'TOKEN'))->status)->toBe(PaymentStatus::Ignored);
});

it('reads the transaction status with a token from the API key', function () {
    Http::fake([
        'accept.paymob.com/api/auth/tokens' => Http::response(['token' => 'bearer-1']),
        'accept.paymob.com/api/ecommerce/orders/transaction_inquiry' => Http::response(paymobTransaction(['refunded_amount_cents' => 5000, 'is_refunded' => true])),
    ]);

    $info = EgyptPayments::gateway('paymob')->status('payment-1042');

    expect($info)->status->toBe(PaymentStatus::Refunded)->transactionId->toBe('192036465')
        ->and($info->refunded->amount)->toBe(5000);
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), 'transaction_inquiry')
        && $request->header('Authorization') === ['Bearer bearer-1'] && $request['merchant_order_id'] === 'payment-1042');
});

it('needs the API key for status()', function () {
    config(['egypt-payments.gateways.paymob.api_key' => null]);

    expect(fn () => EgyptPayments::gateway('paymob')->status('p-1'))->toThrow(InvalidConfigurationException::class, 'PAYMOB_API_KEY');
});

it('refunds a transaction in cents', function () {
    Http::fake(['accept.paymob.com/api/acceptance/void_refund/refund' => Http::response(['id' => 192036999, 'is_refund' => true])]);

    expect(EgyptPayments::gateway('paymob')->refund(new RefundRequest('217503754', '192036465', new Money(5000)))->id)->toBe('192036999');
    Http::assertSent(fn (HttpRequest $request) => $request['transaction_id'] === 192036465 && $request['amount_cents'] === 5000);
});

it('reports what Paymob answered when it refuses', function () {
    Http::fake(['*' => Http::response(['detail' => 'Integration ID/Name does not exist in our system'], 404)]);

    expect(fn () => EgyptPayments::gateway('paymob')->createCheckout(new CheckoutRequest('p-1', new Money(100), new Customer('A'))))
        ->toThrow(GatewayException::class, 'paymob: Integration ID/Name does not exist in our system');
});

it('says the reference is not signed: changing it keeps the hmac valid, so match by gatewayReference', function () {
    $obj = paymobTransaction();
    $hmac = PaymobSignature::sign($obj, 'hmac-secret');
    $tampered = array_replace_recursive($obj, ['order' => ['merchant_order_id' => 'someone-elses-order']]);

    $event = EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback($tampered, $hmac));

    expect($event->reference)->toBe('someone-elses-order')
        ->and($event->isSigned('reference'))->toBeFalse()
        ->and($event->isSigned('gatewayReference'))->toBeTrue()
        ->and($event->gatewayReference)->toBe('217503754');
});

it('refuses a changed Paymob order id (gatewayReference is signed)', function () {
    $obj = paymobTransaction();
    $hmac = PaymobSignature::sign($obj, 'hmac-secret');

    expect(fn () => EgyptPayments::gateway('paymob')->parseWebhook(paymobCallback(array_replace_recursive($obj, ['order' => ['id' => 1]]), $hmac)))
        ->toThrow(InvalidSignatureException::class);
});
