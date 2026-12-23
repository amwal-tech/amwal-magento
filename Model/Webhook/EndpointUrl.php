<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Webhook;

use Magento\Store\Model\StoreManagerInterface;

/**
 * The URL the merchant registers in the Amwal portal for a website.
 */
class EndpointUrl
{
    private const PATH = 'rest/V1/amwal/webhook';

    public function __construct(private readonly StoreManagerInterface $storeManager)
    {
    }

    public function get(?int $websiteId = null): string
    {
        $store = $websiteId
            ? $this->storeManager->getWebsite($websiteId)->getDefaultStore()
            : $this->storeManager->getDefaultStoreView();

        $store ??= $this->storeManager->getStore();

        return rtrim((string)$store->getBaseUrl(), '/') . '/' . self::PATH;
    }
}
