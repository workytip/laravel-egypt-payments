<?php

namespace Workytip\EgyptPayments\Gateways\Fake;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
 * A pretend gateway for local development and **your application's tests**: no account,
 * no network, and the same interface as the real ones, so your checkout and webhook code
 * runs for real.
 *
 *   $fake = EgyptPayments::gateway('fake');
 *   $checkout = $fake->createCheckout($request);     // remembered as pending
 *   $webhook = $fake->webhook('payment-1042');       // a signed "succeeded" webhook Request
 *   $this->call('POST', '/webhooks/fake', [], [], [], $webhook->server->all(), $webhook->getContent());
 *
 * Webhooks are signed (HMAC-SHA256 of the body) and verified like real ones, so a test also
 * proves your route rejects an unsigned request.
 *
 * Payments are kept in Laravel's cache, not in this object: in local development each HTTP
 * request is a new PHP process, so "open checkout" and "the customer paid" happen in two
 * different processes and must share the state. In tests the cache is the array store, so
 * nothing leaks between tests.
 *
 * The checkout URL is `checkout_url` with the reference added as a query parameter, or put
 * where `{reference}` appears (e.g. "https://app.test/fake-checkout/{reference}").
 */
final class FakeGateway implements Gateway
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    /** How long a fake payment is remembered. */
    private const TTL_SECONDS = 86400;

    public function __construct(
        private readonly string $secret,
        private readonly Cache $cache,
        private readonly string $checkoutUrl = 'http://localhost/fake-checkout',
    ) {}

    public function name(): string
    {
        return 'fake';
    }

    public function createCheckout(CheckoutRequest $request): Checkout
    {
        $this->save($request->reference, ['money' => $request->money, 'status' => PaymentStatus::Pending, 'refunded' => 0]);

        $url = str_contains($this->checkoutUrl, '{reference}')
            ? str_replace('{reference}', rawurlencode($request->reference), $this->checkoutUrl)
            : $this->checkoutUrl.'?'.http_build_query(['reference' => $request->reference, 'amount' => $request->money->toMajor()]);

        return new Checkout(
            url: $url,
            gatewayReference: 'fake_'.Str::random(16),
            expiresAt: CarbonImmutable::now()->addMinutes($request->expiresInMinutes),
        );
    }

    /**
     * A signed webhook Request for this payment (the customer "paid" or "failed"), and the
     * payment's state updated to match.
     */
    public function webhook(string $reference, PaymentStatus $status = PaymentStatus::Succeeded, ?string $failureReason = null): Request
    {
        $payment = $this->find($reference);
        $this->save($reference, [...$payment, 'status' => $status]);

        $body = json_encode([
            'id' => 'evt_'.Str::random(16),
            'reference' => $reference,
            'status' => $status->value,
            'amount' => $payment['money']->amount,
            'currency' => $payment['money']->currency,
            'transaction_id' => 'txn_'.md5($reference),
            'reason' => $failureReason,
            'created_at' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        return Request::create('/', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.strtoupper(str_replace('-', '_', self::SIGNATURE_HEADER)) => self::sign($body, $this->secret),
        ], content: $body);
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $body = $request->getContent();
        if (! hash_equals(self::sign($body, $this->secret), (string) $request->header(self::SIGNATURE_HEADER))) {
            throw InvalidSignatureException::for('fake');
        }
        $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);

        return new WebhookEvent(
            gateway: 'fake',
            id: (string) $data['id'],
            status: PaymentStatus::from($data['status']),
            reference: $data['reference'],
            gatewayReference: null,
            transactionId: $data['transaction_id'],
            money: new Money((int) $data['amount'], $data['currency']),
            occurredAt: CarbonImmutable::parse($data['created_at']),
            failureReason: $data['reason'],
            raw: $data,
        );
    }

    public function status(string $reference): PaymentInfo
    {
        $payment = $this->find($reference);

        return new PaymentInfo(
            status: $payment['status'],
            reference: $reference,
            gatewayReference: null,
            transactionId: 'txn_'.md5($reference),
            money: $payment['money'],
            refunded: $payment['refunded'] > 0 ? new Money($payment['refunded'], $payment['money']->currency) : null,
        );
    }

    /**
     * The transaction id of a fake payment is "txn_" + md5(reference), so the reference is
     * found again from it (refunds only receive ids, like with real gateways).
     */
    public function refund(RefundRequest $request): Refund
    {
        $reference = $this->referenceOf((string) $request->transactionId);
        $payment = $this->find($reference);
        if ($payment['status'] !== PaymentStatus::Succeeded && $payment['status'] !== PaymentStatus::Refunded) {
            throw new GatewayException('fake', 'Only a succeeded payment can be refunded.', 422);
        }
        if ($payment['money']->amount < $payment['refunded'] + $request->money->amount) {
            throw new GatewayException('fake', 'The refund is larger than what is left to refund.', 422);
        }

        $this->save($reference, [...$payment, 'refunded' => $payment['refunded'] + $request->money->amount, 'status' => PaymentStatus::Refunded]);

        return new Refund(id: 'rf_'.Str::random(12));
    }

    /**
     * The payment, rebuilt from the plain values kept in the cache.
     *
     * @return array{money: Money, status: PaymentStatus, refunded: int}
     */
    private function find(string $reference): array
    {
        $stored = $this->cache->get(self::key($reference));
        if (! is_array($stored)) {
            throw new GatewayException('fake', "No checkout with reference {$reference}.", 404);
        }

        return [
            'money' => new Money((int) $stored['amount'], (string) $stored['currency']),
            'status' => PaymentStatus::from((string) $stored['status']),
            'refunded' => (int) $stored['refunded'],
        ];
    }

    /**
     * Only plain values go into the cache, never objects: Laravel 13 refuses to rebuild
     * objects read back from a cache store (cache.serializable_classes is false by default,
     * a protection against unserialize attacks), so a Money stored as an object would come
     * back broken from the file or database store.
     *
     * @param  array{money: Money, status: PaymentStatus, refunded: int}  $payment
     */
    private function save(string $reference, array $payment): void
    {
        $this->cache->put(self::key($reference), [
            'amount' => $payment['money']->amount,
            'currency' => $payment['money']->currency,
            'status' => $payment['status']->value,
            'refunded' => $payment['refunded'],
        ], self::TTL_SECONDS);
        // Index from transaction id to reference, for refunds
        $this->cache->put(self::key('txn_'.md5($reference)), $reference, self::TTL_SECONDS);
    }

    private function referenceOf(string $transactionId): string
    {
        $reference = $this->cache->get(self::key($transactionId));

        return is_string($reference) ? $reference : throw new GatewayException('fake', 'Unknown transaction.', 404);
    }

    private static function key(string $id): string
    {
        return 'egypt-payments:fake:'.$id;
    }

    private static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }
}
