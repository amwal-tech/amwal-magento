<?php
declare(strict_types=1);

namespace Amwal\Payments\Cron;

use Magento\Framework\App\ResourceConnection;

/**
 * The webhook log explains why a payment did not complete, which matters for weeks, not for ever; it also
 * receives a row for every call to the public webhook address. Keep 90 days.
 */
class PurgeWebhookLog
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function execute(): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName('amwal_webhook_log'),
            'created_at < (UTC_TIMESTAMP() - INTERVAL 90 DAY)'
        );
    }
}
