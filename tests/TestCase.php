<?php

namespace Workytip\EgyptPayments\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Workytip\EgyptPayments\EgyptPaymentsServiceProvider;

/**
 * Orchestra Testbench boots a small Laravel application around the package, so the tests
 * use the real container, config, Http client and facades, as an application would.
 */
abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [EgyptPaymentsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('egypt-payments.gateways.paymob', [
            'secret_key' => 'sk_test_secret', 'public_key' => 'egy_pk_test_public', 'hmac_secret' => 'hmac-secret',
            'api_key' => 'api-key', 'integration_ids' => '4321, card', 'base_url' => 'https://accept.paymob.com',
        ]);
        $app['config']->set('egypt-payments.gateways.kashier', [
            'merchant_id' => 'MID-123-456', 'secret_key' => 'kashier-secret', 'api_key' => 'kashier-api-key', 'mode' => 'test',
        ]);
    }
}
