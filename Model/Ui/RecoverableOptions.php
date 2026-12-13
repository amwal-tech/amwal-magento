<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Ui;

use Magento\Framework\Data\OptionSourceInterface;

class RecoverableOptions implements OptionSourceInterface
{
    /**
     * @inheritDoc
     */
    public function toOptionArray(): array
    {
        return [['value' => '1', 'label' => __('Last 24 hours')], ['value' => '0', 'label' => __('Older')]];
    }
}
