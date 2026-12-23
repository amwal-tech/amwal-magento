<?php
declare(strict_types=1);

namespace Amwal\Payments\Model;

use Amwal\Payments\Model\Order\PaymentStatus;
use Magento\Framework\Model\AbstractModel;

/**
 * Links an Amwal payment link to a Magento quote / order (table amwal_payment).
 */
class Payment extends AbstractModel
{
    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        $this->_init(ResourceModel\Payment::class);
    }

    public function getReference(): string
    {
        return (string)$this->getData('reference');
    }

    public function setReference(string $reference): self
    {
        return $this->setData('reference', $reference);
    }

    public function getPaymentLinkId(): string
    {
        return (string)$this->getData('payment_link_id');
    }

    public function setPaymentLinkId(string $paymentLinkId): self
    {
        return $this->setData('payment_link_id', $paymentLinkId);
    }

    public function getWebsiteId(): int
    {
        return (int)$this->getData('website_id');
    }

    public function setWebsiteId(int $websiteId): self
    {
        return $this->setData('website_id', $websiteId);
    }

    public function getQuoteHash(): string
    {
        return (string)$this->getData('quote_hash');
    }

    public function setQuoteHash(string $hash): self
    {
        return $this->setData('quote_hash', $hash);
    }

    public function getCurrency(): string
    {
        return (string)$this->getData('currency');
    }

    public function setCurrency(string $currency): self
    {
        return $this->setData('currency', $currency);
    }

    public function getAttempts(): int
    {
        return (int)$this->getData('attempts');
    }

    public function getQuoteId(): int
    {
        return (int)$this->getData('quote_id');
    }

    public function setQuoteId(int $quoteId): self
    {
        return $this->setData('quote_id', $quoteId);
    }

    public function getOrderId(): ?int
    {
        $orderId = $this->getData('order_id');

        return $orderId === null ? null : (int)$orderId;
    }

    public function setOrderId(?int $orderId): self
    {
        return $this->setData('order_id', $orderId);
    }

    public function getIncrementId(): ?string
    {
        $value = $this->getData('increment_id');

        return $value === null ? null : (string)$value;
    }

    public function setIncrementId(?string $incrementId): self
    {
        return $this->setData('increment_id', $incrementId);
    }

    public function getTransactionId(): ?string
    {
        $value = $this->getData('transaction_id');

        return $value === null ? null : (string)$value;
    }

    public function setTransactionId(?string $transactionId): self
    {
        return $this->setData('transaction_id', $transactionId);
    }

    public function getAmount(): float
    {
        return (float)$this->getData('amount');
    }

    public function setAmount(float $amount): self
    {
        return $this->setData('amount', $amount);
    }

    public function getStatus(): PaymentStatus
    {
        return PaymentStatus::from((string)$this->getData('status'));
    }

    public function setStatus(PaymentStatus $status): self
    {
        return $this->setData('status', $status->value);
    }

    public function getMessage(): ?string
    {
        $value = $this->getData('message');

        return $value === null ? null : (string)$value;
    }

    public function setMessage(?string $message): self
    {
        return $this->setData('message', $message);
    }
}
