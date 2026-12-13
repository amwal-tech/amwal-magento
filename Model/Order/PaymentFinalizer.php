<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Throwable;

/**
 * Single place where an Amwal payment turns into a paid Magento order.
 *
 * Used by both the customer return page and the webhook. It only trusts Amwal's API response
 * (never the request data) and is idempotent: the order is placed at most once per payment link.
 *
 * Failure policy:
 *  - business mismatches (amount, currency, cart changed) -> status "review" (needs a human);
 *  - unexpected exceptions -> the claim is released so the next return/webhook call resumes the
 *    work, until MAX_ATTEMPTS is reached, then "review".
 */
class PaymentFinalizer
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly AmwalApiClient $client,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentResource $paymentResource,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly OrderPlacer $orderPlacer,
        private readonly InvoiceCreator $invoiceCreator,
        private readonly QuoteFingerprint $fingerprint,
        private readonly RefundSynchronizer $refunds,
        private readonly Log $log
    ) {
    }

    /**
     * Find our payment row from untrusted hints (reference token or payment link id). The result
     * is only used to pick the website credentials and is re-checked against Amwal's response.
     */
    public function locate(?string $reference, ?string $paymentLinkId): ?Payment
    {
        $payment = $this->paymentFactory->create();

        if ($reference !== null && $reference !== '') {
            $this->paymentResource->loadByReference($payment, $reference);
        } elseif ($paymentLinkId !== null && $paymentLinkId !== '') {
            $this->paymentResource->loadByPaymentLinkId($payment, $paymentLinkId);
        }

        if (!$payment->getId()) {
            $this->log->warning('No Amwal payment found', ['payment_link_id' => $paymentLinkId]);

            return null;
        }

        return $payment;
    }

    /**
     * @param string $transactionId Amwal transaction id (from the callback or the webhook)
     * @param string|null $reference Our reference token from the callback URL (return page)
     * @param string|null $paymentLinkId Payment link id (webhook)
     * @param string|null $source callback|webhook|admin|resume: noted on the order when this call places it
     * @throws AmwalApiException When Amwal cannot be reached or rejects the request
     */
    public function finalize(
        string $transactionId,
        ?string $reference = null,
        ?string $paymentLinkId = null,
        ?string $source = null
    ): FinalizeResult {
        // Who is asking: the customer's return page (it brings our reference) or the webhook, unless told.
        $source ??= $reference !== null ? 'callback' : 'webhook';
        $payment = $this->locate($reference, $paymentLinkId);

        if ($payment === null) {
            return FinalizeResult::failed('Unknown payment.');
        }

        $transaction = $this->client->getTransactionDetails(
            $transactionId,
            $payment->getWebsiteId(),
            $payment->getPaymentLinkId()
        );

        if ((string)($transaction['payment_link_id'] ?? '') !== $payment->getPaymentLinkId()) {
            $this->log->error('Amwal transaction does not belong to this payment link', [
                'payment_link_id' => $payment->getPaymentLinkId(),
                'transaction_id' => $transactionId,
            ]);

            return FinalizeResult::failed('Unknown payment.');
        }

        $status = strtolower((string)($transaction['status'] ?? ''));

        if (in_array($payment->getStatus(), [PaymentStatus::Paid, PaymentStatus::Refunded], true)) {
            // A refund counts only for the transaction that paid the order: refunding the extra (duplicate)
            // transaction of a link is what the merchant is told to do, and must not touch the order.
            $paidWith = $payment->getTransactionId();
            $isOwnTransaction = $paidWith === null || $paidWith === $transactionId;

            return $isOwnTransaction && RefundSynchronizer::isRefund($transaction)
                ? $this->syncRefund($payment, $transaction)
                : $this->alreadyPaid($payment, $transactionId, $status);
        }

        if ($payment->getStatus() === PaymentStatus::Review) {
            return FinalizeResult::review((string)$payment->getMessage());
        }

        if ($status === 'pending') {
            return FinalizeResult::pending('The payment is still being processed.');
        }

        // Refunded in part at Amwal before any order exists: the customer paid less than the order needs and
        // the merchant holds the rest, so a person decides. (A full refund below is just a closed attempt.)
        if ($payment->getOrderId() === null && $status !== 'refunded' && RefundSynchronizer::isRefund($transaction)) {
            return $this->review($payment, 'The payment was partly refunded on Amwal before an order was created.');
        }

        if ($status !== 'success') {
            // A failed attempt does not close the link: the customer can retry on the same link.
            $this->recordFailure($payment, $transactionId, 'Attempt ' . ($status ?: 'failed'), $transaction);

            return FinalizeResult::failed('The payment was not successful.');
        }

        // A successful transaction places the order. The bank's own installment step (installment_tracker)
        // is Amwal's concern and is not checked here.
        $mismatch = $this->findMismatch($payment, $transaction);
        if ($mismatch !== null) {
            return $this->review($payment, $mismatch);
        }

        if (!$this->paymentResource->claim((int)$payment->getId())) {
            $this->paymentResource->load($payment, $payment->getId());

            return $payment->getStatus() === PaymentStatus::Paid
                ? $this->alreadyPaid($payment, $transactionId, $status)
                : FinalizeResult::pending('The payment is being processed.');
        }

        // The claim bumped the attempts counter in the database.
        $this->paymentResource->load($payment, $payment->getId());

        try {
            return $this->complete($payment, $transaction, $transactionId, $source);
        } catch (Throwable $e) {
            return $this->handleUnexpected($payment, $transactionId, $e);
        }
    }

    /**
     * Closes the payment of a link that expired unpaid (webhook payment_link.expired). No Magento
     * order exists at that point (orders are only created after a successful payment), so the payment
     * record is what gets closed: it can no longer be paid by returning to the old link page.
     *
     * The event is never trusted: Amwal is asked for the link, and only an unpaid link that Amwal
     * itself reports as expired is closed. If a successful transaction shows up on the link (it was
     * paid just before it expired) that payment is finalized instead.
     *
     * @return string Outcome for the webhook log ("expired", "ignored: ...", or a finalize status)
     * @throws AmwalApiException When Amwal cannot be reached
     */
    public function expire(string $paymentLinkId): string
    {
        $payment = $this->locate(null, $paymentLinkId);
        if ($payment === null) {
            return 'ignored: unknown payment link';
        }

        if ($payment->getStatus() !== PaymentStatus::Pending) {
            return 'ignored: payment is ' . $payment->getStatus()->value;
        }

        $details = $this->client->getPaymentLinkDetails($paymentLinkId, $payment->getWebsiteId());
        $link = is_array($details['payment_link'] ?? null) ? $details['payment_link'] : [];

        if ((string)($link['id'] ?? '') !== $paymentLinkId) {
            $this->log->error('Amwal payment link details do not match', ['payment_link_id' => $paymentLinkId]);

            return 'ignored: link mismatch';
        }

        $transactionId = $this->paidTransactionId($details);
        if ($transactionId !== null) {
            return $this->finalize($transactionId, null, $paymentLinkId)->status->value;
        }

        $expired = strtolower((string)($link['status'] ?? '')) === 'expired' || ($link['is_expired'] ?? false) === true;
        if (!$expired) {
            return 'ignored: link not expired';
        }

        return $this->paymentResource->expire((int)$payment->getId())
            ? 'expired'
            : 'ignored: payment moved on';
    }

    /**
     * Whether the customer already paid this payment link on Amwal's side, and if so, finalizes it. Used before
     * a new link is made for the same cart ("Back to payment"), so a customer who has paid is never asked to pay
     * again just because the return page or the webhook has not been processed yet.
     *
     * @return FinalizeResult|null null when Amwal reports no successful transaction on the link
     * @throws AmwalApiException When Amwal cannot be reached
     */
    public function finalizeIfPaid(Payment $payment): ?FinalizeResult
    {
        $paymentLinkId = $payment->getPaymentLinkId();
        if ($paymentLinkId === '') {
            return null;
        }

        $details = $this->client->getPaymentLinkDetails($paymentLinkId, $payment->getWebsiteId());
        $link = is_array($details['payment_link'] ?? null) ? $details['payment_link'] : [];
        $transactionId = (string)($link['id'] ?? '') === $paymentLinkId ? $this->paidTransactionId($details) : null;

        return $transactionId === null ? null : $this->finalize($transactionId, null, $paymentLinkId, 'resume');
    }

    /**
     * @param array<string, mixed> $details Amwal's payment link details
     */
    private function paidTransactionId(array $details): ?string
    {
        foreach ((array)($details['transactions'] ?? []) as $transaction) {
            if (is_array($transaction)
                && in_array(strtolower((string)($transaction['status'] ?? '')), ['success', 'partially refunded', 'refunded'], true)
                && (string)($transaction['id'] ?? '') !== ''
            ) {
                return (string)$transaction['id'];
            }
        }

        return null;
    }

    /**
     * Notes why an attempt failed (Amwal's failure_reason) on the payment, for the merchant. The
     * payment itself stays open: the customer can try again on the same link.
     *
     * @param array<string, mixed> $transaction
     */
    private function recordFailure(Payment $payment, string $transactionId, string $summary, array $transaction): void
    {
        $reason = trim((string)($transaction['failure_reason'] ?? ''));
        $message = $reason === '' ? $summary : $summary . ': ' . $reason;

        $this->log->info('Amwal payment attempt failed', [
            'payment_link_id' => $payment->getPaymentLinkId(),
            'transaction_id' => $transactionId,
            'reason' => $message,
        ]);

        $this->paymentResource->recordMessage((int)$payment->getId(), $message);
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function findMismatch(Payment $payment, array $transaction): ?string
    {
        $paidAmount = $transaction['amount'] ?? $transaction['total_amount'] ?? null;
        if ($paidAmount === null || !$this->sameAmount($paidAmount, $payment->getAmount())) {
            return sprintf(
                'Paid amount %s differs from the requested amount %s.',
                (string)($paidAmount ?? 'n/a'),
                $payment->getAmount()
            );
        }

        // Amwal is SAR-only: the stored currency must be SAR and, when Amwal reports one, so must its.
        $currency = strtoupper((string)($transaction['currency'] ?? Config::CURRENCY));
        if ($currency !== Config::CURRENCY || strtoupper($payment->getCurrency()) !== Config::CURRENCY) {
            return sprintf('Currency %s / %s is not SAR.', $currency, $payment->getCurrency());
        }

        return null;
    }

    /**
     * @param array<string, mixed> $transaction
     * @throws LocalizedException
     */
    private function complete(Payment $payment, array $transaction, string $transactionId, string $source): FinalizeResult
    {
        if ($payment->getOrderId() !== null) {
            $order = $this->orderRepository->get($payment->getOrderId());
        } else {
            // One cart can have several payment links, and the shopper can also order it another way. An order
            // for the cart is only this payment's when this payment's link placed it (the crash-retry case).
            $existing = $this->ordersOfQuote($payment->getQuoteId());
            $order = $this->placedByThisLink($existing, $payment);

            if ($order === null && $existing !== []) {
                return $this->review(
                    $payment,
                    'The cart was already ordered by another payment or checkout. This payment needs a refund or a manual check.'
                );
            }
        }

        if ($order === null) {
            try {
                $quote = $this->cartRepository->get($payment->getQuoteId());
            } catch (NoSuchEntityException) {
                // Cleaned up since the link was made: retrying cannot bring it back.
                return $this->review($payment, 'The cart no longer exists (it may have been cleaned up).');
            }

            if (!$quote->getIsActive()) {
                return $this->review($payment, 'The cart is no longer active (it may already be ordered).');
            }

            if ($this->fingerprint->compute($quote) !== $payment->getQuoteHash()) {
                return $this->review($payment, 'The cart changed after the payment link was created.');
            }

            // Totals the order would get now. A difference is stopped here, before any order exists, so a
            // paid-but-mismatched payment is only an attempt for review and never a pending sales order.
            $quote->collectTotals();
            if (!$this->sameAmount((float)$quote->getGrandTotal(), $payment->getAmount())) {
                return $this->review($payment, 'The order total differs from the paid amount.');
            }

            $order = $this->orderPlacer->place(
                $quote,
                $transactionId,
                $payment->getPaymentLinkId(),
                isset($transaction['client_email']) ? (string)$transaction['client_email'] : null,
                $source
            );
        }

        // Saved right away so a retry resumes with invoicing instead of placing a second order.
        if ($payment->getOrderId() === null) {
            $payment->setOrderId((int)$order->getEntityId());
            $payment->setIncrementId((string)$order->getIncrementId());
            $payment->setTransactionId($transactionId);
            $this->paymentResource->save($payment);
        }

        if (!$this->sameAmount($order->getGrandTotal(), $payment->getAmount())) {
            $order->addCommentToStatusHistory(
                (string)__('Amwal payment %1 was received but the order total differs. Please review.', $transactionId)
            );
            $this->orderRepository->save($order);

            return $this->review($payment, 'The order total differs from the paid amount.', $order);
        }

        $this->invoiceCreator->create($order, $transactionId);

        $payment->setTransactionId($transactionId);
        $payment->setStatus(PaymentStatus::Paid);
        $payment->setMessage(null);
        $this->paymentResource->save($payment);

        $this->log->info('Amwal payment finalized', [
            'payment_link_id' => $payment->getPaymentLinkId(),
            'transaction_id' => $transactionId,
            'order' => $order->getIncrementId(),
        ]);

        return FinalizeResult::paid($order);
    }

    private function handleUnexpected(Payment $payment, string $transactionId, Throwable $e): FinalizeResult
    {
        $this->log->exception($e, 'Unable to finalize the Amwal payment', [
            'payment_link_id' => $payment->getPaymentLinkId(),
            'transaction_id' => $transactionId,
            'attempt' => $payment->getAttempts(),
        ]);

        if ($payment->getAttempts() < self::MAX_ATTEMPTS) {
            $this->paymentResource->release((int)$payment->getId());

            return FinalizeResult::pending('The payment is being processed.');
        }

        // Shown to admins only. A Magento message (out of stock, product disabled...) says what to fix.
        $reason = $e instanceof LocalizedException ? trim($e->getMessage()) : '';

        return $this->review(
            $payment,
            'Unexpected error after several attempts' . ($reason !== '' ? ': ' . $reason : '. See amwal_payments.log.')
        );
    }

    /**
     * @return OrderInterface[]
     */
    private function ordersOfQuote(int $quoteId): array
    {
        return array_values($this->orderRepository->getList(
            $this->searchCriteriaBuilder->addFilter('quote_id', $quoteId)->setPageSize(20)->create()
        )->getItems());
    }

    /**
     * @param OrderInterface[] $orders
     */
    private function placedByThisLink(array $orders, Payment $payment): ?OrderInterface
    {
        foreach ($orders as $candidate) {
            $orderPayment = $candidate->getPayment();
            if ($orderPayment === null) {
                continue;
            }

            $info = (array)$orderPayment->getAdditionalInformation();
            if (in_array($orderPayment->getMethod(), [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true)
                && (string)($info[OrderPlacer::INFO_PAYMENT_LINK_ID] ?? '') === $payment->getPaymentLinkId()
            ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function syncRefund(Payment $payment, array $transaction): FinalizeResult
    {
        try {
            if (!$this->refunds->sync($payment, $transaction)) {
                return FinalizeResult::pending('A refund is being processed.');
            }
        } catch (Throwable $e) {
            // Already logged and noted on the order by the synchronizer; ask Amwal to retry.
            return FinalizeResult::pending('The refund could not be applied yet.');
        }

        return $payment->getStatus() === PaymentStatus::Refunded
            ? FinalizeResult::refunded($this->orderRepository->get((int)$payment->getOrderId()))
            : FinalizeResult::paid($this->orderRepository->get((int)$payment->getOrderId()));
    }

    private function alreadyPaid(Payment $payment, string $transactionId, string $status): FinalizeResult
    {
        if ($payment->getStatus() === PaymentStatus::Refunded) {
            return FinalizeResult::refunded($this->orderRepository->get((int)$payment->getOrderId()));
        }

        if ($status === 'success' && $payment->getTransactionId() !== null
            && $payment->getTransactionId() !== $transactionId
        ) {
            $this->log->notify('A second successful Amwal transaction was received for a paid link', [
                'payment_link_id' => $payment->getPaymentLinkId(),
                'paid_transaction' => $payment->getTransactionId(),
                'extra_transaction' => $transactionId,
            ]);

            return FinalizeResult::paid($this->noteExtraTransaction(
                $this->orderRepository->get((int)$payment->getOrderId()),
                $transactionId
            ));
        }

        return FinalizeResult::paid($this->orderRepository->get((int)$payment->getOrderId()));
    }

    /**
     * The customer was charged twice for one order: tell the merchant on the order, once (webhooks repeat).
     */
    private function noteExtraTransaction(OrderInterface $order, string $transactionId): OrderInterface
    {
        foreach ((array)$order->getStatusHistories() as $history) {
            if (str_contains((string)$history->getComment(), $transactionId)) {
                return $order;
            }
        }

        $order->addCommentToStatusHistory((string)__(
            'A second successful Amwal payment (%1) was received for this order. The customer may need a refund.',
            $transactionId
        ));
        $this->orderRepository->save($order);

        return $order;
    }

    /**
     * Amounts have 2 decimals: equal when they differ by less than half a halala.
     */
    private function sameAmount(float|int|string $a, float|int|string $b): bool
    {
        return abs((float)$a - (float)$b) < 0.005;
    }

    private function review(Payment $payment, string $message, ?OrderInterface $order = null): FinalizeResult
    {
        $short = mb_substr($message, 0, 250);

        // A conditional update, not a save of the row loaded before the slow Amwal call: another request may
        // have finished this payment meanwhile, and that must not be overwritten.
        if (!$this->paymentResource->markReview((int)$payment->getId(), $short)) {
            $this->paymentResource->load($payment, $payment->getId());

            return $payment->getStatus() === PaymentStatus::Paid && $payment->getOrderId() !== null
                ? FinalizeResult::paid($this->orderRepository->get($payment->getOrderId()))
                : FinalizeResult::pending('The payment is being processed.');
        }

        $payment->setStatus(PaymentStatus::Review);
        $payment->setMessage($short);

        $this->log->error('Amwal payment needs manual review', [
            'payment_link_id' => $payment->getPaymentLinkId(),
            'reason' => $message,
        ]);

        return FinalizeResult::review($message, $order);
    }
}
