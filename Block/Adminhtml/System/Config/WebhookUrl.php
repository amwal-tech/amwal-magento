<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\System\Config;

use Amwal\Payments\Model\Webhook\EndpointUrl;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Read-only field showing the webhook URL to paste in the Amwal Merchant Portal.
 */
class WebhookUrl extends Field
{
    public function __construct(
        Context $context,
        private readonly EndpointUrl $endpointUrl,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritDoc
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $element->setReadonly(true);
        $element->setValue($this->endpointUrl->get((int)$this->getRequest()->getParam('website') ?: null));

        return parent::_getElementHtml($element);
    }
}
