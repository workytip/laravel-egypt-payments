<?php

namespace Workytip\EgyptPayments\Contracts;

use Illuminate\Http\Request;
use Workytip\EgyptPayments\Data\Checkout;
use Workytip\EgyptPayments\Data\CheckoutRequest;
use Workytip\EgyptPayments\Data\PaymentInfo;
use Workytip\EgyptPayments\Data\Refund;
use Workytip\EgyptPayments\Data\RefundRequest;
use Workytip\EgyptPayments\Data\WebhookEvent;
use Workytip\EgyptPayments\Exceptions\GatewayException;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

/**
 * What every gateway can do. Your application talks only to this interface, so switching
 * from Paymob to Kashier (or offering both) changes configuration, not your checkout code.
 *
 * The flow of a payment:
 *
 *   1. createCheckout() → send the customer to Checkout::$url (the gateway's page; you never
 *      see the card).
 *   2. The gateway calls your webhook URL → parseWebhook() verifies it really comes from the
 *      gateway and translates it into a WebhookEvent.
 *   3. Optionally, status() asks the gateway directly, to double-check or catch up.
 *   4. refund() gives money back later.
 */
interface Gateway
{
    /** "paymob", "kashier", "fake": the name used in configuration and your webhook URL. */
    public function name(): string;

    /**
     * @throws GatewayException when the gateway refuses or cannot be reached
     */
    public function createCheckout(CheckoutRequest $request): Checkout;

    /**
     * Verifies the notification's signature and translates it.
     *
     * @throws InvalidSignatureException when it does not come from the gateway (answer 400/403 and ignore it)
     */
    public function parseWebhook(Request $request): WebhookEvent;

    /**
     * Asks the gateway for the current state of the payment with your reference.
     *
     * @throws GatewayException
     */
    public function status(string $reference): PaymentInfo;

    /**
     * @throws GatewayException
     */
    public function refund(RefundRequest $request): Refund;
}
