<?php

use Workytip\EgyptPayments\Gateways\Paymob\PaymobSignature;

/**
 * The sample transaction of Paymob's "HMAC Transaction Callback" documentation, and the
 * string the documentation shows for it. One field out of order and every real callback
 * would be refused (or, worse, a wrong list could leave a field unsigned), so the package
 * pins the official example.
 */
function paymobDocumentationSample(): array
{
    return [
        'id' => 192036465, 'pending' => false, 'amount_cents' => 100000, 'success' => true,
        'is_auth' => false, 'is_capture' => false, 'is_standalone_payment' => true, 'is_voided' => false,
        'is_refunded' => false, 'is_3d_secure' => true, 'integration_id' => 4097558, 'has_parent_transaction' => false,
        'order' => ['id' => 217503754], 'created_at' => '2024-06-13T11:33:44.592345', 'currency' => 'EGP',
        'error_occured' => false, 'owner' => 302852,
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
    ];
}

it('concatenates the fields exactly like the official documentation sample', function () {
    expect(PaymobSignature::transactionString(paymobDocumentationSample()))
        ->toBe('1000002024-06-13T11:33:44.592345EGPfalsefalse1920364654097558truefalsefalsefalsetruefalse217503754302852false2346MasterCardcardtrue');
});

it('signs with HMAC-SHA512 and verifies in constant time', function () {
    $obj = paymobDocumentationSample();
    $hmac = hash_hmac('sha512', PaymobSignature::transactionString($obj), 'hmac-secret');

    expect(PaymobSignature::sign($obj, 'hmac-secret'))->toBe($hmac)
        ->and(PaymobSignature::verify($obj, strtoupper($hmac), 'hmac-secret'))->toBeTrue()
        ->and(PaymobSignature::verify($obj, $hmac, 'other-secret'))->toBeFalse()
        ->and(PaymobSignature::verify([...$obj, 'success' => false], $hmac, 'hmac-secret'))->toBeFalse()
        ->and(PaymobSignature::verify($obj, '', 'hmac-secret'))->toBeFalse();
});
