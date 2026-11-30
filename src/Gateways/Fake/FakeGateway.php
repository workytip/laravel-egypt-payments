<?php

namespace Workytip\EgyptPayments\Gateways\Fake;

use Carbon\CarbonImmutable;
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
 * proves your route rejects an unsigned request. Payments live in memory for the life of
 * the gateway object.
 */
final class FakeGateway implements Gateway
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    /** @var array<string, array{money: Money, status: PaymentStatus, refunded: int}> reference => payment */
    private array $payments = [];

    public function __construct(
        private readonly string $secret,
        private readonly string $checkoutUrl = 'http://localhost/fake-checkout',
    ) {}

    public function name(): string
    {
        return 'fake';
    }

    public function createCheckout(CheckoutRequest $request): Checkout
    {
        $this->payments[$request->reference] = ['money' => $request->money, 'status' => PaymentStatus::Pending, 'refunded' => 0];

        return new Checkout(
            url: $this->checkoutUrl.'?'.http_build_query(['reference' => $request->reference, 'amount' => $request->money->toMajor()]),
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
        $payment = $this->payments[$reference] ?? throw new GatewayException('fake', "No checkout with reference {$reference}.", 404);
        $this->payments[$reference]['status'] = $status;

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
        $payment = $this->payments[$reference] ?? throw new GatewayException('fake', "No checkout with reference {$reference}.", 404);

        return new PaymentInfo(
            status: $payment['status'],
            reference: $reference,
            gatewayReference: null,
            transactionId: 'txn_'.md5($reference),
            money: $payment['money'],
            refunded: $payment['refunded'] > 0 ? new Money($payment['refunded'], $payment['money']->currency) : null,
        );
    }

    public function refund(RefundRequest $request): Refund
    {
        $reference = collect($this->payments)->keys()->first(fn ($ref) => 'txn_'.md5($ref) === $request->transactionId)
            ?? throw new GatewayException('fake', 'Unknown transaction.', 404);
        $payment = $this->payments[$reference];
        if ($payment['status'] !== PaymentStatus::Succeeded && $payment['status'] !== PaymentStatus::Refunded) {
            throw new GatewayException('fake', 'Only a succeeded payment can be refunded.', 422);
        }
        if ($payment['money']->amount < $payment['refunded'] + $request->money->amount) {
            throw new GatewayException('fake', 'The refund is larger than what is left to refund.', 422);
        }

        $this->payments[$reference]['refunded'] += $request->money->amount;
        $this->payments[$reference]['status'] = PaymentStatus::Refunded;

        return new Refund(id: 'rf_'.Str::random(12));
    }

    private static function sign(string $body, string $secret): string
    {
        return hash_hmac('sha256', $body, $secret);
    }
}
