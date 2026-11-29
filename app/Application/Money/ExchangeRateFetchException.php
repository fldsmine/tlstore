<?php

namespace App\Application\Money;

use RuntimeException;

/**
 * The live exchange-rate feed could not be used: it was unreachable, answered
 * with an error, or returned no usable rates. The console shows the message and
 * keeps manual editing available.
 */
final class ExchangeRateFetchException extends RuntimeException
{
}
