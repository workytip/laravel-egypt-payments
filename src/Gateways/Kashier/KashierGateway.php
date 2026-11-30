<?php

namespace Workytip\EgyptPayments\Gateways\Kashier;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\Data\Checkout;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\Money;
use Workytip\EgyptPayments\Data\PaymentInfo;
use Workytip\EgyptPayments\Data\Refund;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Data\WebhookEvent;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

/**
 * Kashier (https://developers.kashier.io): hosted checkout through Payment Sessions, signed
 * webhooks, refunds and order lookup.
 *
 * Three keys from the Kashier dashboard, each different in test and live mode:
 * - merchant id ("MID-..."): who you are;
 * - secret key: authenticates API calls (Authorization header);
 * - Payment API key: sent as the "api-key" header, and the key of the webhook signature.
 *
 * Amounts: Kashier wants major units as a string ("150.50"); this class converts from and
 * to Money (minor units) at the edge.
 *
 * Hosts: test-api.kashier.io / api.kashier.io for sessions and lookups, and
 * test-fep.kashier.io / fep.kashier.io for refunds.
 */
final class KashierGateway implements Gateway
{
    /** Webhook fields this class relies on: refused unless all are in data.signatureKeys. */
    public const SIGNED_FIELDS = ['merchantOrderId', 'kashierOrderId', 'transactionId', 'status', 'amount', 'currency'];

    public function __construct(
        private readonly string $merchantId,
        private readonly string $secretKey,
        private readonly string $apiKey,
        private readonly bool $live = false,
        private readonly string $allowedMethods = 'card,wallet',
        private readonly string $language = 'en',
        private readonly int $timeout = 20,
    ) {}

    public function name(): string
    {
        return 'kashier';
    }

    /**
     * Creates a Payment Session; the customer pays on Kashier's page at sessionUrl.
     * POST /v3/payment/sessions.
     */
    public function createCheckout(CheckoutRequest $request): Checkout
    {
        $expiresAt = CarbonImmutable::now()->addMinutes($request->expiresInMinutes);

        $body = array_filter([
            'merchantId' => $this->merchantId,
            // Your reference: Kashier calls it the order, and sends it back in webhooks
            'order' => $request->reference,
            'amount' => $request->money->toMajor(),
            'currency' => $request->money->currency,
            'paymentType' => 'credit',
            'type' => 'one-time',
            'expireAt' => $expiresAt->toIso8601ZuluString(),
            'maxFailureAttempts' => 3,
            'allowedMethods' => $this->allowedMethods,
            'display' => $this->language,
            'interactionSource' => 'ECOMMERCE',
            'enable3DS' => true,
            'merchantRedirect' => $request->returnUrl,
            'serverWebhook' => $request->webhookUrl,
            'description' => $request->description,
            // Kashier requires customer.reference (found with the sandbox: the session is refused
            // without it). It is your id for the customer; when the application gives no phone,
            // the email, then the order reference stand in, so a session never lacks it.
            'customer' => array_filter([
                'email' => $request->customer->email,
                'reference' => $request->customer->phone ?? $request->customer->email ?? $request->reference,
            ]),
            'metaData' => $request->metadata ?: null,
        ], fn ($value) => $value !== null && $value !== []);

        $response = $this->send(fn () => $this->api()->post('/v3/payment/sessions', $body));
        $url = (string) ($response['sessionUrl'] ?? '');
        if ($url === '') {
            throw new GatewayException('kashier', 'The session response has no sessionUrl.', response: $response);
        }

        return new Checkout(
            url: $url,
            // The session id: the last path segment of https://payments.kashier.io/session/{id}
            gatewayReference: (string) ($response['_id'] ?? $response['id'] ?? basename((string) parse_url($url, PHP_URL_PATH))),
            expiresAt: $expiresAt,
            raw: $response,
        );
    }

