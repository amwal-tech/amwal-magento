<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Order\Email\Sender\CreditmemoSender;
use Throwable;

/**
 * Mirrors a refund made on Amwal's side (portal or API) into Magento as an offline credit memo.
 *
 * Idempotent: it compares Amwal's refunded total with the credit memos the order already has and
 * only creates one for the difference. Refunds started from a Magento credit memo end up here too
 * (Amwal notifies us about them); they are skipped because the memo already exists. The lock is
 * shared with RefundCommand to close the window where Amwal's webhook arrives before that memo is
 * committed.
 */
class RefundSynchronizer
{
    private const LOCK_WAIT_SECONDS = 5;

    public function __construct(
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly CreditmemoFactory $creditmemoFactory,
        private readonly CreditmemoManagementInterface $creditmemoManagement,
        private readonly CreditmemoSender $creditmemoSender,
        private readonly LockManagerInterface $lockManager,
        private readonly PaymentResource $paymentResource,
        private readonly Log $log
    ) {
    }

    public static function lockName(int $orderId): string
    {
        return 'amwal_refund_order_' . $orderId;
    }

    /**
     * Amwal documents "partially refunded" (with a space); webhooks have used "partially_refunded".
     *
     * @param array<string, mixed> $transaction
     */
    private static function status(array $transaction): string
    {
        return str_replace([' ', '-'], '_', strtolower(trim((string)($transaction['status'] ?? ''))));
    }

    /**
     * Whether Amwal reports a (partial or full) refund for this transaction.
     *
     * @param array<string, mixed> $transaction
     */
    public static function isRefund(array $transaction): bool
    {
        return in_array(self::status($transaction), ['refunded', 'partially_refunded'], true)
            || (float)($transaction['refunded_amount'] ?? 0) > 0;
    }

    /**
     * @param array<string, mixed> $transaction Re-fetched from Amwal, never the webhook payload
     * @return bool false when another request holds the lock and the caller should retry later
     * @throws LocalizedException When the credit memo cannot be created (the caller retries)
     */
    public function sync(Payment $payment, array $transaction): bool
    {
        if ($payment->getOrderId() === null) {
            return true;
        }

        $fullRefund = self::status($transaction) === 'refunded';
        $refunded = round((float)($transaction['refunded_amount'] ?? 0), 2);
        if ($refunded <= 0 && $fullRefund) {
            $refunded = round($payment->getAmount(), 2);
        }

        if ($refunded <= 0) {
            return true;
        }

        $lock = self::lockName($payment->getOrderId());
        if (!$this->lockManager->lock($lock, self::LOCK_WAIT_SECONDS)) {
            return false;
        }

        try {
            // Reload inside the lock: another request may just have created the memo.
            $order = $this->orderRepository->get($payment->getOrderId());
            $this->apply($payment, $order, $refunded, $fullRefund);
        } finally {
            $this->lockManager->unlock($lock);
        }

        return true;
    }

