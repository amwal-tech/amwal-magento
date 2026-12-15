<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Ui;

use Amwal\Payments\Model\Config\Config;
use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Data for the checkout payment renderer. Contains no secrets.
 */
class ConfigProvider implements ConfigProviderInterface
{
    public function __construct(
        private readonly Config $config,
        private readonly UrlInterface $urlBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $websiteId = (int)$this->storeManager->getStore()->getWebsiteId();

        return [
            'payment' => [
                Config::METHOD_CODE => [
                    'isActive' => $this->config->isMethodActive(Config::METHOD_CODE, $websiteId),
                    'isBankInstallmentsActive' => $this->config->isMethodActive(Config::METHOD_BANK_INSTALLMENTS, $websiteId),
                    'installmentWidget' => $this->config->isInstallmentWidgetShownOn('checkout', $websiteId),
                    'locale' => $this->locale(),
                    'mode' => $this->config->getCheckoutMode($websiteId),
                    'createUrl' => $this->urlBuilder->getUrl('amwal/payment/create', ['_secure' => true]),
                ],
            ],
        ];
    }

    private function locale(): string
    {
        return str_starts_with((string)$this->scopeConfig->getValue(
            'general/locale/code',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        ), 'ar') ? 'ar' : 'en';
    }
}
