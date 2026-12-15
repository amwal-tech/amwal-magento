<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Widget;

use Amwal\Payments\Model\Config\Config;
use Magento\Framework\View\Element\Template;

/**
 * Loads the "your payment is still waiting" reminders on every page. Nothing here depends on the
 * shopper (pages are cached): the browser keeps its own open payment link and decides what to show.
 */
class Resume extends Template
{
    protected $_template = 'Amwal_Payments::resume.phtml';

    public function __construct(
        Template\Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getResumeConfigJson(): ?string
    {
        $store = $this->_storeManager->getStore();
        $websiteId = (int)$store->getWebsiteId();

        if (strtoupper((string)$store->getCurrentCurrencyCode()) !== Config::CURRENCY
            || !$this->config->isResumeEnabled($websiteId)
        ) {
            return null;
        }

        return (string)json_encode(
            ['*' => ['Amwal_Payments/js/resume' => [
                'resumeUrl' => $this->getUrl('amwal/payment/resume', ['_secure' => true]),
                'statusUrl' => $this->getUrl('amwal/payment/status', ['_secure' => true]),
                'logoUrl' => $this->getViewFileUrl('Amwal_Payments::images/amwal-logo.png'),
            ]]],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }
}