    /**
     * @throws LocalizedException
     */
    private function apply(Payment $payment, Order $order, float $refunded, bool $fullRefund): void
    {
        $grandTotal = round((float)$order->getGrandTotal(), 2);
        $refunded = min($refunded, $grandTotal);
        $fullRefund = $fullRefund || $refunded >= $grandTotal;
        $already = $this->alreadyRefunded($order);

        if ($order->getState() === Order::STATE_CLOSED) {
            $this->markRefunded($payment, $fullRefund);

            return;
        }

        if (!in_array($order->getState(), [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true)) {
            $this->log->warning('Amwal refund ignored: the order is not refundable', [
                'order' => $order->getIncrementId(),
                'state' => $order->getState(),
            ]);

            return;
        }

        $toRefund = round($refunded - $already, 2);
        if ($toRefund <= 0) {
            $this->markRefunded($payment, $fullRefund && $already >= $grandTotal);

            return;
        }

        if (!$order->canCreditmemo()) {
            $note = (string)__('Amwal refunded %1 but no credit memo can be created automatically. Please review.', $toRefund);
            // A redelivered webhook must not repeat the same note.
            if (!$this->hasComment($order, $note)) {
                $order->addCommentToStatusHistory($note);
                $this->orderRepository->save($order);
            }

            return;
        }

        try {
            $this->createCreditmemo($order, $toRefund, round($grandTotal - $already, 2));
        } catch (Throwable $e) {
            $this->log->exception($e, 'Unable to create the credit memo for an Amwal refund', [
                'order' => $order->getIncrementId(),
                'amount' => $toRefund,
            ]);
            $order->addCommentToStatusHistory(
                (string)__('Amwal refunded %1 but the credit memo could not be created. It will be retried.', $toRefund)
            );
            $this->orderRepository->save($order);

            throw new LocalizedException(__('Unable to create the credit memo.'), $e instanceof \Exception ? $e : null);
        }

        $order = $this->orderRepository->get((int)$order->getId());
        $totalRefunded = $this->alreadyRefunded($order);

        if ($fullRefund && $totalRefunded >= $grandTotal) {
            $order->setState(Order::STATE_CLOSED);
            $order->setStatus(Order::STATE_CLOSED);
            $order->addCommentToStatusHistory((string)__('Order fully refunded on Amwal. Order closed.'));
        } else {
            $order->addCommentToStatusHistory(
                (string)__('Partial refund from Amwal. Total refunded: %1 of %2.', $totalRefunded, $grandTotal)
            );
        }
        $this->orderRepository->save($order);

        $this->markRefunded($payment, $fullRefund && $totalRefunded >= $grandTotal);
    }

    /**
     * @throws LocalizedException
     */
    private function createCreditmemo(Order $order, float $amount, float $remaining): void
    {
        $creditmemo = $this->creditmemoFactory->createByOrder($order);

        if ($amount < $remaining || $remaining < $order->getGrandTotal() - 0.005) {
            // Partial, or the rest after an earlier adjustment-only memo (a normal memo would be for the whole
            // order and Magento refuses it): refund exactly this amount through an adjustment, no items returned.
            foreach ($creditmemo->getAllItems() as $item) {
                $item->setQty(0);
            }
            $creditmemo->setShippingAmount(0);
            $creditmemo->setBaseShippingAmount(0);
            $creditmemo->setAdjustmentPositive($amount);
            $creditmemo->setAdjustmentNegative(0);
            $creditmemo->setSubtotal(0);
            $creditmemo->setBaseSubtotal(0);
            $creditmemo->setGrandTotal($amount);
            $creditmemo->setBaseGrandTotal($amount);
        }

        // Offline: the money is already refunded at Amwal, never call the gateway again.
        $creditmemo->setOfflineRequested(true);
        $creditmemo->addComment((string)__('Refund received from Amwal.'), false, true);

        $this->creditmemoManagement->refund($creditmemo, true);
        $this->sendEmail($creditmemo);
    }

    private function sendEmail(Creditmemo $creditmemo): void
    {
        try {
            $this->creditmemoSender->send($creditmemo);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Unable to send the credit memo email');
        }
    }

    private function hasComment(Order $order, string $note): bool
    {
        foreach ($order->getStatusHistoryCollection() as $history) {
            if ((string)$history->getComment() === $note) {
                return true;
            }
        }

        return false;
    }

    private function alreadyRefunded(Order $order): float
    {
        $total = 0.0;
        foreach ($order->getCreditmemosCollection() as $creditmemo) {
            $total += (float)$creditmemo->getGrandTotal();
        }

        return round($total, 2);
    }

    private function markRefunded(Payment $payment, bool $fully): void
    {
        if ($fully && $payment->getStatus() !== PaymentStatus::Refunded) {
            $payment->setStatus(PaymentStatus::Refunded);
            $this->paymentResource->save($payment);
        }
    }
}
