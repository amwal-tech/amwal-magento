<?php
declare(strict_types=1);

namespace Amwal\Payments\Logger;

use Magento\Framework\Logger\Handler\Base;

/**
 * Writes Amwal log records to var/log/amwal_payments.log.
 */
class Handler extends Base
{
    /**
     * @var string
     */
    protected $fileName = '/var/log/amwal_payments.log';
}
