<?php

namespace Workytip\EgyptPayments\Facades;

use Illuminate\Support\Facades\Facade;
use Workytip\EgyptPayments\Contracts\Gateway;
use Workytip\EgyptPayments\PaymentsManager;

/**
 * Static access to the PaymentsManager: EgyptPayments::gateway('paymob'). A facade only
 * forwards the call to the object in the container, so it can still be swapped in tests.
 *
 * @method static Gateway gateway(?string $name = null)
 * @method static list<string> available()
 * @method static PaymentsManager extend(string $driver, \Closure $callback)
 *
 * @see PaymentsManager
 */
final class EgyptPayments extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PaymentsManager::class;
    }
}
