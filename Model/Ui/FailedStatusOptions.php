<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Ui;

use Magento\Framework\Data\OptionSourceInterface;

class FailedStatusOptions implements OptionSourceInterface
{
    /**
     * @inheritDoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'pending', 'label' => __('Not paid yet')],
            ['value' => 'expired', 'label' => __('Link expired')],
            ['value' => 'review', 'label' => __('Needs review')],
        ];
    }
}