    /**
     * Verifies x-kashier-signature (see KashierSignature) and translates the event.
     *
     * Body: {"event": "pay" | "authorize" | "capture" | "refund" | "partial_refund" | "void" | ...,
     *        "data": {"status": "SUCCESS" | "FAILURE" | "PENDING", "merchantOrderId", "kashierOrderId",
     *                 "transactionId", "amount", "currency", "signatureKeys": [...], ...}}
     *
     * Answer it with 200 (or 409 when already processed): Kashier retries anything else.
     */
    public function parseWebhook(Request $request): WebhookEvent
    {
        $body = $request->json()->all();
        $data = $body['data'] ?? null;

        if (! is_array($data) || ! KashierSignature::verify($data, (string) $request->header('x-kashier-signature'), $this->apiKey)) {
            throw InvalidSignatureException::for('kashier');
        }

        // The notification says itself which fields are signed (data.signatureKeys). A valid
        // signature over a list that leaves out, say, merchantOrderId would let someone with
        // a real notification point it at another order. So every field this method relies
        // on must be in the list, or the notification is refused.
        $signed = (array) ($data['signatureKeys'] ?? []);
        foreach (self::SIGNED_FIELDS as $field) {
            if (! in_array($field, $signed, true)) {
                throw InvalidSignatureException::for('kashier');
            }
        }

        $event = strtolower((string) ($body['event'] ?? ''));
        $transactionId = isset($data['transactionId']) ? (string) $data['transactionId'] : null;

        return new WebhookEvent(
            gateway: 'kashier',
            // One notification per transaction and event type: a retry has the same id
            id: 'kashier-'.($transactionId ?? md5((string) $request->getContent())).'-'.$event,
            status: self::mapStatus($event, strtoupper((string) ($data['status'] ?? ''))),
            reference: isset($data['merchantOrderId']) ? (string) $data['merchantOrderId'] : null,
            gatewayReference: isset($data['kashierOrderId']) ? (string) $data['kashierOrderId'] : null,
            transactionId: $transactionId,
            money: isset($data['amount'], $data['currency']) ? Money::fromMajor($data['amount'], (string) $data['currency']) : null,
            occurredAt: CarbonImmutable::now(),
            failureReason: ($data['status'] ?? null) === 'FAILURE' ? self::responseMessage($data) : null,
            raw: $body,
            // "event" is outside the signed data, and the failure message may be too
            unsigned: array_values(array_filter(['status', in_array('transactionResponseMessage', $signed, true) ? null : 'failureReason'])),
        );
    }

    /**
     * GET /v3/payment/orders?search={reference}: the order as Kashier has it now.
     *
     * Note the docs: "reconcilation" = "OK" means reconciled, not paid. The order status
     * (CAPTURED, ...) and the refunded total are what say whether it was paid.
     */
    public function status(string $reference): PaymentInfo
    {
        $response = $this->send(fn () => $this->api()->get('/v3/payment/orders', ['search' => $reference, 'limit' => 1]));
        $order = $response['data'][0] ?? null;
        if (! is_array($order)) {
            throw new GatewayException('kashier', "No order with reference {$reference}.", 404, $response);
        }

        $currency = (string) ($order['order']['currency'] ?? 'EGP');
        $refunded = (float) ($order['totalRefundedAmount'] ?? 0);
        $status = match (strtoupper((string) ($order['status'] ?? ''))) {
            'CAPTURED', 'PAID', 'SUCCESS' => $refunded > 0 ? PaymentStatus::Refunded : PaymentStatus::Succeeded,
            'REFUNDED', 'PARTIALLY_REFUNDED' => PaymentStatus::Refunded,
            'VOIDED', 'VOID' => PaymentStatus::Voided,
            'FAILED', 'FAILURE', 'DECLINED', 'EXPIRED', 'CANCELLED' => PaymentStatus::Failed,
            default => PaymentStatus::Pending,
        };

        return new PaymentInfo(
            status: $status,
            reference: $reference,
            // The Kashier order id that refunds need, the same value webhooks call
            // kashierOrderId. In this list it is "orderId" (seen in a real sandbox response);
            // "_id" is only the database id of the record and refunds refuse it.
            gatewayReference: self::firstString($order, ['orderId', 'kashierOrderId']),
            transactionId: self::paymentTransactionId((array) ($order['transactions'] ?? [])),
            money: isset($order['order']['amount']) ? Money::fromMajor($order['order']['amount'], $currency) : null,
            refunded: $refunded > 0 ? Money::fromMajor($refunded, $currency) : null,
            raw: $order,
        );
    }

    /**
     * PUT https://(test-)fep.kashier.io/v3/orders/{kashierOrderId} with apiOperation REFUND.
     * Needs a secret key with the "Transactions: Write" permission.
     */
    public function refund(RefundRequest $request): Refund
    {
        if ($request->gatewayReference === null) {
            throw new GatewayException('kashier', 'A refund needs the Kashier order id (gatewayReference from the webhook).');
        }

        $response = $this->send(fn () => $this->http($this->live ? 'https://fep.kashier.io' : 'https://test-fep.kashier.io')
            ->put('/v3/orders/'.rawurlencode($request->gatewayReference), array_filter([
                'apiOperation' => 'REFUND',
                'reason' => $request->reason,
                'transaction' => array_filter([
                    'amount' => (float) $request->money->toMajor(),
                    'targetTransactionId' => $request->transactionId,
                ]),
            ])));

        return new Refund(
            id: isset($response['response']['transactionId']) ? (string) $response['response']['transactionId'] : null,
            raw: $response,
        );
    }

