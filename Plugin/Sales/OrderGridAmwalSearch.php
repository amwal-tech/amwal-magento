<?php
declare(strict_types=1);

namespace Amwal\Payments\Plugin\Sales;

use Magento\Framework\Api\Filter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\View\Element\UiComponent\DataProvider\FulltextFilter;

/**
 * Lets the admin Orders grid keyword box find an order by what Amwal calls it: the transaction id
 * (shown in Amwal's portal and webhooks), the payment link id, or the return reference. Magento's own
 * keyword search only knows its own columns, so such an id finds nothing.
 */
class OrderGridAmwalSearch
{
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * @param callable $proceed
     * @return void
     */
    public function aroundApply(FulltextFilter $subject, callable $proceed, AbstractDb $collection, Filter $filter)
    {
        $term = trim((string)$filter->getValue());

        if ($collection->getMainTable() === $this->resource->getTableName('sales_order_grid')
            && preg_match('/^[A-Za-z0-9_-]{8,100}$/', $term)
        ) {
            $db = $this->resource->getConnection();
            $orderIds = $db->fetchCol(
                $db->select()
                    ->from($this->resource->getTableName('amwal_payment'), ['order_id'])
                    ->where('order_id IS NOT NULL')
                    ->where('transaction_id = ? OR payment_link_id = ? OR reference = ?', $term)
            );

            if ($orderIds) {
                $collection->getSelect()->where('main_table.entity_id IN (?)', array_map('intval', $orderIds));

                return;
            }
        }

        $proceed($collection, $filter);
    }
}
