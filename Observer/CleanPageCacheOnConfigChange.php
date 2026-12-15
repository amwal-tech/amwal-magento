<?php
/**
 * Copyright © Amwal. All rights reserved.
 */
declare(strict_types=1);

namespace Amwal\Payments\Observer;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * The product page, cart and mini cart are page-cached for everyone, and the Amwal buttons and widgets are
 * part of those pages. Saving the payment settings only clears the configuration cache, so a switched-off
 * Amwal kept showing until the page cache expired. When an Amwal setting changes, the page cache is cleared.
 */
class CleanPageCacheOnConfigChange implements ObserverInterface
{
    private const PATH_PREFIX = 'payment/amwal_payments';

    public function __construct(private readonly TypeListInterface $cacheTypeList)
    {
    }

    public function execute(Observer $observer): void
    {
        $changed = (array)$observer->getEvent()->getData('changed_paths');

        foreach ($changed as $path) {
            if (str_starts_with((string)$path, self::PATH_PREFIX)) {
                $this->cacheTypeList->cleanType('full_page');

                return;
            }
        }
    }
}
