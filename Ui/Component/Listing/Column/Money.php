<?php
declare(strict_types=1);

namespace Amwal\Payments\Ui\Component\Listing\Column;

use Magento\Ui\Component\Listing\Columns\Column;

/** An amount with two decimals, as shoppers see it. */
class Money extends Column
{
    /**
     * @inheritDoc
     */
    public function prepareDataSource(array $dataSource)
    {
        $name = $this->getData('name');
        foreach ($dataSource['data']['items'] ?? [] as &$item) {
            if (isset($item[$name])) {
                $item[$name] = number_format((float)$item[$name], 2, '.', ',');
            }
        }

        return $dataSource;
    }
}
