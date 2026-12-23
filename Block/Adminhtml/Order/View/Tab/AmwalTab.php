<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\Order\View\Tab;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\OrderPlacer;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Block\Widget\Tab\TabInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Registry;
use Magento\Sales\Model\Order;

/**
 * "Amwal" tab on the admin order page: the live transaction from Amwal next to what Magento has
 * (payment record, webhook log), with a button to sync the order and one to resend the webhook.
 * Only shown for orders paid with one of our methods.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class AmwalTab extends Template implements TabInterface
{
    protected $_template = 'Amwal_Payments::order/view/tab/amwal_tab.phtml';

    /** @var array<string, mixed>|null */
    private ?array $transaction = null;
    private ?Payment $record = null;
    private bool $recordLoaded = false;
    private string $loadError = '';

    public function __construct(
        Context $context,
        private readonly Registry $registry,
        private readonly AmwalApiClient $client,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentResource $paymentResource,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly ResourceConnection $resource,
        private readonly Log $log,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getTabLabel()
    {
        return __('Amwal');
    }

    public function getTabTitle()
    {
        return __('Amwal Order Summary');
    }

    public function canShowTab()
    {
        $order = $this->getCurrentOrder();

        return $order !== null
            && in_array($order->getPayment()?->getMethod(), [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true);
    }

    public function isHidden()
    {
        return !$this->canShowTab();
    }

    public function getCurrentOrder(): ?Order
    {
        $order = $this->registry->registry('current_order');

        return $order instanceof Order ? $order : null;
    }

    /**
     * Our own record of this payment (status, attempts, note about a failed attempt).
     */
    public function getPaymentRecord(): ?Payment
    {
        if (!$this->recordLoaded) {
            $this->recordLoaded = true;
            $order = $this->getCurrentOrder();

            if ($order !== null && $order->getEntityId()) {
                $payment = $this->paymentFactory->create();
                $this->paymentResource->loadByOrderId($payment, (int)$order->getEntityId());
                $this->record = $payment->getId() ? $payment : null;
            }
        }

        return $this->record;
    }

    public function getTransactionId(): string
    {
        $order = $this->getCurrentOrder();
        $fromOrder = $order?->getPayment()?->getAdditionalInformation(OrderPlacer::INFO_TRANSACTION_ID);

        return (string)($fromOrder ?: $this->getPaymentRecord()?->getTransactionId());
    }

    public function getLoadError(): string
    {
        return $this->loadError;
    }

    /**
     * The transaction as Amwal reports it right now (fetched once per page view).
     *
     * @return array<string, mixed>
     */
    public function getDecodedAmwalData(): array
    {
        if ($this->transaction !== null) {
            return $this->transaction;
        }

        $this->transaction = [];
        $transactionId = $this->getTransactionId();
        $order = $this->getCurrentOrder();

        if ($transactionId === '' || $order === null) {
            $this->loadError = (string)__('This order has no Amwal transaction yet.');

            return $this->transaction;
        }

        try {
            $this->transaction = $this->client->getTransactionDetails(
                $transactionId,
                (int)$order->getStore()->getWebsiteId()
            );
        } catch (AmwalApiException $e) {
            $this->log->warning('Unable to load the Amwal transaction for the order tab', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
            ]);
            $this->loadError = (string)__('Amwal could not be reached. Please try again in a moment.');
        }

        return $this->transaction;
    }

    public function formatCurrency($amount): string
    {
        $order = $this->getCurrentOrder();

        return strip_tags((string)$this->priceCurrency->format(
            (float)$amount,
            true,
            PriceCurrencyInterface::DEFAULT_PRECISION,
            null,
            $order ? $order->getOrderCurrencyCode() : Config::CURRENCY
        ));
    }

    public function getStatusBadgeClass(?string $status): string
    {
        return match (strtolower((string)$status)) {
            'success', 'completed', 'paid', 'processing', 'complete' => 'amwal-badge--success',
            'fail', 'failed', 'expired', 'cancelled', 'canceled', 'closed', 'refunded', 'review' => 'amwal-badge--danger',
            'pending', 'pending_payment', 'partially refunded' => 'amwal-badge--warning',
            default => 'amwal-badge--default',
        };
    }

    public function getRecordBadgeClass(string $status): string
    {
        return match ($status) {
            'paid' => 'amwal-badge--success',
            'review', 'expired' => 'amwal-badge--danger',
            'pending', 'processing', 'refunded' => 'amwal-badge--warning',
            default => 'amwal-badge--default',
        };
    }

    public function getTypeBadgeClass(?string $type): string
    {
        if (!$type) {
            return 'amwal-type-pill--default';
        }

        return strtoupper($type) === 'SANDBOX' ? 'amwal-type-pill--sandbox' : 'amwal-type-pill--live';
    }

    public function hasInstallment(): bool
    {
        return ($this->getDecodedAmwalData()['installment_duration'] ?? null) !== null;
    }

    public function hasRefundInfo(): bool
    {
        $data = $this->getDecodedAmwalData();

        return (float)($data['refunded_amount'] ?? 0) > 0
            || !empty($data['is_refundable'])
            || !empty($data['refund_tracker']);
    }

    /**
     * The items of the order. Amwal only lists items for its own checkout; a payment link carries just
     * a total, so the order's own items (what the customer bought in Magento) are shown instead.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOrderItems(): array
    {
        $fromAmwal = (array)($this->getDecodedAmwalData()['order_details']['order_content'] ?? []);
        if ($fromAmwal !== []) {
            return $fromAmwal;
        }

        $items = [];
        foreach ($this->getCurrentOrder()?->getAllVisibleItems() ?? [] as $item) {
            $items[] = [
                'name' => (string)$item->getName(),
                'quantity' => (int)$item->getQtyOrdered(),
                'total' => (float)$item->getRowTotalInclTax(),
            ];
        }

        return $items;
    }

    /**
     * Shipping of the order. Amwal has no shipping field for payment links (we send the method code in
     * the link's metadata), so this comes from the Magento order unless Amwal reports its own.
     *
     * @return array{label?: string, price?: float}
     */
    public function getShippingDetails(): array
    {
        $fromAmwal = (array)($this->getDecodedAmwalData()['shipping_details'] ?? []);
        if ($fromAmwal !== []) {
            return $fromAmwal;
        }

        $order = $this->getCurrentOrder();
        if ($order === null || $order->getIsVirtual() || (string)$order->getShippingDescription() === '') {
            return [];
        }

        return [
            'label' => (string)$order->getShippingDescription(),
            'price' => (float)$order->getShippingInclTax(),
        ];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getOrderErrors(): array
    {
        $errors = $this->getDecodedAmwalData()['order_details']['error'] ?? [];

        return is_array($errors) ? $errors : [];
    }

    public function getMaskedCardDisplay(): string
    {
        $data = $this->getDecodedAmwalData();
        $number = (string)($data['number'] ?? '');
        $last4 = (string)($data['card_last_4_digits'] ?? '');
        $brand = (string)($data['paymentBrand'] ?? $data['card_payment_brand'] ?? '');

        if ($number === '' && $last4 === '') {
            return '';
        }

        $display = $number !== ''
            ? (string)preg_replace('/x+/i', ' •••• •••• ', $number)
            : '•••• •••• •••• ' . $last4;

        return $brand !== '' ? $display . ' — ' . strtoupper($brand) : $display;
    }

    /**
     * Unused arguments are kept for the parent's signature.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function formatDate($dateString = null, $format = \IntlDateFormatter::MEDIUM, $showTime = true, $timezone = null): string
    {
        if (!$dateString) {
            return (string)__('N/A');
        }

        try {
            return (new \DateTime((string)$dateString))->format('M d, Y \a\t h:i A');
        } catch (\Exception) {
            return (string)$dateString;
        }
    }

    /**
     * Shows "Update Order Status" when Amwal and Magento disagree: paid at Amwal but the order is not
     * processing, failed at Amwal but still pending, or refunded at Amwal but not closed in Magento.
     */
    public function shouldShowUpdateButton(): bool
    {
        $amwal = strtolower((string)($this->getDecodedAmwalData()['status'] ?? ''));
        $store = (string)$this->getCurrentOrder()?->getStatus();

        if ($amwal === '' || $store === '') {
            return false;
        }

        return match (true) {
            $amwal === 'success' => !in_array($store, ['processing', 'complete', 'closed'], true),
            in_array($amwal, ['fail', 'failed', 'expired', 'cancelled'], true) => in_array($store, ['pending', 'pending_payment'], true),
            $amwal === 'refunded' => $store !== 'closed' || $this->refundMismatch(),
            default => false,
        };
    }

    /**
     * Compares the refunded amount on Amwal's transaction (the live data) with what the Magento order has
     * refunded. Our own payment record is not consulted: it describes the payment link, not the money.
     */
    private function refundMismatch(): bool
    {
        return abs($this->amwalRefunded() - (float)$this->getCurrentOrder()?->getTotalRefunded()) > 0.005;
    }

    private function amwalRefunded(): float
    {
        $refunded = (float)($this->getDecodedAmwalData()['refunded_amount'] ?? 0);

        return $refunded > 0 ? $refunded : $this->getChargedAmount();
    }

    /**
     * Big number of the page header: what Amwal charged.
     */
    public function getChargedAmount(): float
    {
        $data = $this->getDecodedAmwalData();

        return (float)($data['total_amount'] ?? $data['amount'] ?? 0);
    }

    /**
     * "Pay in full" or "6-month installments (Al Rajhi Bank)".
     */
    public function getPaymentMethodLabel(): string
    {
        $data = $this->getDecodedAmwalData();

        if ($this->hasInstallment()) {
            $label = (string)__('%1-month installments', (int)$data['installment_duration']);
            $bank = trim((string)($data['bank_name'] ?? ''));

            return $bank !== '' ? $label . ' (' . $bank . ')' : $label;
        }

        $option = trim((string)($data['payment_option'] ?? ''));

        return $option !== '' ? (string)__($option) : (string)__('Card');
    }

    /**
     * Do Amwal and Magento agree? One line the merchant can act on.
     *
     * @return array{kind: string, title: string, detail: string}
     */
    public function getSyncState(): array
    {
        $amwal = strtolower((string)($this->getDecodedAmwalData()['status'] ?? ''));
        $store = (string)$this->getCurrentOrder()?->getStatus();
        $record = $this->getPaymentRecord()?->getStatus()->value;

        $detail = (string)__('Amwal: %1 · Magento order: %2', $amwal ?: 'n/a', $store ?: 'n/a');

        if ($this->shouldShowUpdateButton()) {
            $what = $amwal === 'refunded' && $store === 'closed'
                ? (string)__('Amwal refunded %1, but Magento shows %2 refunded.', $this->formatCurrency($this->amwalRefunded()), $this->formatCurrency((float)$this->getCurrentOrder()?->getTotalRefunded()))
                : $detail;

            return [
                'kind' => 'warn',
                'title' => (string)__('Amwal and Magento are out of sync'),
                'detail' => $what . ' · ' . __('Click "Update Order Status" to bring them together.'),
            ];
        }

        if ($record === 'review') {
            return [
                'kind' => 'error',
                'title' => (string)__('This payment needs manual review'),
                'detail' => (string)($this->getPaymentRecord()?->getMessage() ?: $detail),
            ];
        }

        return ['kind' => 'ok', 'title' => (string)__('Amwal and Magento agree'), 'detail' => $detail];
    }

    /**
     * Amounts side by side: what the order says (Magento) and how Amwal settled it.
     *
     * @return array{order: array<int, array{0: string, 1: float, 2?: string}>, settlement: array<int, array{0: string, 1: float, 2?: string}>, note: string}
     */
    public function getFinancials(): array
    {
        $data = $this->getDecodedAmwalData();
        $order = $this->getCurrentOrder();
        $orderRows = [];

        if ($order !== null) {
            $orderRows[] = [(string)__('Items'), (float)$order->getSubtotalInclTax()];
            if ((float)$order->getShippingInclTax() != 0.0) {
                $orderRows[] = [(string)__('Shipping'), (float)$order->getShippingInclTax()];
            }
            if ((float)$order->getDiscountAmount() != 0.0) {
                $orderRows[] = [(string)__('Discount'), (float)$order->getDiscountAmount(), 'discount'];
            }
            $orderRows[] = [(string)__('Order total'), (float)$order->getGrandTotal(), 'total'];
        }

        $settlement = [[(string)__('Charged by Amwal'), $this->getChargedAmount(), 'total']];
        foreach ([
            'amwal_fee' => ['Amwal fee', 'minus'],
            'amwal_tax_vat' => ['VAT on fee', 'minus'],
            'refunded_amount' => ['Refunded', 'minus'],
        ] as $key => [$label, $kind]) {
            if ((float)($data[$key] ?? 0) != 0.0) {
                $settlement[] = [(string)__($label), (float)$data[$key], $kind];
            }
        }
        if (isset($data['merchant_payout'])) {
            $settlement[] = [(string)__('Your payout'), (float)$data['merchant_payout'], 'total'];
        }

        $note = '';
        if ($order !== null && abs((float)$order->getGrandTotal() - $this->getChargedAmount()) > 0.005) {
            $note = (string)__('Amwal charged a different amount than the order total.');
        }

        return ['order' => $orderRows, 'settlement' => $settlement, 'note' => $note];
    }

    /**
     * What happened to this payment, newest first: the payment at Amwal, refunds, and the webhooks
     * (and admin actions) recorded for the order.
     *
     * @return array<int, array{time: string, title: string, detail: string, kind: string}>
     */
    public function getTimeline(): array
    {
        $data = $this->getDecodedAmwalData();
        $events = [];

        if (!empty($data['created_at'])) {
            $events[] = [
                'time' => (string)$data['created_at'],
                'title' => (string)__('Payment attempt at Amwal: %1', (string)($data['status'] ?? '')),
                'detail' => (string)($data['failure_reason'] ?? ''),
                'kind' => strtolower((string)($data['status'] ?? '')) === 'success' ? 'ok' : 'warn',
            ];
        }

        foreach ((array)($data['refund_tracker'] ?? []) as $refund) {
            if (is_array($refund)) {
                $events[] = [
                    'time' => (string)($refund['created_at'] ?? ''),
                    'title' => (string)__('Refund of %1: %2', $this->formatCurrency($refund['amount'] ?? 0), (string)($refund['status'] ?? '')),
                    'detail' => '',
                    'kind' => 'warn',
                ];
            }
        }

        $titles = [
            'order.success' => 'Webhook: payment succeeded',
            'order.failed' => 'Webhook: payment attempt failed',
            'order.updated' => 'Webhook: order updated (refund)',
            'order.created' => 'Webhook: order created',
            'payment_link.expired' => 'Webhook: payment link expired',
            'webhook.resend' => 'Webhook resent by an admin',
        ];
        foreach ($this->getWebhookLogs() as $log) {
            $type = (string)($log['event_type'] ?? '');
            $detail = (string)($log['message'] ?? '');
            if (empty($log['signature_verified']) && $type !== 'webhook.resend') {
                $detail = trim($detail . ' · ' . __('signature not verified'));
            }
            $events[] = [
                'time' => (string)($log['created_at'] ?? ''),
                'title' => (string)__($titles[$type] ?? ('Webhook: ' . $type)),
                'detail' => $detail,
                'kind' => !empty($log['success']) ? 'ok' : 'error',
            ];
        }

        $events = array_merge($events, $this->getOrderLifecycle());
        foreach ($events as &$event) {
            $event['time'] = $this->toUtc((string)$event['time']);
        }
        unset($event);
        // A refund that came without a time takes the time of the credit memo, when there is one.
        $memoTime = '';
        foreach ($events as $event) {
            if (str_starts_with($event['title'], 'Credit memo')) {
                $memoTime = $event['time'];
            }
        }
        foreach ($events as &$event) {
            if ($event['time'] === '' && $memoTime !== '' && str_starts_with($event['title'], 'Refund of')) {
                $event['time'] = $memoTime;
            }
        }
        unset($event);

        usort($events, static fn(array $a, array $b) => strcmp($b['time'], $a['time']));

        return array_slice($events, 0, 30);
    }

    /**
     * The shopper's path to this order, oldest first: the steps they went through in the pop-up (when the
     * visit was recorded), every payment link made for the cart, what Amwal reported, and what the store
     * did after (order, invoice, notes). Times are UTC "Y-m-d H:i:s" strings; see formatJourneyTime().
     *
     * @return array<int, array{time: string, title: string, detail: string, kind: string}>
     */
    public function getJourney(): array
    {
        $record = $this->getPaymentRecord();
        $order = $this->getCurrentOrder();
        $events = [];

        if ($record === null) {
            return [];
        }

        $db = $this->resource->getConnection();
        $quoteId = (int)$record->getData('quote_id');
        $visit = (string)$record->getData('visit_key');
        $labels = [
            'button_seen' => 'Saw the Amwal button',
            'form_opened' => 'Opened the Buy now form',
            'welcome_shown' => 'Saw the "Welcome back" sheet',
            'phone_verified' => 'Verified phone',
            'address_done' => 'Filled in the delivery details',
        ];
        $entryLabels = ['product' => 'Product page', 'cart' => 'Cart page', 'minicart' => 'Mini cart'];
        $add = function (string $time, string $title, string $detail = '', string $kind = 'step', string $key = '') use (&$events): void {
            $stamp = $this->toUtc($time);
            if ($stamp !== '') {
                $events[] = ['time' => $stamp, 'title' => $title, 'detail' => $detail, 'kind' => $kind, 'key' => $key];
            }
        };

        try {
            if (preg_match('/^[a-f0-9]{32}$/', $visit)) {
                // One visit can hold several attempts (form opened, closed, opened again). Show the attempt
                // that led to this payment: the last time the form opened before the payment link was made.
                $firstLink = (string)$db->fetchOne(
                    'SELECT MIN(created_at) FROM ' . $this->resource->getTableName('amwal_payment') . ' WHERE quote_id = ?',
                    [$quoteId]
                );
                $rows = $db->fetchAll(
                    'SELECT event, entry, created_at AS t FROM ' . $this->resource->getTableName('amwal_funnel_event')
                    . ' WHERE session_key = ? AND created_at <= ? ORDER BY created_at ASC, entity_id ASC',
                    [$visit, $firstLink !== '' ? $firstLink : '9999-12-31 00:00:00']
                );
                $start = '';
                foreach ($rows as $row) {
                    if ($row['event'] === 'form_opened') {
                        $start = (string)$row['t'];
                    }
                }
                $picked = [];
                foreach ($rows as $row) {
                    $event = (string)$row['event'];
                    $t = (string)$row['t'];
                    if (!isset($labels[$event])) {
                        continue;
                    }
                    if ($event === 'button_seen') {
                        // The last time the button came into view before that attempt began.
                        if ($start === '' || $t <= $start) {
                            $picked[$event] = $row;
                        }
                    } elseif ($event === 'form_opened') {
                        if ($t === $start) {
                            $picked[$event] = $row;
                        }
                    } elseif ($start === '' || $t >= $start) {
                        // Steps after the form opened: the first time within that attempt.
                        $picked[$event] ??= $row;
                    }
                }
                foreach ($picked as $event => $row) {
                    $add((string)$row['t'] . ' UTC', (string)__($labels[$event]), (string)__($entryLabels[$row['entry']] ?? ''), 'step', $event);
                }
            }

            $links = $db->fetchAll(
                'SELECT created_at, entry FROM ' . $this->resource->getTableName('amwal_payment')
                . ' WHERE quote_id = ? ORDER BY created_at ASC',
                [$quoteId]
            );
            foreach ($links as $i => $link) {
                $add(
                    (string)$link['created_at'] . ' UTC',
                    (string)($i === 0 ? __('Payment link created, opened Amwal payment') : __('Opened a new payment link')),
                    $i === 0 ? (string)__($entryLabels[(string)$link['entry']] ?? 'Checkout') : (string)__('Resumed unpaid cart'),
                    'step',
                    $i === 0 ? 'link' : ''
                );
            }

            if ($order !== null) {
                $add((string)$order->getCreatedAt() . ' UTC', (string)__('Paid, order #%1 created', $order->getIncrementId()), '', 'ok', 'paid');
            }
        } catch (\Exception $e) {
            $this->log->error('Unable to read the shopper journey: ' . $e->getMessage());
        }

        $data = $this->getDecodedAmwalData();
        $titles = [
            'modal.closed' => 'Closed the payment window',
            'order.created' => 'Amwal created the payment order',
            'order.success' => 'Amwal confirmed the payment (webhook)',
            'order.failed' => 'A payment attempt failed',
            'payment_link.expired' => 'Payment link expired',
            'webhook.resend' => 'Webhook resent by an admin',
        ];
        foreach ($this->getWebhookLogs() as $log) {
            $type = (string)($log['event_type'] ?? '');
            $add(
                (string)($log['created_at'] ?? '') . ' UTC',
                (string)__($titles[$type] ?? ('Webhook: ' . $type)),
                '',
                $type === 'order.failed' ? 'error' : 'step'
            );
        }

        usort($events, static fn(array $a, array $b) => strcmp($a['time'], $b['time']));

        return $events;
    }

    /**
     * What the store did with the order: placed, invoiced, shipped, credited, every status change.
     *
     * @return array<int, array{time: string, title: string, detail: string, kind: string}>
     */
    private function getOrderLifecycle(): array
    {
        $order = $this->getCurrentOrder();
        $events = [];

        if ($order === null) {
            return [];
        }

        $id = (int)$order->getEntityId();
        $db = $this->resource->getConnection();
        $add = static function (string $time, string $title, string $detail = '', string $kind = 'ok', string $key = '') use (&$events): void {
            $events[] = ['time' => $time . ' UTC', 'title' => $title, 'detail' => $detail, 'kind' => $kind, 'key' => $key];
        };

        try {
            $tables = [
                'sales_invoice' => ['Invoice #%1 created', 'ok', 'invoice'],
                'sales_shipment' => ['Shipment #%1 created', 'ok', 'shipment'],
                'sales_creditmemo' => ['Credit memo #%1 created', 'warn', 'refund'],
            ];
            foreach ($tables as $table => [$title, $kind, $key]) {
                foreach ($db->fetchAll(
                    'SELECT increment_id, created_at FROM ' . $this->resource->getTableName($table) . ' WHERE order_id = ?',
                    [$id]
                ) as $row) {
                    $add((string)$row['created_at'], (string)__($title, (string)$row['increment_id']), '', $kind, $key);
                }
            }
            $previous = '';
            foreach ($db->fetchAll(
                'SELECT comment, status, created_at FROM ' . $this->resource->getTableName('sales_order_status_history')
                . ' WHERE parent_id = ? ORDER BY created_at ASC, entity_id ASC LIMIT 20',
                [$id]
            ) as $row) {
                $note = mb_substr(trim(strip_tags((string)$row['comment'])), 0, 160);
                $status = (string)$row['status'];
                $changed = $status !== '' && $status !== $previous;
                $previous = $status !== '' ? $status : $previous;
                if ($note === '' && !($changed && $status !== 'pending')) {
                    continue;
                }
                $add(
                    (string)$row['created_at'],
                    $changed && $status !== 'pending' ? (string)__('Order status: %1', $status) : (string)__('Order note'),
                    $note,
                    'step'
                );
            }
        } catch (\Exception $e) {
            $this->log->error('Unable to read the order history: ' . $e->getMessage());
        }

        return $events;
    }

    /**
     * Everything in one list, oldest first: the shopper's steps, what Amwal reported, refunds, and what
     * the store did with the order.
     *
     * @return array<int, array{time: string, title: string, detail: string, kind: string, key?: string}>
     */
    public function getOrderTimeline(): array
    {
        $events = array_merge($this->getJourney(), $this->getRefundEvents(), $this->getOrderLifecycle());
        foreach ($events as &$event) {
            $event['time'] = $this->toUtc((string)$event['time']);
        }
        unset($event);
        $events = array_values(array_filter($events, static fn(array $e) => $e['time'] !== ''));
        usort($events, static fn(array $a, array $b) => strcmp($a['time'], $b['time']));

        return $events;
    }

    /**
     * Refunds Amwal reports; a refund without a time takes the time of the credit memo.
     *
     * @return array<int, array{time: string, title: string, detail: string, kind: string}>
     */
    private function getRefundEvents(): array
    {
        $out = [];
        $states = ['P' => 'Pending', 'R' => 'Refunded', 'S' => 'Succeeded', 'F' => 'Failed'];
        $memo = '';
        $order = $this->getCurrentOrder();

        if ($order !== null) {
            try {
                $memo = (string)$this->resource->getConnection()->fetchOne(
                    'SELECT MIN(created_at) FROM ' . $this->resource->getTableName('sales_creditmemo') . ' WHERE order_id = ?',
                    [(int)$order->getEntityId()]
                );
            } catch (\Exception) {
                $memo = '';
            }
            $memo = $memo !== '' ? $memo . ' UTC' : '';
        }
        foreach ((array)($this->getDecodedAmwalData()['refund_tracker'] ?? []) as $refund) {
            if (!is_array($refund)) {
                continue;
            }
            $state = (string)($refund['status'] ?? '');
            $out[] = [
                'time' => (string)($refund['created_at'] ?? '') ?: $memo,
                'title' => (string)__('Refund of %1', $this->formatCurrency($refund['amount'] ?? 0)),
                'detail' => (string)__($states[strtoupper($state)] ?? $state),
                'kind' => 'warn',
                'key' => 'refund',
            ];
        }

        return $out;
    }

    /**
     * This order's own payment funnel: each step the shopper reached (with its time) or not.
     *
     * @return array<int, array{label: string, time: string, gap: string, warn: bool}>
     */
    public function getFunnelSteps(): array
    {
        $times = [];
        foreach ($this->getOrderTimeline() as $event) {
            if (($event['key'] ?? '') !== '' && !isset($times[$event['key']])) {
                $times[$event['key']] = $event['time'];
            }
        }

        $steps = [];
        $prev = null;
        $list = [
            'button_seen' => 'Saw the button',
            'form_opened' => 'Opened the form',
            'address_done' => 'Filled address',
            'link' => 'Reached payment',
            'paid' => 'Paid',
            'invoice' => 'Invoiced',
        ];
        if (isset($times['refund'])) {
            $list['refund'] = 'Refunded';
        }
        foreach ($list as $key => $label) {
            $time = $times[$key] ?? '';
            $steps[] = [
                'label' => (string)__($label),
                'time' => $time,
                'gap' => $time !== '' && $prev !== null ? $this->journeyGap($prev, $time) : '',
                'warn' => $key === 'refund',
            ];
            $prev = $time !== '' ? $time : $prev;
        }

        return $steps;
    }

    /** Any date string (with its own offset, or "... UTC") as a UTC "Y-m-d H:i:s" string; empty when unreadable. */
    private function toUtc(string $time): string
    {
        try {
            return (new \DateTime($time))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            return '';
        }
    }

    /** A journey time (UTC) in the store's time zone, with seconds. */
    public function formatJourneyTime(string $utc): string
    {
        try {
            return $this->_localeDate->date(new \DateTime($utc . ' UTC'))->format('M d, Y \a\t h:i:s A');
        } catch (\Exception) {
            return $utc;
        }
    }

    /** Time since the step before it: "+55 sec", "+3 min". */
    public function journeyGap(string $from, string $to): string
    {
        $gap = strtotime($to . ' UTC') - strtotime($from . ' UTC');

        if ($gap <= 0) {
            return '';
        }

        return '+' . ($gap >= 120 ? floor($gap / 60) . ' ' . __('min') : $gap . ' ' . __('sec'));
    }

    public function getFormattedAddress(): string
    {
        $addr = (array)($this->getDecodedAmwalData()['address_details'] ?? []);

        if ($addr === []) {
            return (string)__('N/A');
        }

        $lines = [];
        $name = trim(($addr['first_name'] ?? '') . ' ' . ($addr['last_name'] ?? ''));
        if ($name !== '') {
            $lines[] = $name;
        }
        if (!empty($addr['street1'])) {
            $lines[] = $addr['street1'];
        }
        $cityLine = trim(($addr['city'] ?? '') . ', ' . ($addr['state'] ?? '') . ' ' . ($addr['postcode'] ?? ''));
        if ($cityLine !== '' && $cityLine !== ',') {
            $lines[] = $cityLine;
        }
        if (!empty($addr['country'])) {
            $lines[] = $addr['country'];
        }

        return implode("\n", $lines);
    }

    /**
     * Webhooks received for this order (by transaction and by Magento increment id), newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getWebhookLogs(): array
    {
        $order = $this->getCurrentOrder();
        $transactionId = $this->getTransactionId();
        $incrementId = (string)$order?->getIncrementId();

        if ($transactionId === '' && $incrementId === '') {
            return [];
        }

        $connection = $this->resource->getConnection();
        $conditions = [];
        if ($transactionId !== '') {
            $conditions[] = $connection->quoteInto('order_id = ?', $transactionId);
        }
        if ($incrementId !== '') {
            $conditions[] = $connection->quoteInto('magento_order_id = ?', $incrementId);
        }

        try {
            return $connection->fetchAll(
                $connection->select()
                    ->from($this->resource->getTableName('amwal_webhook_log'))
                    ->where(implode(' OR ', $conditions))
                    ->order('created_at DESC')
                    ->limit(50)
            );
        } catch (\Exception $e) {
            $this->log->error('Unable to read the Amwal webhook log: ' . $e->getMessage());

            return [];
        }
    }

    public function getResendWebhookUrl(): string
    {
        return $this->getUrl('amwal/order/resendWebhook');
    }

    public function getSyncUrl(): string
    {
        return $this->getUrl('amwal/order/sync');
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonDecode(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
