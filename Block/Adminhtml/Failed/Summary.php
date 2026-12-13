<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\Failed;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;

/**
 * Four numbers above the unpaid payments grid. A cart counts once however many links it had, and a
 * cart that was paid on a later link counts as recovered, not at risk.
 */
class Summary extends Template
{
    public function __construct(Context $context, private readonly ResourceConnection $resource, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * @return array{unpaid: int, recovered: int, at_risk: float, hot: int, hot_value: float, old: int, top: string}
     */
    public function getFigures(): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('amwal_payment');

        $row = $db->fetchRow(
            "SELECT COUNT(*) AS carts, COALESCE(SUM(rec), 0) AS recovered,
                    COALESCE(SUM(IF(rec = 0, amount, 0)), 0) AS at_risk,
                    COALESCE(SUM(IF(rec = 0 AND done = 0 AND last_at > (UTC_TIMESTAMP() - INTERVAL 24 HOUR), 1, 0)), 0) AS hot,
                    COALESCE(SUM(IF(rec = 0 AND done = 0 AND last_at > (UTC_TIMESTAMP() - INTERVAL 24 HOUR), amount, 0)), 0) AS hot_value
             FROM (
                SELECT p.quote_id, MAX(p.amount) AS amount, MAX(p.created_at) AS last_at, MAX(p.handled_at IS NOT NULL) AS done,
                       MAX(EXISTS (SELECT 1 FROM {$table} p2 WHERE p2.quote_id = p.quote_id AND p2.order_id IS NOT NULL)) AS rec
                FROM {$table} p
                WHERE p.order_id IS NULL AND p.status IN ('pending', 'expired', 'review')
                  AND p.created_at < (UTC_TIMESTAMP() - INTERVAL 20 MINUTE)
                  AND p.created_at > (UTC_TIMESTAMP() - INTERVAL 7 DAY)
                GROUP BY p.quote_id
             ) t"
        ) ?: [];

        $top = (string)$db->fetchOne(
            "SELECT message FROM {$table}
             WHERE order_id IS NULL AND message IS NOT NULL AND message <> ''
               AND created_at > (UTC_TIMESTAMP() - INTERVAL 7 DAY)
             GROUP BY message ORDER BY COUNT(*) DESC LIMIT 1"
        );

        return [
            'unpaid' => (int)($row['carts'] ?? 0),
            'recovered' => (int)($row['recovered'] ?? 0),
            'at_risk' => round((float)($row['at_risk'] ?? 0), 2),
            'hot' => (int)($row['hot'] ?? 0),
            'hot_value' => round((float)($row['hot_value'] ?? 0), 2),
            'old' => max(0, (int)($row['carts'] ?? 0) - (int)($row['recovered'] ?? 0) - (int)($row['hot'] ?? 0)),
            'top' => $top !== '' ? $top : (string)__('Not paid yet'),
        ];
    }
}
