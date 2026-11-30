<?php

namespace Workytip\EgyptPayments\Gateways\Paymob;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\Data\Checkout;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Item;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\PaymentInfo;
use Workytip\EgyptPayments\Data\Refund;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Data\WebhookEvent;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidConfigurationException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

/**
 * Paymob (https://developers.paymob.com): the Intention API and Unified Checkout, signed
 * transaction callbacks, refunds and transaction inquiry.
 *
 * Keys from the Paymob dashboard:
 * - secret key (sk_test_... / sk_live_...): creates intentions and refunds ("Token" header);
 * - public key: goes in the checkout URL, safe to show;
 * - HMAC secret: verifies callbacks (PaymobSignature);
 * - API key (the same in test and live): only for status(), which needs a short-lived
 *   bearer token from POST /api/auth/tokens;
 * - integration ids: one per payment method (card, wallet...), test or live like the keys.
 *
 * Test or live is decided by the keys and integration ids, not the URL: both use
 * https://accept.paymob.com for Egypt.
 *
 * The flow: an "intention" is created (what to charge, for what, who pays); its
 * client_secret opens the Unified Checkout page; when the transaction is processed, Paymob
 * POSTs the result to notification_url.
 */
final class PaymobGateway implements Gateway
{
    /**
     * @param  list<int|string>  $integrationIds  payment methods offered on the checkout page
     */
    public function __construct(
        private readonly string $secretKey,
        private readonly string $publicKey,
        private readonly string $hmacSecret,
        private readonly array $integrationIds,
        private readonly ?string $apiKey = null,
        private readonly string $baseUrl = 'https://accept.paymob.com',
        private readonly int $timeout = 20,
    ) {}

    public function name(): string
    {
        return 'paymob';
    }

    /**
     * POST /v1/intention/ (trailing slash included, as in Paymob's collections).
     *
     * Paymob requires the amount to equal the sum of the items, and billing data with first
     * name, last name, email and phone: CheckoutRequest checks the first, and missing
     * billing values are sent as "NA".
     */
    public function createCheckout(CheckoutRequest $request): Checkout
    {
        $customer = $request->customer;
        $response = $this->send(fn () => $this->http()->withHeader('Authorization', "Token {$this->secretKey}")->post('/v1/intention/', array_filter([
            'amount' => $request->money->amount,
            'currency' => $request->money->currency,
            'payment_methods' => $this->integrationIds,
            'items' => array_map(fn (Item $item) => array_filter([
                'name' => Str::limit($item->name, 50, ''),
                'amount' => $item->amount,
                'quantity' => $item->quantity,
                'description' => $item->description,
            ], fn ($value) => $value !== null), $request->itemsOrSingleLine()),
            'billing_data' => [
                'first_name' => $customer->firstName !== '' ? $customer->firstName : 'NA',
                'last_name' => $customer->lastName !== '' ? $customer->lastName : 'NA',
                'email' => $customer->email ?? 'NA',
                'phone_number' => $customer->phone ?? 'NA',
            ],
            // Comes back in callbacks as obj.order.merchant_order_id
            'special_reference' => $request->reference,
            'notification_url' => $request->webhookUrl,
            'redirection_url' => $request->returnUrl,
            'expiration' => $request->expiresInMinutes * 60,
            'extras' => $request->metadata ?: null,
        ], fn ($value) => $value !== null)));

        $clientSecret = (string) ($response['client_secret'] ?? '');
        if ($clientSecret === '') {
            throw new GatewayException('paymob', 'The intention response has no client_secret.', response: $response);
        }

        return new Checkout(
            url: "{$this->baseUrl}/unifiedcheckout/?".http_build_query(['publicKey' => $this->publicKey, 'clientSecret' => $clientSecret]),
            // Paymob's order id: callbacks carry it as obj.order.id
            gatewayReference: (string) ($response['intention_order_id'] ?? $response['id'] ?? ''),
            expiresAt: CarbonImmutable::now()->addMinutes($request->expiresInMinutes),
            raw: $response,
        );
    }

