<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Widget;

use Amwal\Payments\Model\Config\Config;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\ScopeInterface;

/**
 * The promotional installment widget (<amwal-widget>) on the product and cart pages. The page is set
 * in the layout (`page` argument); the admin decides where it shows.
 */
class Installments extends Template
{
    protected $_template = 'Amwal_Payments::installment-widget.phtml';

    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly CatalogHelper $catalogHelper,
        private readonly CheckoutSession $checkoutSession,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Widget settings for the browser script, or null when nothing should be shown.
     *
     * @return array<string, mixed>|null
     */
    public function getWidgetConfig(): ?array
    {
        $page = (string)$this->getData('page');
        $store = $this->_storeManager->getStore();

        if (!$this->config->isInstallmentWidgetShownOn($page, (int)$store->getWebsiteId())
            || strtoupper((string)$store->getCurrentCurrencyCode()) !== Config::CURRENCY
        ) {
            return null;
        }

        $price = $this->price($page);
        if ($price <= 0) {
            return null;
        }

        return [
            'price' => $price,
            'currency' => Config::CURRENCY,
            'installmentsCount' => 6,
            'locale' => str_starts_with((string)$this->_scopeConfig->getValue(
                'general/locale/code',
                ScopeInterface::SCOPE_STORE
            ), 'ar') ? 'ar' : 'en',
            'tracksProductPrice' => $page === 'product',
        ];
    }

    public function getWidgetConfigJson(): string
    {
        return (string)json_encode(
            ['*' => ['Amwal_Payments/js/installment-widget' => $this->getWidgetConfig()]],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    private function price(string $page): float
    {
        if ($page === 'product') {
            $product = $this->catalogHelper->getProduct();

            return $product
                ? round((float)$product->getPriceInfo()->getPrice('final_price')->getAmount()->getValue(), 2)
                : 0.0;
        }

        return round((float)$this->checkoutSession->getQuote()->getGrandTotal(), 2);
    }
}
