<?php

namespace Workytip\EgyptPayments;

use Illuminate\Support\Manager;
use InvalidArgumentException;
use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\Exceptions\InvalidConfigurationException;
use Workytip\EgyptPayments\Gateways\Fake\FakeGateway;
use Workytip\EgyptPayments\Gateways\Kashier\KashierGateway;
use Workytip\EgyptPayments\Gateways\Paymob\PaymobGateway;

/**
 * Picks a gateway by name, the way Laravel picks mail and cache drivers:
 *
 *   EgyptPayments::gateway('kashier')->createCheckout(...)
 *   EgyptPayments::gateway()            // the default (EGYPT_PAYMENTS_GATEWAY)
 *
 * Laravel's Manager calls create{Name}Driver() the first time a name is asked for, keeps
 * the object, and returns the same one afterwards. Adding a gateway is one method here and
 * one class implementing Gateway; extend() adds your own without changing the package.
 */
final class PaymentsManager extends Manager
{
    public function gateway(?string $name = null): Gateway
    {
        return $this->driver($name);
    }

    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('egypt-payments.default', 'fake');
    }

    /**
     * Gateways whose keys are configured, to show only usable payment options.
     *
     * @return list<string>
     */
    public function available(): array
    {
        return array_values(array_filter([
            $this->config->get('egypt-payments.gateways.paymob.secret_key') ? 'paymob' : null,
            $this->config->get('egypt-payments.gateways.kashier.secret_key') ? 'kashier' : null,
            $this->config->get('egypt-payments.gateways.fake.enabled') ? 'fake' : null,
        ]));
    }

    protected function createPaymobDriver(): Gateway
    {
        $config = $this->gatewayConfig('paymob', ['secret_key' => 'PAYMOB_SECRET_KEY', 'public_key' => 'PAYMOB_PUBLIC_KEY', 'hmac_secret' => 'PAYMOB_HMAC_SECRET', 'integration_ids' => 'PAYMOB_INTEGRATION_IDS']);

        return new PaymobGateway(
            secretKey: (string) $config['secret_key'],
            publicKey: (string) $config['public_key'],
            hmacSecret: (string) $config['hmac_secret'],
            // "1234,card" in .env → [1234, "card"]: Paymob accepts ids or method names
            integrationIds: array_map(fn (string $id) => ctype_digit($id) ? (int) $id : $id, array_values(array_filter(array_map('trim', explode(',', (string) $config['integration_ids']))))),
            apiKey: $config['api_key'] ?? null,
            baseUrl: rtrim((string) ($config['base_url'] ?? 'https://accept.paymob.com'), '/'),
            timeout: $this->timeout(),
        );
    }

    protected function createKashierDriver(): Gateway
    {
        $config = $this->gatewayConfig('kashier', ['merchant_id' => 'KASHIER_MERCHANT_ID', 'secret_key' => 'KASHIER_SECRET_KEY', 'api_key' => 'KASHIER_API_KEY']);

        return new KashierGateway(
            merchantId: (string) $config['merchant_id'],
            secretKey: (string) $config['secret_key'],
            apiKey: (string) $config['api_key'],
            live: ($config['mode'] ?? 'test') === 'live',
            allowedMethods: (string) ($config['allowed_methods'] ?? 'card,wallet'),
            language: (string) ($config['language'] ?? 'en'),
            timeout: $this->timeout(),
        );
    }

    /**
     * Refused unless enabled (it is by default outside production), so a fake gateway can
     * never "take" payments on a live site.
     */
    protected function createFakeDriver(): Gateway
    {
        $config = (array) $this->config->get('egypt-payments.gateways.fake', []);
        if (! ($config['enabled'] ?? false)) {
            throw new InvalidArgumentException('The fake payment gateway is disabled (EGYPT_PAYMENTS_FAKE_ENABLED).');
        }

        // An empty secret would let anyone sign a fake webhook
        $secret = (string) (($config['secret'] ?? null) ?: $this->config->get('app.key'));
        if ($secret === '') {
            throw InvalidConfigurationException::missing('fake', 'secret', 'EGYPT_PAYMENTS_FAKE_SECRET (or APP_KEY)');
        }

        return new FakeGateway(
            secret: $secret,
            cache: $this->container->make('cache')->store($config['cache_store'] ?? null),
            checkoutUrl: (string) ($config['checkout_url'] ?? 'http://localhost/fake-checkout'),
        );
    }

    /**
     * The gateway's config, refusing early with the name of the missing variable.
     *
     * @param  array<string, string>  $required  config key => .env variable
     * @return array<string, mixed>
     */
    private function gatewayConfig(string $gateway, array $required): array
    {
        $config = (array) $this->config->get("egypt-payments.gateways.{$gateway}", []);
        foreach ($required as $key => $env) {
            if (empty($config[$key])) {
                throw InvalidConfigurationException::missing($gateway, $key, $env);
            }
        }

        return $config;
    }

    private function timeout(): int
    {
        return (int) $this->config->get('egypt-payments.timeout', 20);
    }
}
