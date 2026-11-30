<?php

namespace Workytip\EgyptPayments\Gateways\Paymob;

use Illuminate\Support\Arr;

/**
 * Paymob's "HMAC Transaction Callback" signature.
 *
 * Paymob signs the transaction callback with HMAC-SHA512, keyed with your **HMAC secret**
 * (Dashboard → Settings → Account Info), and sends the hex result as the `hmac` query
 * parameter. What it signs is a string made by concatenating the values of these fields of
 * the callback's `obj`, in this exact order, with nothing between them. Booleans are
 * written "true" / "false", and nested fields are read with dots (order.id = obj.order.id).
 *
 * Status of this list: it is the list Paymob published in its "HMAC calculation" page, and
 * tests/Unit/PaymobSignatureTest.php pins the string the page shows for its own sample
 * transaction. The page was unreachable when this package was written, so it is also to be
 * confirmed against a real sandbox callback before a release. The order matters: a single
 * field out of place makes every signature fail.
 */
final class PaymobSignature
{
    /** @var list<string> */
    public const TRANSACTION_FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id',
        'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment',
        'is_voided', 'order.id', 'owner', 'pending', 'source_data.pan', 'source_data.sub_type',
        'source_data.type', 'success',
    ];

    /**
     * The string Paymob signs, from the callback's `obj`.
     *
     * @param  array<string, mixed>  $obj
     */
    public static function transactionString(array $obj): string
    {
        return implode('', array_map(function (string $field) use ($obj): string {
            $value = Arr::get($obj, $field);

            return match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => '',
                default => (string) $value,
            };
        }, self::TRANSACTION_FIELDS));
    }

    /**
     * @param  array<string, mixed>  $obj
     */
    public static function sign(array $obj, string $hmacSecret): string
    {
        return hash_hmac('sha512', self::transactionString($obj), $hmacSecret);
    }

    /**
     * @param  array<string, mixed>  $obj
     */
    public static function verify(array $obj, string $hmac, string $hmacSecret): bool
    {
        // Constant-time comparison, see KashierSignature::verify
        return $hmac !== '' && hash_equals(self::sign($obj, $hmacSecret), strtolower($hmac));
    }
}
