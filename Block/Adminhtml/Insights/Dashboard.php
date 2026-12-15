<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\Insights;

use Amwal\Payments\Model\Config\Config;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\App\ResourceConnection;

/**
 * Numbers for the Amwal insights page. Everything comes from the payment records and the orders they
 * created; nothing leaves the store. A cart counts once however many links it needed.
 */
class Dashboard extends Template
{
    public function __construct(Context $context, private readonly ResourceConnection $resource, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function getDays(): int
    {
        $days = (int)$this->getRequest()->getParam('days', 30);

        return in_array($days, [7, 30, 90], true) ? $days : 30;
    }

    /**
     * @return array<string, mixed>
     */
    public function getFigures(): array
    {
        $db = $this->resource->getConnection();
        $pay = $this->resource->getTableName('amwal_payment');
        $order = $this->resource->getTableName('sales_order');
        $since = 'UTC_TIMESTAMP() - INTERVAL ' . $this->getDays() . ' DAY';

        // One row per cart: paid (it has an order) or not.
        $carts = $db->fetchRow(
            "SELECT COUNT(*) AS carts, COALESCE(SUM(paid), 0) AS paid
             FROM (SELECT quote_id, MAX(order_id IS NOT NULL) AS paid FROM {$pay}
                   WHERE created_at > ({$since})
                   GROUP BY quote_id
                   HAVING paid = 1 OR MIN(created_at) < (UTC_TIMESTAMP() - INTERVAL 20 MINUTE)) t"
        ) ?: [];

        $sales = $db->fetchRow(
            "SELECT COUNT(DISTINCT o.entity_id) AS orders, COALESCE(SUM(o.grand_total), 0) AS revenue,
                    COALESCE(SUM(o.total_refunded), 0) AS refunded
             FROM {$pay} p JOIN {$order} o ON o.entity_id = p.order_id
             WHERE p.created_at > ({$since})"
        ) ?: [];

        $daily = $db->fetchPairs(
            "SELECT DATE(o.created_at) AS d, COALESCE(SUM(o.grand_total), 0)
             FROM {$pay} p JOIN {$order} o ON o.entity_id = p.order_id
             WHERE o.created_at > ({$since}) GROUP BY DATE(o.created_at)"
        );

        $methods = $db->fetchPairs(
            "SELECT sp.method, COUNT(*) FROM {$pay} p
             JOIN {$this->resource->getTableName('sales_order_payment')} sp ON sp.parent_id = p.order_id
             WHERE p.created_at > ({$since}) GROUP BY sp.method"
        );

        $recent = $db->fetchAll(
            "SELECT o.entity_id, o.increment_id, o.created_at, o.grand_total, o.status, o.total_refunded, p.status AS pay_status,
                    COALESCE(NULLIF(p.entry, ''), 'checkout') AS entry,
                    TRIM(CONCAT_WS(' ', o.customer_firstname, o.customer_lastname)) AS customer,
                    JSON_UNQUOTE(JSON_EXTRACT(sp.additional_information, '$.amwal_confirmed_by')) AS confirmed_by
             FROM {$pay} p JOIN {$order} o ON o.entity_id = p.order_id
             LEFT JOIN {$this->resource->getTableName('sales_order_payment')} sp ON sp.parent_id = o.entity_id
             ORDER BY p.entity_id DESC LIMIT 8"
        );

        $reasons = $db->fetchAll(
            "SELECT message, COUNT(*) AS c, COALESCE(SUM(amount), 0) AS amount FROM {$pay}
             WHERE order_id IS NULL AND message IS NOT NULL AND message <> '' AND created_at > ({$since})
             GROUP BY message"
        );
        $atRisk = (float)$db->fetchOne(
            "SELECT COALESCE(SUM(a), 0) FROM (SELECT MAX(amount) AS a FROM {$pay}
             WHERE created_at > ({$since}) GROUP BY quote_id
             HAVING MAX(order_id IS NOT NULL) = 0 AND MIN(created_at) < (UTC_TIMESTAMP() - INTERVAL 20 MINUTE)) t"
        );
        $review = (int)$db->fetchOne(
            "SELECT COUNT(*) FROM {$pay} WHERE status = 'review' AND created_at > ({$since})"
        );

        // The period just before this one, for the "vs previous" arrows.
        $days = $this->getDays();
        $prev = $db->fetchRow(
            "SELECT COUNT(*) AS orders, COALESCE(SUM(o.grand_total), 0) AS revenue
             FROM {$pay} p JOIN {$order} o ON o.entity_id = p.order_id
             WHERE p.created_at > (UTC_TIMESTAMP() - INTERVAL " . (2 * $days) . " DAY)
               AND p.created_at <= (UTC_TIMESTAMP() - INTERVAL {$days} DAY)"
        ) ?: [];
        $links = (int)$db->fetchOne("SELECT COUNT(*) FROM {$pay} WHERE created_at > ({$since})");

        $entries = $db->fetchAll(
            "SELECT COALESCE(NULLIF(p.entry, ''), 'checkout') AS entry, COUNT(*) AS orders,
                    COALESCE(SUM(o.grand_total), 0) AS revenue
             FROM {$pay} p JOIN {$order} o ON o.entity_id = p.order_id
             WHERE p.created_at > ({$since}) GROUP BY COALESCE(NULLIF(p.entry, ''), 'checkout')"
        );
        $starts = $db->fetchPairs(
            "SELECT COALESCE(NULLIF(entry, ''), 'checkout') AS entry, COUNT(DISTINCT quote_id)
             FROM {$pay} WHERE created_at > ({$since}) AND created_at < (UTC_TIMESTAMP() - INTERVAL 20 MINUTE)
             GROUP BY COALESCE(NULLIF(entry, ''), 'checkout')"
        );

        $events = $db->fetchPairs(
            "SELECT event, COUNT(DISTINCT session_key) FROM {$this->resource->getTableName('amwal_funnel_event')}
             WHERE created_at > ({$since}) GROUP BY event"
        );
        $linked = (int)$db->fetchOne("SELECT COUNT(DISTINCT quote_id) FROM {$pay} WHERE created_at > ({$since})");

        $cartCount = (int)($carts['carts'] ?? 0);
        $paidCount = (int)($carts['paid'] ?? 0);
        $orders = (int)($sales['orders'] ?? 0);
        $revenue = (float)($sales['revenue'] ?? 0);

        return [
            'links' => $links,
            'funnel' => [
                'button_seen' => (int)($events['button_seen'] ?? 0),
                'form_opened' => (int)($events['form_opened'] ?? 0),
                'address_done' => (int)($events['address_done'] ?? 0),
                'link_created' => $linked,
                'paid' => $paidCount,
            ],
            'entries' => $this->entryRows($entries, $starts),
            'prev_orders' => (int)($prev['orders'] ?? 0),
            'prev_revenue' => round((float)($prev['revenue'] ?? 0), 2),
            'carts' => $cartCount,
            'paid' => $paidCount,
            'conversion' => $cartCount > 0 ? round($paidCount * 100 / $cartCount, 1) : 0.0,
            'orders' => $orders,
            'revenue' => round($revenue, 2),
            'average' => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
            'refunded' => round((float)($sales['refunded'] ?? 0), 2),
            'daily' => $this->fillDays($daily),
            'card' => (int)($methods[Config::METHOD_CODE] ?? 0),
            'installments' => (int)($methods[Config::METHOD_BANK_INSTALLMENTS] ?? 0),
            'recent' => $recent,
            'reasons' => $this->reasonRows($reasons),
            'at_risk' => round($atRisk, 2),
            'review' => $review,
            'updated' => gmdate('Y-m-d H:i') . ' UTC',
        ];
    }

