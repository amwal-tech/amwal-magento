<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Order;

use Magento\Quote\Api\Data\AddressInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;

/**
 * Hash of everything the customer is paying for. Stored when the payment link is created and
 * compared before the order is placed, so a cart edited after the link was created is caught
 * even when the grand total happens to be the same.
 */
class QuoteFingerprint
{
    public function compute(CartInterface $quote): string
    {
        $items = [];
        /** @var Quote $quote */
        foreach ($quote->getAllVisibleItems() as $item) {
            $items[] = [
                (string)$item->getSku(),
                number_format((float)$item->getQty(), 4, '.', ''),
                number_format((float)$item->getRowTotalInclTax(), 2, '.', ''),
            ];
        }
        sort($items);

        $shipping = $quote->getShippingAddress();
        $data = [
            'items' => $items,
            'currency' => (string)$quote->getQuoteCurrencyCode(),
            'total' => number_format((float)$quote->getGrandTotal(), 2, '.', ''),
            'coupon' => (string)$quote->getCouponCode(),
            'customer' => (int)$quote->getCustomerId(),
            'shipping_method' => (string)$shipping->getShippingMethod(),
            'shipping_address' => $this->address($shipping),
            'billing_address' => $this->address($quote->getBillingAddress()),
        ];

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return array<int, string>
     */
    private function address(AddressInterface|Address $address): array
    {
        return [
            (string)$address->getCountryId(),
            (string)$address->getRegionId(),
            (string)$address->getCity(),
            (string)$address->getPostcode(),
            implode('|', (array)$address->getStreet()),
            (string)$address->getTelephone(),
        ];
    }
}
