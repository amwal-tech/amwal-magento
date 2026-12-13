<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

use Magento\Sales\Api\Data\OrderInterface;

/**
 * Outcome of PaymentFinalizer::finalize(), shared by the return page and the webhook.
 */
class FinalizeResult
{
    private function __construct(
        public readonly FinalizeStatus $status,
        public readonly ?OrderInterface $order = null,
        public readonly string $message = ''
    ) {
    }

    public static function paid(OrderInterface $order, string $message = ''): self
    {
        return new self(FinalizeStatus::Paid, $order, $message);
    }

    public static function refunded(?OrderInterface $order = null): self
    {
        return new self(FinalizeStatus::Refunded, $order);
    }

    public static function pending(string $message = ''): self
    {
        return new self(FinalizeStatus::Pending, null, $message);
    }

    public static function failed(string $message = ''): self
    {
        return new self(FinalizeStatus::Failed, null, $message);
    }

    public static function review(string $message, ?OrderInterface $order = null): self
    {
        return new self(FinalizeStatus::Review, $order, $message);
    }

    public function isPaid(): bool
    {
        return $this->status === FinalizeStatus::Paid;
    }
}
