<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Widget;

use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\QuickCheckout\AddressDirectory;
use Amwal\Payments\Model\QuickCheckout\QuickQuoteBuilder;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * "Buy now with Amwal" on the product page. The page is cached for everyone, so nothing here depends
 * on the customer: whether a saved address exists is decided by the server when the button is used.
 */
class BuyNow extends Template
{
    protected $_template = 'Amwal_Payments::buy-now.phtml';

    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly CatalogHelper $catalogHelper,
        private readonly CheckoutSession $checkoutSession,
        private readonly QuickQuoteBuilder $builder,
        private readonly AddressDirectory $addresses,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Settings for the browser script, or null when the button must not show.
     *
     * @return array<string, mixed>|null
     */
    public function getButtonConfig(): ?array
    {
        $store = $this->_storeManager->getStore();
        $websiteId = (int)$store->getWebsiteId();
        $minicart = (string)$this->getData('page') === 'minicart';
        $cart = $minicart || (string)$this->getData('page') === 'cart';
        $product = $cart ? null : $this->catalogHelper->getProduct();

        if (strtoupper((string)$store->getCurrentCurrencyCode()) !== Config::CURRENCY) {
            return null;
        }

        if ($minicart) {
            // The mini cart is on cached pages: the browser shows the button only while the cart has items.
            if (!$this->config->isQuickCheckoutCartEnabled($websiteId)) {
                return null;
            }
        } elseif ($cart) {
            // The cart page button pays for the whole cart.
            $quote = $this->checkoutSession->getQuote();
            if (!$this->config->isQuickCheckoutCartEnabled($websiteId) || !$quote->hasItems() || $quote->getHasError()) {
                return null;
            }
        } elseif (!$product || !$product->getId()
            || !$this->config->isQuickCheckoutEnabled($websiteId)
            || !$product->isSalable()
        ) {
            return null;
        }

        return [
            'cart' => $cart,
            'minicart' => $minicart,
            'summary' => $cart && !$minicart ? $this->builder->summary($quote) : null,
            'productId' => $product ? (int)$product->getId() : 0,
            'label' => (string)__('Quick checkout'),
            'quickUrl' => $this->getUrl('amwal/payment/quick', ['_secure' => true]),
            'logoUrl' => $this->getViewFileUrl('Amwal_Payments::images/amwal-logo.png'),
            'trackUrl' => $this->getUrl('amwal/payment/track', ['_secure' => true]),
            'directory' => $this->addresses->config(),
            'debug' => $this->config->isDebugMode((int)$store->getWebsiteId()),
            'resume' => $this->config->isResumeEnabled((int)$store->getWebsiteId()),
            'ga' => $this->config->getGaMeasurementId((int)$store->getWebsiteId()),
            'currency' => (string)$store->getCurrentCurrencyCode(),
            'otpUrl' => $this->getUrl('amwal/payment/otp', ['_secure' => true]),
            'otp' => $this->config->isQuickCheckoutOtpEnabled((int)$store->getWebsiteId()),
            'otpTestCode' => $this->config->isSandbox((int)$store->getWebsiteId()) ? '1111' : '',
            'ratesUrl' => $this->getUrl('amwal/payment/rates', ['_secure' => true]),
            'installments' => $this->config->isMethodActive(
                Config::METHOD_BANK_INSTALLMENTS,
                (int)$store->getWebsiteId()
            ),
        ];
    }

    /** Arabic, Hebrew, Persian and Urdu read right to left; the theme may not set the direction itself. */
    public function getTextDirection(): string
    {
        $locale = (string)$this->_scopeConfig->getValue(
            'general/locale/code',
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $this->_storeManager->getStore()->getId()
        );

        return preg_match('/^(ar|he|fa|ur)/i', $locale) ? 'rtl' : 'ltr';
    }

    public function getHtmlId(): string
    {
        return (string)$this->getData('page') === 'minicart' ? 'amwal-buy-now-minicart' : 'amwal-buy-now';
    }

    public function getButtonConfigJson(): string
    {
        return (string)json_encode(
            ['#' . $this->getHtmlId() => ['Amwal_Payments/js/buy-now' => $this->getButtonConfig()]],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }
}