    /**
     * Verifies the `hmac` query parameter (PaymobSignature) and translates the callback.
     *
     * Body: {"type": "TRANSACTION", "obj": {"id", "success", "pending", "amount_cents", "currency",
     *        "is_refunded", "is_voided", "order": {"id", "merchant_order_id"}, "data": {"message"}, ...}}
     *
     * Paymob may also POST a second callback, {"type": "TOKEN"}, when a card is saved: it is
     * returned as PaymentStatus::Ignored (it is not signed the same way, so it is not
     * verified; never act on it).
     */
    public function parseWebhook(Request $request): WebhookEvent
    {
        $body = $request->json()->all();
        $type = strtoupper((string) ($body['type'] ?? ''));
        $obj = $body['obj'] ?? null;

        if ($type !== 'TRANSACTION' || ! is_array($obj)) {
            return new WebhookEvent('paymob', 'paymob-'.strtolower($type ?: 'unknown').'-'.md5((string) $request->getContent()), PaymentStatus::Ignored,
                null, null, null, null, CarbonImmutable::now(), raw: $body);
        }

        if (! PaymobSignature::verify($obj, (string) $request->query('hmac'), $this->hmacSecret)) {
            throw InvalidSignatureException::for('paymob');
        }

        return new WebhookEvent(
            gateway: 'paymob',
            // Paymob sends no event id. The transaction id plus its state is unique per
            // notification: the same transaction notified again when refunded gets a new id
            id: 'paymob-'.($obj['id'] ?? '?').'-'.self::stateOf($obj),
            status: self::mapStatus($obj),
            reference: isset($obj['order']['merchant_order_id']) ? (string) $obj['order']['merchant_order_id'] : null,
            gatewayReference: isset($obj['order']['id']) ? (string) $obj['order']['id'] : null,
            transactionId: isset($obj['id']) ? (string) $obj['id'] : null,
            money: isset($obj['amount_cents']) ? new Money((int) $obj['amount_cents'], (string) ($obj['currency'] ?? 'EGP')) : null,
            occurredAt: isset($obj['created_at']) ? CarbonImmutable::parse((string) $obj['created_at']) : CarbonImmutable::now(),
            failureReason: self::mapStatus($obj) === PaymentStatus::Failed ? (string) Arr::get($obj, 'data.message', 'declined') : null,
            raw: $body,
            // The HMAC covers order.id (gatewayReference), not order.merchant_order_id (your
            // reference) nor data.message: match payments by gatewayReference
            unsigned: ['reference', 'failureReason'],
        );
    }

    /**
     * POST /api/ecommerce/orders/transaction_inquiry with {"merchant_order_id": reference}:
     * the order's most recent transaction. Needs the API key (a bearer token is fetched first).
     */
    public function status(string $reference): PaymentInfo
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw InvalidConfigurationException::missing('paymob', 'api_key', 'PAYMOB_API_KEY');
        }

        // The API key buys a bearer token valid for 60 minutes
        $token = (string) ($this->send(fn () => $this->http()->post('/api/auth/tokens', ['api_key' => $this->apiKey]))['token'] ?? '');
        $transaction = $this->send(fn () => $this->http()->withToken($token)->post('/api/ecommerce/orders/transaction_inquiry', ['merchant_order_id' => $reference]));

        return new PaymentInfo(
            status: self::mapStatus($transaction),
            reference: $reference,
            gatewayReference: isset($transaction['order']['id']) ? (string) $transaction['order']['id'] : null,
            transactionId: isset($transaction['id']) ? (string) $transaction['id'] : null,
            money: isset($transaction['amount_cents']) ? new Money((int) $transaction['amount_cents'], (string) ($transaction['currency'] ?? 'EGP')) : null,
            refunded: ! empty($transaction['refunded_amount_cents']) ? new Money((int) $transaction['refunded_amount_cents'], (string) ($transaction['currency'] ?? 'EGP')) : null,
            raw: $transaction,
        );
    }

    /**
     * POST /api/acceptance/void_refund/refund {"transaction_id", "amount_cents"}.
     *
     * Paymob has no idempotency key: calling this twice refunds twice. Record the refund on
     * your side before calling, and never retry blindly after a timeout (check status() first).
     */
    public function refund(RefundRequest $request): Refund
    {
        if ($request->transactionId === null) {
            throw new GatewayException('paymob', 'A refund needs the Paymob transaction id (transactionId from the webhook).');
        }

        $response = $this->send(fn () => $this->http()->withHeader('Authorization', "Token {$this->secretKey}")->post('/api/acceptance/void_refund/refund', [
            'transaction_id' => (int) $request->transactionId,
            'amount_cents' => $request->money->amount,
        ]));

        return new Refund(id: isset($response['id']) ? (string) $response['id'] : null, raw: $response);
    }

    /**
     * A transaction object (callback obj or inquiry result) → PaymentStatus. Order matters:
     * a refunded transaction still has success = true.
     *
     * @param  array<string, mixed>  $transaction
     */
    private static function mapStatus(array $transaction): PaymentStatus
    {
        return match (true) {
            (bool) ($transaction['is_voided'] ?? false) => PaymentStatus::Voided,
            (bool) ($transaction['is_refunded'] ?? false) => PaymentStatus::Refunded,
            (bool) ($transaction['pending'] ?? false) => PaymentStatus::Pending,
            (bool) ($transaction['success'] ?? false) => PaymentStatus::Succeeded,
            default => PaymentStatus::Failed,
        };
    }

    /**
     * @param  array<string, mixed>  $obj
     */
    private static function stateOf(array $obj): string
    {
        return self::mapStatus($obj)->value;
    }

    private function http(): PendingRequest
    {
        // Never follow a redirect: it could carry the secret key to another server
        return Http::baseUrl($this->baseUrl)->acceptJson()->asJson()->withoutRedirecting()->connectTimeout(10)->timeout($this->timeout);
    }

    /**
     * @param  callable(): Response  $request
     * @return array<string, mixed>
     */
    private function send(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw new GatewayException('paymob', 'Paymob could not be reached: '.$e->getMessage(), previous: $e);
        }

        $json = $response->json();
        if (! $response->successful()) {
            $message = is_array($json) ? (string) ($json['detail'] ?? $json['message'] ?? 'request refused') : 'request refused';
            throw new GatewayException('paymob', is_string($message) ? $message : json_encode($message), $response->status(), is_array($json) ? $json : null);
        }

        return is_array($json) ? $json : [];
    }
}
