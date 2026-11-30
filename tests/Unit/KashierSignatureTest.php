<?php

use Workytip\EgyptPayments\Gateways\Kashier\KashierSignature;

/**
 * The webhook data of the example in Kashier's docs (https://developers.kashier.io/docs/webhooks),
 * with its signatureKeys in a different order than the docs' string, to prove the sorting.
 */
function kashierExampleData(): array
{
    return [
        'merchantOrderId' => '1653481557813',
        'kashierOrderId' => '9ad06b17-755b-4e21-9774-aff3e2726ac9',
        'orderReference' => 'TEST-ORD-38855',
        'transactionId' => 'TX-249893963',
        'status' => 'SUCCESS',
        'method' => 'card',
        'channel' => 'online | e-commerce',
        'amount' => 1,
        'currency' => 'EGP',
        'transactionResponseCode' => '00',
        'cardMask' => '5123 45** **** 2346',
        'signatureKeys' => ['transactionResponseCode', 'transactionId', 'status', 'orderReference', 'method', 'merchantOrderId', 'kashierOrderId', 'currency', 'channel', 'amount'],
    ];
}

it('builds exactly the string of the official example', function () {
    expect(KashierSignature::webhookString(kashierExampleData()))->toBe(
        'amount=1&channel=online%20%7C%20e-commerce&currency=EGP&kashierOrderId=9ad06b17-755b-4e21-9774-aff3e2726ac9'
        .'&merchantOrderId=1653481557813&method=card&orderReference=TEST-ORD-38855&status=SUCCESS'
        .'&transactionId=TX-249893963&transactionResponseCode=00'
    );
});

it('encodes values the strict RFC 3986 way, including the characters encodeURIComponent leaves alone', function () {
    $data = ['cardMask' => "5123 45** **** 2346 (test)!'", 'signatureKeys' => ['cardMask']];

    // * ( ) ! ' encoded; a space is %20, never "+"
    expect(KashierSignature::webhookString($data))->toBe('cardMask=5123%2045%2A%2A%20%2A%2A%2A%2A%202346%20%28test%29%21%27');
});

it('signs only the listed fields, writes null as a bare key and skips absent ones', function () {
    $data = ['amount' => 5, 'note' => null, 'unsigned' => 'x', 'signatureKeys' => ['note', 'amount', 'missing']];

    expect(KashierSignature::webhookString($data))->toBe('amount=5&note');
});

it('verifies with the Payment API key only, in constant time', function () {
    $data = kashierExampleData();
    $signature = hash_hmac('sha256', KashierSignature::webhookString($data), 'payment-api-key');

    expect(KashierSignature::verify($data, $signature, 'payment-api-key'))->toBeTrue()
        ->and(KashierSignature::verify($data, strtoupper($signature), 'payment-api-key'))->toBeTrue()
        ->and(KashierSignature::verify($data, $signature, 'another-key'))->toBeFalse()
        ->and(KashierSignature::verify([...$data, 'amount' => 1000], $signature, 'payment-api-key'))->toBeFalse()
        ->and(KashierSignature::verify($data, '', 'payment-api-key'))->toBeFalse();
});
