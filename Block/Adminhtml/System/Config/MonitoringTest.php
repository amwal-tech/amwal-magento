<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * "Send test event" button under the error monitoring settings. Behaviour lives in
 * view/adminhtml/web/js/monitoring-test.js (started through x-magento-init, CSP friendly).
 */
class MonitoringTest extends Field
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
        $id = 'amwal-monitoring-test';
        $init = json_encode(
            ['#' . $id => ['Amwal_Payments/js/monitoring-test' => ['url' => $this->getUrl('amwal/monitoring/test')]]],
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        return '<div id="' . $id . '">'
            . '<button type="button" class="action-default"><span>' . $this->escapeHtml(__('Send test event')) . '</span></button>'
            . ' <span class="amwal-monitoring-result"></span></div>'
            . $this->htmlRenderer->renderTag('script', ['type' => 'text/x-magento-init'], $init, false);
    }
}
