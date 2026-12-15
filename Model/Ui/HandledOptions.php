<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Ui;

use Magento\Framework\Data\OptionSourceInterface;

class HandledOptions implements OptionSourceInterface
{
    /**
     * @inheritDoc
     */
    public function toOptionArray(): array
    {
        return [['value' => '1', 'label' => __('Followed up')], ['value' => '0', 'label' => __('Not yet')]];
    }
}
