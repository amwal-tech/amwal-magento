<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Success;

use Amwal\Payments\Model\Config\Config;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * Sends the Google Analytics 4 "purchase" event on the success page of an order paid with Amwal,
 * when the store entered a Measurement ID.
 */
class Purchase extends Template
{
    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly CheckoutSession $checkoutSession,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array{id: string, event: array<string, mixed>}|null
     */
    public function getPurchase(): ?array
    {
        $order = $this->checkoutSession->getLastRealOrder();
        if (!$order || !$order->getId()) {
            return null;
        }

        $method = (string)$order->getPayment()?->getMethod();
        $websiteId = (int)$this->_storeManager->getStore()->getWebsiteId();
        $id = $this->config->getGaMeasurementId($websiteId);
        if ($id === '' || !in_array($method, [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true)) {
            return null;
        }

        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            $qty = (float)$item->getQtyOrdered();
            $items[] = [
                'item_id' => (string)$item->getSku(),
                'item_name' => (string)$item->getName(),
                'quantity' => $qty,
                'price' => $qty > 0 ? round((float)$item->getRowTotal() / $qty, 2) : 0.0,
            ];
        }

        $event = [
            'transaction_id' => (string)$order->getIncrementId(),
            'value' => round((float)$order->getGrandTotal(), 2),
            'currency' => (string)$order->getOrderCurrencyCode(),
            'tax' => round((float)$order->getTaxAmount(), 2),
            'shipping' => round((float)$order->getShippingAmount(), 2),
            'items' => $items,
            'send_to' => $id,
        ];
        if ($order->getCouponCode()) {
            $event['coupon'] = (string)$order->getCouponCode();
        }

        return ['id' => $id, 'event' => $event];
    }
}
