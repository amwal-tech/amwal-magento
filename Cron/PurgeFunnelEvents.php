<?php
declare(strict_types=1);

namespace Amwal\Payments\Cron;

use Magento\Framework\App\ResourceConnection;

/**
 * Funnel events are only needed for recent reports: keep 90 days.
 */
class PurgeFunnelEvents
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function execute(): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName('amwal_funnel_event'),
            'created_at < (UTC_TIMESTAMP() - INTERVAL 90 DAY)'
        );
    }
}
