<?php

namespace Workytip\EgyptPayments\Gateways\Kashier;

/**
 * Kashier's webhook signature (https://developers.kashier.io/docs/webhooks).
 *
 * Kashier signs a webhook with HMAC-SHA256, keyed with your **Payment API key**, and sends
 * the hex result in the "x-kashier-signature" header. What it signs is not the raw body but
 * a string built from some fields of `data`:
 *
 *   1. take the field names listed in data.signatureKeys;
 *   2. sort them alphabetically;
 *   3. for each, write "name=value", URL-encoding the value only;
 *   4. join them with "&".
 *
 * The official example:
 *   amount=1&channel=online%20%7C%20e-commerce&currency=EGP&kashierOrderId=...&status=SUCCESS&...
 *
 * **The encoding is where integrations break.** Kashier builds this string in JavaScript
 * with strict RFC 3986 encoding, which also encodes ! ' ( ) *. PHP's rawurlencode() follows
 * RFC 3986 the same way; urlencode() does not (it writes a space as "+", not "%20"), and
 * JavaScript's encodeURIComponent() leaves ! ' ( ) * as they are. A masked card number
 * like "5123****2346" contains "*", so the wrong function passes on most payments and fails
 * on card payments. The tests pin these cases.
 */
final class KashierSignature
{
    /**
     * The string Kashier signs, from the webhook's `data` object.
     *
     * @param  array<string, mixed>  $data
     */
    public static function webhookString(array $data): string
    {
        $keys = array_values(array_filter((array) ($data['signatureKeys'] ?? []), 'is_string'));
        sort($keys, SORT_STRING);

        $pairs = [];
        foreach ($keys as $key) {
            // A field named in signatureKeys but absent from data is left out (like
            // `undefined` in JavaScript); a null one is written as the bare name
            if (! array_key_exists($key, $data)) {
                continue;
            }
            $pairs[] = self::pair($key, $data[$key]);
        }

        return implode('&', $pairs);
    }

    /**
     * HMAC-SHA256 of the string, as lowercase hex.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sign(array $data, string $apiKey): string
    {
        return hash_hmac('sha256', self::webhookString($data), $apiKey);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function verify(array $data, string $signature, string $apiKey): bool
    {
        // hash_equals: compares in constant time, so the time taken does not reveal how
        // many leading characters of a forged signature were right
        return $signature !== '' && hash_equals(self::sign($data, $apiKey), strtolower($signature));
    }

    private static function pair(string $key, mixed $value): string
    {
        return match (true) {
            $value === null => $key,
            is_bool($value) => $key.'='.($value ? 'true' : 'false'),
            // Arrays are written as the key repeated for each value (query-string's default)
            is_array($value) => implode('&', array_map(fn ($item) => self::pair($key, $item), $value)),
            default => $key.'='.rawurlencode((string) $value),
        };
    }
}
