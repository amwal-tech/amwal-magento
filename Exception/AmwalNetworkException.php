<?php
declare(strict_types=1);

namespace Amwal\Payments\Exception;

/**
 * Thrown when the Amwal API cannot be reached (timeout, DNS, connection refused).
 */
class AmwalNetworkException extends AmwalApiException
{
}
