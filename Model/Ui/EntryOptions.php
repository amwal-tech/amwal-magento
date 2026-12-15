<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Ui;

use Magento\Framework\Data\OptionSourceInterface;

class EntryOptions implements OptionSourceInterface
{
    /**
     * @inheritDoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => 'product', 'label' => __('Product page')],
            ['value' => 'cart', 'label' => __('Cart page')],
            ['value' => 'minicart', 'label' => __('Mini cart')],
            ['value' => 'checkout', 'label' => __('Checkout')],
        ];
    }
}
