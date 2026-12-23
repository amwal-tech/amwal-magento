<?php
declare(strict_types=1);

namespace Amwal\Payments\Gateway\Command;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Order\OrderPlacer;
use Amwal\Payments\Model\Order\RefundSynchronizer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Payment\Gateway\Command\ResultInterface;
use Magento\Payment\Gateway\CommandInterface;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order\Payment;

/**
 * Online refund issued from the admin credit memo (Payment Gateway "refund" command).
 */
class RefundCommand implements CommandInterface
{
    public function __construct(
        private readonly AmwalApiClient $client,
        private readonly LockManagerInterface $lockManager,
        private readonly Log $log
    ) {
    }

    /**
     * @param array<string, mixed> $commandSubject
     * @throws LocalizedException
     */
    public function execute(array $commandSubject): ?ResultInterface
    {
        $paymentDO = $commandSubject['payment'] ?? null;
        $amount = $commandSubject['amount'] ?? null;

        if (!$paymentDO instanceof PaymentDataObjectInterface || !is_numeric($amount)) {
            throw new LocalizedException(__('Unable to refund: missing payment or amount.'));
        }

        /** @var Payment $payment */
        $payment = $paymentDO->getPayment();
        $transactionId = (string)$payment->getAdditionalInformation(OrderPlacer::INFO_TRANSACTION_ID);

        if ($transactionId === '') {
            throw new LocalizedException(__('The Amwal transaction id of this order is unknown, refund it in the Amwal portal.'));
        }

        // Amwal notifies us about this refund while Magento is still saving the credit memo. Take the
        // lock RefundSynchronizer uses and deliberately keep it until the request ends (after the
        // memo is committed), so that webhook waits instead of creating a second credit memo.
        $this->lockManager->lock(RefundSynchronizer::lockName((int)$payment->getOrder()->getId()), 0);

        try {
            $this->client->refund(
                $transactionId,
                (float)$amount,
                (int)$payment->getOrder()->getStore()->getWebsiteId()
            );
        } catch (AmwalApiException $e) {
            $this->log->exception($e, 'Amwal refund failed', ['transaction_id' => $transactionId]);

            throw new LocalizedException(__('Amwal could not process the refund. Please try again later.'), $e);
        }

        $this->log->info('Amwal refund requested', ['transaction_id' => $transactionId, 'amount' => (float)$amount]);

        return null;
    }
}
