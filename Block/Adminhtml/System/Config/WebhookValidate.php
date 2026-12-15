<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * "Validate & sync with Amwal" button and result panel under the webhook public key. The behaviour
 * lives in view/adminhtml/web/js/webhook-validate.js, started through x-magento-init (not an inline
 * script, so a strict CSP is fine).
 */
class WebhookValidate extends Field
{
    public function __construct(
        Context $context,
        private readonly SecureHtmlRenderer $htmlRenderer,
        array $data = []
    ) {
        parent::__construct($context, $data, $this->htmlRenderer);
    }

    /**
     * @inheritDoc
     */
    protected function _getElementHtml(AbstractElement $element): string
    {
        $id = 'amwal-webhook-validate';
        $config = json_encode(
            [
                'url' => $this->getUrl('amwal/webhook/validate'),
                'website' => (int)$this->getRequest()->getParam('website', 0),
            ],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $init = json_encode(
            ['#' . $id => ['Amwal_Payments/js/webhook-validate' => json_decode($config, true)]],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return '<div id="' . $id . '">'
            . '<button type="button" class="action-default"><span>'
            . $this->escapeHtml(__('Validate & sync with Amwal')) . '</span></button>'
            . '<div class="amwal-wv-result"></div></div>'
            . $this->htmlRenderer->renderTag('script', ['type' => 'text/x-magento-init'], $init, false);
    }
}
