<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Config\Backend;

use Amwal\Payments\Model\Config\Config;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * Sentry DSN: empty (monitoring has nowhere to send) or a valid https DSN.
 */
class SentryDsn extends Value
{
    /**
     * @inheritDoc
     */
    public function beforeSave()
    {
        $dsn = trim((string)$this->getValue());

        if ($dsn !== '' && preg_match(Config::DSN_PATTERN, $dsn) !== 1) {
            throw new LocalizedException(__('The Sentry DSN must look like https://<key>@<host>/<project id>.'));
        }

        $this->setValue($dsn);

        return parent::beforeSave();
    }
}