    /**
     * The first of these keys that holds a non-empty value, as a string.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys
     */
    private static function firstString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_scalar($data[$key] ?? null) && (string) $data[$key] !== '') {
                return (string) $data[$key];
            }
        }

        return null;
    }

    /**
     * The id of the transaction that took the money.
     *
     * An order holds every step as its own transaction, in order. A real sandbox order read:
     * 3dsecure_verify (TX-…301), pay (TX-…303), refund (TX-…304). The first one is only the
     * card check, so the successful pay (or capture) is looked for. An order listed without
     * operations falls back to its first transaction.
     *
     * @param  array<int, mixed>  $transactions
     */
    private static function paymentTransactionId(array $transactions): ?string
    {
        foreach ($transactions as $transaction) {
            if (is_array($transaction)
                && in_array($transaction['operation'] ?? null, ['pay', 'capture'], true)
                && ($transaction['status'] ?? 'SUCCESS') === 'SUCCESS'
                && isset($transaction['transactionId'])) {
                return (string) $transaction['transactionId'];
            }
        }

        $first = $transactions[0] ?? null;

        return is_array($first) && isset($first['transactionId']) && ! isset($first['operation'])
            ? (string) $first['transactionId']
            : null;
    }

    /**
     * Why the payment failed, as text.
     *
     * Kashier sends transactionResponseMessage as an object in two languages
     * ({"ar": "...", "en": "..."}, seen in real sandbox callbacks), not as a string. Casting
     * that array to a string would fail, so the English text is taken, then the Arabic,
     * then the response code.
     *
     * @param  array<string, mixed>  $data
     */
    private static function responseMessage(array $data): string
    {
        $message = $data['transactionResponseMessage'] ?? null;
        if (is_array($message)) {
            $message = $message['en'] ?? $message['ar'] ?? null;
        }

        return is_scalar($message) && (string) $message !== ''
            ? (string) $message
            : (string) ($data['transactionResponseCode'] ?? 'declined');
    }

    /**
     * Kashier's event and status → PaymentStatus.
     */
    private static function mapStatus(string $event, string $status): PaymentStatus
    {
        if ($status === 'PENDING') {
            return PaymentStatus::Pending;
        }

        return match ($event) {
            'pay', 'capture' => $status === 'SUCCESS' ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            // Authorized: the money is held, not taken (manual capture)
            'authorize' => $status === 'SUCCESS' ? PaymentStatus::Pending : PaymentStatus::Failed,
            'refund', 'partial_refund' => $status === 'SUCCESS' ? PaymentStatus::Refunded : PaymentStatus::Ignored,
            'void', 'reversal' => $status === 'SUCCESS' ? PaymentStatus::Voided : PaymentStatus::Ignored,
            'reject' => PaymentStatus::Failed,
            default => PaymentStatus::Ignored,
        };
    }

    private function api(): PendingRequest
    {
        return $this->http($this->live ? 'https://api.kashier.io' : 'https://test-api.kashier.io');
    }

    private function http(string $baseUrl): PendingRequest
    {
        return Http::baseUrl($baseUrl)
            ->withHeaders(['Authorization' => $this->secretKey, 'api-key' => $this->apiKey])
            ->acceptJson()
            ->asJson()
            // Never follow a redirect: it would carry the keys (the "api-key" header is not
            // removed on a cross-host redirect the way Authorization is) to another server
            ->withoutRedirecting()
            ->connectTimeout(10)
            ->timeout($this->timeout);
    }

    /**
     * Sends the request and returns the JSON body, or throws one GatewayException for every
     * kind of failure (network, 4xx, 5xx), with Kashier's answer attached.
     *
     * @param  callable(): Response  $request
     * @return array<string, mixed>
     */
    private function send(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw new GatewayException('kashier', 'Kashier could not be reached: '.$e->getMessage(), previous: $e);
        }

        $json = $response->json();
        if (! $response->successful()) {
            $message = is_array($json) ? (string) ($json['message'] ?? $json['error'] ?? 'request refused') : 'request refused';
            throw new GatewayException('kashier', $message, $response->status(), is_array($json) ? $json : null);
        }

        return is_array($json) ? $json : [];
    }
}
