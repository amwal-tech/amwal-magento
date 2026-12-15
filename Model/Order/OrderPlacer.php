<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

use Amwal\Payments\Model\Config\Config;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Turns the paid quote into a Magento order.
 */
class OrderPlacer
{
    public const INFO_TRANSACTION_ID = 'amwal_transaction_id';
    public const INFO_PAYMENT_LINK_ID = 'amwal_payment_link_id';
    /** What confirmed the payment and created the order: webhook, callback (return page), admin or resume. */
    public const INFO_CONFIRMED_BY = 'amwal_confirmed_by';

    public function __construct(
        private readonly CartRepositoryInterface $cartRepository,
        private readonly CartManagementInterface $cartManagement,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @throws LocalizedException
     */
    public function place(
        CartInterface $quote,
        string $transactionId,
        string $paymentLinkId,
        ?string $fallbackEmail = null,
        ?string $confirmedBy = null
    ): OrderInterface {
        // Webhooks run in the default store context: place the order in the quote's own store.
        $this->storeManager->setCurrentStore((int)$quote->getStoreId());

        if (!$quote->getCustomerId()) {
            $quote->setCustomerIsGuest(true);
            $quote->setCustomerGroupId(GroupInterface::NOT_LOGGED_IN_ID);

            if (!$quote->getCustomerEmail() && $fallbackEmail) {
                $quote->setCustomerEmail($fallbackEmail);
            }
        }

        $payment = $quote->getPayment();
        // Keep the method the customer picked (Amwal or bank installments), never anything else.
        $chosen = (string)$payment->getMethod();
        $payment->setMethod(
            in_array($chosen, [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true) ? $chosen : Config::METHOD_CODE
        );
        $payment->setAdditionalInformation(self::INFO_TRANSACTION_ID, $transactionId);
        $payment->setAdditionalInformation(self::INFO_PAYMENT_LINK_ID, $paymentLinkId);
        if ($confirmedBy !== null && $confirmedBy !== '') {
            $payment->setAdditionalInformation(self::INFO_CONFIRMED_BY, $confirmedBy);
        }

        $this->cartRepository->save($quote);

        $orderId = $this->cartManagement->placeOrder((int)$quote->getId());

        return $this->orderRepository->get((int)$orderId);
    }
}
