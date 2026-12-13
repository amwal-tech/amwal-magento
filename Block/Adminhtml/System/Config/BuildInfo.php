<?php
declare(strict_types=1);

namespace Amwal\Payments\Block\Adminhtml\System\Config;

use Amwal\Payments\Model\BuildInfo as BuildInfoModel;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Read-only "Build Info" rows in the Advanced group: what is installed, to quote when asking support.
 */
class BuildInfo extends Field
{
    public function __construct(
        Context $context,
        private readonly BuildInfoModel $buildInfo,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritDoc
     */
    public function render(AbstractElement $element): string
    {
        $rows = '';
        foreach ($this->buildInfo->get((int)$this->getRequest()->getParam('website') ?: null) as $label => $value) {
            $rows .= '<tr><td class="label"><label><span>' . $this->escapeHtml(__($label)) . '</span></label></td>'
                . '<td class="value"><code>' . $this->escapeHtml($value) . '</code></td><td></td></tr>';
        }

        return $rows;
    }
}
