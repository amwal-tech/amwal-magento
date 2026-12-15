<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\ResourceModel;

use Amwal\Payments\Model\Order\PaymentStatus;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class Payment extends AbstractDb
{
    /**
     * A "processing" claim older than this is considered abandoned and can be taken over.
     */
    private const STALE_CLAIM_SECONDS = 300;

    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        $this->_init('amwal_payment', 'entity_id');
    }

    public function loadByReference(AbstractModel $payment, string $reference): self
    {
        return $this->load($payment, $reference, 'reference');
    }

    public function loadByPaymentLinkId(AbstractModel $payment, string $paymentLinkId): self
    {
        return $this->load($payment, $paymentLinkId, 'payment_link_id');
    }

    public function loadByOrderId(AbstractModel $payment, int $orderId): self
    {
        return $this->load($payment, $orderId, 'order_id');
    }

    /**
     * Atomically move a payment from pending or expired (or from an abandoned processing claim) to processing.
     * A payment that is paid just after its link expired can therefore still be completed.
     *
     * Returns false when another request already owns it or when it is already finished, so
     * the return page and the webhook can never place the same order twice.
     */
    public function claim(int $paymentId): bool
    {
        $connection = $this->getConnection();

        $condition = $connection->quoteInto('entity_id = ?', $paymentId)
            . ' AND (' . $connection->quoteInto('status IN (?)', [PaymentStatus::Pending->value, PaymentStatus::Expired->value])
            . ' OR (' . $connection->quoteInto('status = ?', PaymentStatus::Processing->value)
            . ' AND updated_at < NOW() - INTERVAL ' . self::STALE_CLAIM_SECONDS . ' SECOND))';

        return $connection->update(
            $this->getMainTable(),
            [
                'status' => PaymentStatus::Processing->value,
                'attempts' => new Expression('attempts + 1'),
            ],
            $condition
        ) > 0;
    }

    /**
     * Give a claimed payment back (processing -> pending) so the next request can resume it.
     */
    public function release(int $paymentId): void
    {
        $connection = $this->getConnection();
        $connection->update(
            $this->getMainTable(),
            ['status' => PaymentStatus::Pending->value],
            $connection->quoteInto('entity_id = ?', $paymentId)
                . ' AND ' . $connection->quoteInto('status = ?', PaymentStatus::Processing->value)
        );
    }

    /**
     * Pending -> expired. Returns false when the payment moved on in the meantime (claimed, paid...).
     */
    public function expire(int $paymentId): bool
    {
        $connection = $this->getConnection();

        return $connection->update(
            $this->getMainTable(),
            ['status' => PaymentStatus::Expired->value],
            $connection->quoteInto('entity_id = ?', $paymentId)
                . ' AND ' . $connection->quoteInto('status = ?', PaymentStatus::Pending->value)
        ) > 0;
    }

    /**
     * Moves a payment that is not finished to review. Returns false when it is already paid or refunded
     * (another request finished it), so a late, stale caller can never undo that.
     */
    public function markReview(int $paymentId, string $message): bool
    {
        $connection = $this->getConnection();

        return $connection->update(
            $this->getMainTable(),
            ['status' => PaymentStatus::Review->value, 'message' => mb_substr($message, 0, 250)],
            $connection->quoteInto('entity_id = ?', $paymentId)
                . ' AND ' . $connection->quoteInto('status IN (?)', [
                    PaymentStatus::Pending->value,
                    PaymentStatus::Expired->value,
                    PaymentStatus::Processing->value,
                    PaymentStatus::Review->value,
                ])
        ) > 0;
    }

    /**
     * Stores a note on the payment (e.g. why the last attempt failed) without touching its status,
     * so a late webhook can never overwrite a payment another request has just claimed.
     */
    public function recordMessage(int $paymentId, string $message): void
    {
        $this->getConnection()->update(
            $this->getMainTable(),
            ['message' => mb_substr($message, 0, 250)],
            $this->getConnection()->quoteInto('entity_id = ?', $paymentId)
        );
    }
}
