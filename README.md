# Laravel Egypt Payments

Accept payments in Egypt from Laravel: **Paymob** and **Kashier** hosted checkout, verified webhooks, refunds and status checks, behind one interface.

```php
$checkout = EgyptPayments::gateway('kashier')->createCheckout(new CheckoutRequest(
    reference: 'order-1042',
    money: new Money(15050),                 // EGP 150.50, in piastres
    customer: new Customer('Ahmed', 'Ali', 'ahmed@example.com', '01000000000'),
    returnUrl: route('payments.done'),
    webhookUrl: route('webhooks.payments', 'kashier'),
));

return redirect($checkout->url);
```

> **Status: pre-release.** Every gateway is covered by tests built from the official documentation. A version is tagged only after each gateway has also run against its real sandbox; until then, do not use it in production. See [Verification](#verification).

## Used in production code

The package was extracted from the payment layer of [Ticketat](https://github.com/workytip/Ticketat), an open-source event ticketing platform ([live](https://ticketat.elawady.site)), where it handles paid registrations. The decision is recorded in [ADR 0009](https://github.com/workytip/Ticketat/blob/main/docs/decisions/0009-payment-gateways-as-a-package.md).

## Why this package

- **Signatures checked exactly as the gateways compute them.** Kashier's webhook signature depends on strict RFC 3986 encoding: the wrong PHP function passes on most payments and fails on card payments (masked card numbers contain `*`). Tests pin the official examples and those edge cases.
- **One interface, one shape of data.** `createCheckout`, `parseWebhook`, `status`, `refund`, the same for every gateway; amounts are integers in minor units (`Money`), never floats.
- **Webhooks you can make idempotent.** Gateways send the same notification more than once; each `WebhookEvent` has a stable `id` to store with a unique index.
- **A fake gateway for your tests**, signed like the real ones, with no network.
- Laravel 12 and 13, PHP 8.2+. No gateway SDKs: only Laravel's HTTP client.

## Install

```bash
composer require workytip/laravel-egypt-payments
php artisan vendor:publish --tag=egypt-payments-config   # optional
```

`.env`:

```dotenv
EGYPT_PAYMENTS_GATEWAY=kashier

# Paymob: Settings → API Keys, Account Info, Payment Integrations
PAYMOB_SECRET_KEY=
PAYMOB_PUBLIC_KEY=
PAYMOB_HMAC_SECRET=
PAYMOB_API_KEY=                 # only for status()
PAYMOB_INTEGRATION_IDS=1234,5678

# Kashier: merchant id, secret key, Payment API key (also signs webhooks)
KASHIER_MERCHANT_ID=
KASHIER_SECRET_KEY=
KASHIER_API_KEY=
KASHIER_MODE=test               # test | live, with the keys of that mode
```

## Use

### 1. Open a checkout

```php
use Workytip\EgyptPayments\Data\{CheckoutRequest, Customer, Item, Money};
use Workytip\EgyptPayments\Facades\EgyptPayments;

$checkout = EgyptPayments::gateway('paymob')->createCheckout(new CheckoutRequest(
    reference: "payment-{$payment->id}",        // yours, unique per checkout
    money: new Money(30000, 'EGP'),
    customer: Customer::fromFullName($user->name, $user->email, $user->phone),
    items: [new Item('Guest ticket', 15000, quantity: 2)],   // must add up to the amount
    returnUrl: route('payments.done'),
    webhookUrl: route('webhooks.payments', 'paymob'),
    expiresInMinutes: 30,
));

$payment->update(['gateway_reference' => $checkout->gatewayReference]);

return redirect($checkout->url);
```

### 2. Receive the webhook

The return URL is not proof of payment: anyone can open it. The webhook is. Put the route in `routes/api.php` (gateways cannot send a CSRF token).

```php
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

Route::post('/webhooks/payments/{gateway}', function (Request $request, string $gateway) {
    try {
        $event = EgyptPayments::gateway($gateway)->parseWebhook($request);
    } catch (InvalidSignatureException) {
        abort(400);
    }

    // Gateways retry: a unique index on webhook_events.id makes the second copy a no-op
    if (! WebhookEvent::firstOrCreate(['id' => $event->id], ['payload' => $event->raw])->wasRecentlyCreated) {
        return response()->noContent();
    }

    // Find the payment by a signed value (see Security), and check the amount
    $payment = $event->isSigned('reference')
        ? Payment::where('reference', $event->reference)->first()
        : Payment::where('gateway_reference', $event->gatewayReference)->first();

    if ($event->status === PaymentStatus::Succeeded && $payment && $event->money?->equals($payment->money())) {
        $payment->markPaid($event->transactionId);
    }

    return response()->noContent();
});
```

| `PaymentStatus` | Meaning |
|---|---|
| `Succeeded` | The money was taken |
| `Pending` | Not finished (wallet or kiosk payment, or authorized but not captured) |
| `Failed` | Declined or expired; the customer can try again |
| `Refunded` / `Voided` | Money given back / cancelled before settlement |
| `Ignored` | Not a payment result (e.g. Paymob's saved-card callback) |

### 3. Ask the gateway directly

To double-check a webhook, or to catch up on one that never arrived:

```php
$info = EgyptPayments::gateway('kashier')->status("payment-{$payment->id}");
$info->status;      // PaymentStatus
$info->refunded;    // ?Money
```

### 4. Refund

```php
EgyptPayments::gateway('paymob')->refund(new RefundRequest(
    gatewayReference: $event->gatewayReference,   // Kashier needs this one
    transactionId: $event->transactionId,         // Paymob needs this one
    money: new Money(5000),
    reason: 'Cancelled by the customer',
    idempotencyKey: "refund-{$refund->id}",       // used by gateways that support it
));
```

Paymob has no idempotency key for refunds: calling twice refunds twice. Record the refund before calling, and check `status()` instead of retrying after a timeout.

### Testing your application

```php
config(['egypt-payments.default' => 'fake']);

$fake = EgyptPayments::gateway('fake');
// ... your code opens a checkout for "payment-1" ...
$webhook = $fake->webhook('payment-1');                     // a signed "succeeded" webhook
$this->call('POST', '/webhooks/payments/fake', server: $webhook->server->all(), content: $webhook->getContent())
    ->assertNoContent();
```

The fake gateway is refused when `APP_ENV=production` (unless `EGYPT_PAYMENTS_FAKE_ENABLED=true`). It keeps its payments in the cache, so it also works across requests in local development: point `EGYPT_PAYMENTS_FAKE_CHECKOUT_URL` at a page of your app (`{reference}` is replaced by the reference) whose "Pay" button calls `$fake->webhook($reference)` and hands the request to your webhook code.

### Your own gateway

```php
EgyptPayments::extend('fawry', fn ($app) => new MyFawryGateway(...));   // implements Contracts\Gateway
```

## Security

What the package does, and what your application must still do.

**The package:**
- Verifies every webhook signature exactly as the gateway computes it, in constant time (`hash_equals`), and throws `InvalidSignatureException` otherwise.
- Kashier says itself which fields it signed (`signatureKeys`): a notification that leaves out any field the package relies on (order, transaction, status, amount, currency) is refused, so a real notification cannot be re-pointed at another order.
- Lists in `WebhookEvent::$unsigned` the fields a gateway does not sign, so you never act on them by mistake.
- Never follows HTTP redirects with your keys, treats any non-2xx answer as an error, and has connect and request timeouts.
- Keeps the fake gateway off outside `local` and `testing`, and refuses to run it without a signing secret.

**Your application must:**
1. **Find the payment by a signed value.** Paymob signs its own order id (`$event->gatewayReference`, equal to `Checkout::$gatewayReference`), not your reference: store the checkout's `gatewayReference` and match Paymob webhooks by it. Use `$event->isSigned('reference')` to decide.
2. **Check the amount and currency** (`$event->money`) against what you asked for before marking a payment paid.
3. **Process each notification once:** store `$event->id` with a unique index (gateways retry, and a signed notification can be replayed).
4. **Never treat the return URL as proof of payment**, only the webhook or `status()`.
5. **Let your own state decide:** a payment that already succeeded cannot succeed again (Kashier does not sign the event type, so `$status` is partly unsigned).
6. **Keep the keys in `.env`**, never in code or logs. `Checkout::$raw` contains the session's client secret: do not log it.

Report vulnerabilities privately: see [SECURITY.md](SECURITY.md).

## Verification

| | Paymob | Kashier |
|---|---|---|
| Sources | [Intention API docs](https://developers.paymob.com/paymob-docs/developers/intention-apis/create-intention), [official Postman collections](https://github.com/PaymobAccept/API-Postman-Collections) | [developers.kashier.io](https://developers.kashier.io) (sessions, webhooks, refunds, orders) |
| Checkout, refund, status requests | From the official collections | From the official docs |
| Webhook signature | HMAC-SHA512 field list from Paymob's HMAC page, which was unreachable when written: **to confirm on the sandbox** | Official algorithm and example string, pinned by tests |
| Real sandbox run | Pending | Pending |

Fawry is planned once a staging account is available: its notification signature is not confirmed in the official docs.

## Tests

```bash
composer test     # Pest, with Laravel's HTTP client faked: no network
composer format   # Pint
```

## License

MIT
