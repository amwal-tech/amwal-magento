<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Ui;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;

/**
 * Rows of the "unpaid payments" grid: no order yet, and old enough that the shopper is no longer on
 * Amwal's page (a link lives 15 minutes), with the customer's name and email from the quote.
 */
class FailedPaymentsSearchResult extends SearchResult
{
    private const GRACE_MINUTES = 20;
    private const WINDOW_DAYS = 30;

    /**
     * @inheritDoc
     */
    protected function _initSelect()
    {
        parent::_initSelect();

        $window = "p3.order_id IS NULL AND p3.status IN ('pending', 'expired', 'review')"
            . ' AND p3.created_at < (UTC_TIMESTAMP() - INTERVAL ' . self::GRACE_MINUTES . ' MINUTE)'
            . ' AND p3.created_at > (UTC_TIMESTAMP() - INTERVAL ' . self::WINDOW_DAYS . ' DAY)';
        // The same cart was paid on another link: the shopper came back. (getTable: the shop may use a table prefix.)
        $laterPaid = 'EXISTS (SELECT 1 FROM ' . $this->getTable('amwal_payment') . ' p2 WHERE p2.quote_id = main_table.quote_id AND p2.order_id IS NOT NULL)';
        $recent = 'main_table.created_at > (UTC_TIMESTAMP() - INTERVAL 24 HOUR)';
        $phone = "(SELECT qa.telephone FROM {$this->getTable('quote_address')} qa WHERE qa.quote_id = main_table.quote_id"
            . " AND qa.telephone IS NOT NULL AND qa.telephone <> '' LIMIT 1)";
        $this->getSelect()
            ->joinLeft(
                ['q' => $this->getTable('quote')],
                'main_table.quote_id = q.entity_id',
                [
                    'customer_email' => 'q.customer_email',
                    'later_paid' => new \Zend_Db_Expr('IF(' . $laterPaid . ', 1, 0)'),
                    'phone' => new \Zend_Db_Expr($phone),
                    'products' => new \Zend_Db_Expr(
                        "(SELECT GROUP_CONCAT(CONCAT(qi.name, IF(qi.qty > 1, CONCAT(' x', ROUND(qi.qty)), '')) SEPARATOR ', ')"
                        . " FROM {$this->getTable('quote_item')} qi WHERE qi.quote_id = main_table.quote_id AND qi.parent_item_id IS NULL)"
                    ),
                    'tries' => new \Zend_Db_Expr(
                        "(SELECT COUNT(*) FROM {$this->getTable('amwal_payment')} p4 WHERE p4.quote_id = main_table.quote_id)"
                    ),
                    'handled' => new \Zend_Db_Expr(
                        "IF(EXISTS (SELECT 1 FROM {$this->getTable('amwal_payment')} p5 WHERE p5.quote_id = main_table.quote_id AND p5.handled_at IS NOT NULL), 1, 0)"
                    ),
                    'recoverable' => new \Zend_Db_Expr("IF({$recent}, 1, 0)"),
                    'customer_name' => new \Zend_Db_Expr("TRIM(CONCAT_WS(' ', q.customer_firstname, q.customer_lastname))"),
                ]
            )
            ->where('main_table.order_id IS NULL')
            ->where('main_table.status IN (?)', ['pending', 'expired', 'review'])
            ->where('main_table.created_at < (UTC_TIMESTAMP() - INTERVAL ' . self::GRACE_MINUTES . ' MINUTE)')
            ->where('main_table.created_at > (UTC_TIMESTAMP() - INTERVAL ' . self::WINDOW_DAYS . ' DAY)')
            // One row per cart: its latest link.
            ->where("main_table.entity_id = (SELECT MAX(p3.entity_id) FROM {$this->getTable('amwal_payment')} p3 WHERE p3.quote_id = main_table.quote_id AND {$window})");
        $this->addFilterToMap('handled', new \Zend_Db_Expr("IF(EXISTS (SELECT 1 FROM {$this->getTable('amwal_payment')} p5 WHERE p5.quote_id = main_table.quote_id AND p5.handled_at IS NOT NULL), 1, 0)"));
        $this->addFilterToMap('recoverable', new \Zend_Db_Expr("IF({$recent}, 1, 0)"));
        $this->addFilterToMap('customer_email', 'q.customer_email');
        $this->addFilterToMap('phone', new \Zend_Db_Expr($phone));
        $this->addFilterToMap('entry', new \Zend_Db_Expr("COALESCE(NULLIF(main_table.entry, ''), 'checkout')"));
        $this->addFilterToMap('later_paid', new \Zend_Db_Expr('IF(' . $laterPaid . ', 1, 0)'));
        $this->addFilterToMap('entity_id', 'main_table.entity_id');
        $this->addFilterToMap('created_at', 'main_table.created_at');
        $this->addFilterToMap('status', 'main_table.status');
        $this->addFilterToMap('amount', 'main_table.amount');
        $this->addFilterToMap('message', 'main_table.message');
        $this->addFilterToMap('attempts', 'main_table.attempts');

        return $this;
    }

    /**
     * Readable values for the grid: amounts with two decimals, how long ago, and a short product list.
     *
     * @inheritDoc
     */
    protected function _afterLoad()
    {
        parent::_afterLoad();

        foreach ($this->getItems() as $item) {
            $item->setData('amount', number_format((float)$item->getData('amount'), 2, '.', ','));
            $item->setData('waiting', $this->ago((string)$item->getData('created_at')));
            $item->setData('entry', (string)($item->getData('entry') ?: 'checkout'));
            $item->setData('products', mb_strimwidth((string)$item->getData('products'), 0, 60, '…'));
        }

        return $this;
    }

    private function ago(string $utc): string
    {
        $seconds = max(0, time() - (int)strtotime($utc . ' UTC'));

        return match (true) {
            $seconds < 3600 => (string)__('%1 min', max(1, intdiv($seconds, 60))),
            $seconds < 86400 => (string)__('%1 h', intdiv($seconds, 3600)),
            default => (string)__('%1 d', intdiv($seconds, 86400)),
        };
    }
}
