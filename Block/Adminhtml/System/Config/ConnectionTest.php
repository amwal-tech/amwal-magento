<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\System\Config;

use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

/**
 * "Test connection" button for the admin configuration.
 */
class ConnectionTest extends Field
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
        $url = $this->escapeJs($this->getUrl('amwal/connection/test'));
        $id = 'amwal-connection-test';

        $button = '<button type="button" class="action-default" id="' . $id . '"><span>'
            . $this->escapeHtml(__('Test connection')) . '</span></button>'
            . '<span id="' . $id . '-result" style="margin-left:1em"></span>';

        $script = "require(['jquery'], function ($) {"
            . "var r = $('#{$id}-result');"
            . "r.text('...');"
            . "$.post('{$url}', {form_key: window.FORM_KEY, website: " . (int)$this->getRequest()->getParam('website', 0) . "})"
            . ".done(function (d) { r.text(d.message).css('color', d.success ? 'green' : 'red'); })"
            . ".fail(function () { r.text('Error').css('color', 'red'); });"
            . '});';

        return $button . $this->htmlRenderer->renderEventListenerAsTag('onclick', $script, '#' . $id);
    }
}