    /**
     * @param array<string, string|float> $daily
     * @return array<string, float>
     */
    private function fillDays(array $daily): array
    {
        $out = [];
        for ($i = $this->getDays() - 1; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', strtotime("-{$i} day"));
            $out[$d] = round((float)($daily[$d] ?? 0), 2);
        }

        return $out;
    }

    /**
     * One row per place the button can sit, always all of them, so a place with no sales still shows.
     *
     * @param list<array<string, mixed>> $paid
     * @param array<string, string|int> $starts
     * @return list<array{key: string, label: string, started: int, orders: int, revenue: float}>
     */
    private function entryRows(array $paid, array $starts): array
    {
        $byKey = [];
        foreach ($paid as $row) {
            $byKey[(string)$row['entry']] = $row;
        }
        $rows = [];
        foreach ([
            'product' => 'Product page',
            'cart' => 'Cart page',
            'minicart' => 'Mini cart',
            'checkout' => 'Checkout',
        ] as $key => $label) {
            $rows[] = [
                'key' => $key,
                'label' => $label,
                'started' => (int)($starts[$key] ?? 0),
                'orders' => (int)($byKey[$key]['orders'] ?? 0),
                'revenue' => round((float)($byKey[$key]['revenue'] ?? 0), 2),
            ];
        }

        return $rows;
    }

    /**
     * Plain-language failure reasons, merged when several raw messages mean the same thing.
     *
     * @param list<array<string, mixed>> $raw
     * @return list<array{label: string, count: int, amount: float}>
     */
    private function reasonRows(array $raw): array
    {
        $map = [
            '/declin|insufficient|do not honou?r/i' => 'Card declined',
            '/3d|secure|authenticat|otp/i' => '3-D Secure not completed',
            '/expir|timeout|timed out/i' => 'Payment link expired',
            '/cancel|abandon|clos/i' => 'Shopper left before paying',
            '/fail/i' => 'Payment attempt failed',
        ];
        $out = [];
        foreach ($raw as $r) {
            $label = 'Other';
            foreach ($map as $pattern => $text) {
                if (preg_match($pattern, (string)$r['message'])) {
                    $label = $text;
                    break;
                }
            }
            $out[$label] ??= ['label' => $label, 'count' => 0, 'amount' => 0.0];
            $out[$label]['count'] += (int)$r['c'];
            $out[$label]['amount'] += (float)$r['amount'];
        }
        usort($out, static fn($a, $b) => $b['count'] <=> $a['count']);

        return array_slice(array_values($out), 0, 5);
    }

    /** Change against the previous period as a signed percentage, or null when there is nothing to compare. */
    public function delta(float $now, float $before): ?float
    {
        return $before > 0 ? round(($now - $before) * 100 / $before, 1) : null;
    }

    public function logoUrl(): string
    {
        return $this->getViewFileUrl('Amwal_Payments::images/amwal-logo.png');
    }

    /** A UTC database time in the store's time zone, for the tables. */
    public function localTime(string $utc): string
    {
        try {
            return $this->_localeDate->date(new \DateTime($utc . ' UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return $utc;
        }
    }

    public function money(float $n): string
    {
        return number_format($n, 2, '.', ',');
    }

    public function periodUrl(int $days): string
    {
        return $this->getUrl('amwal/insights', ['days' => $days]);
    }

    public function orderUrl(int $id): string
    {
        return $this->getUrl('sales/order/view', ['order_id' => $id]);
    }
}
