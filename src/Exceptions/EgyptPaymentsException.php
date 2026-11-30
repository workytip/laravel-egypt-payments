<?php

namespace Workytip\EgyptPayments\Exceptions;

use Throwable;

/**
 * Every exception this package throws implements this, so an application can catch them
 * all with one catch block.
 */
interface EgyptPaymentsException extends Throwable {}
