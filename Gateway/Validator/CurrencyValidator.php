<?php
declare(strict_types=1);

namespace Amwal\Payments\Gateway\Validator;

use Amwal\Payments\Model\Config\Config;
use Magento\Payment\Gateway\Validator\AbstractValidator;
use Magento\Payment\Gateway\Validator\ResultInterface;

/**
 * Amwal is only offered for SAR: Magento asks this when deciding if the method is available for
 * the store's currency.
 */
class CurrencyValidator extends AbstractValidator
{
    /**
     * @param array<string, mixed> $validationSubject
     */
    public function validate(array $validationSubject): ResultInterface
    {
        $currency = strtoupper((string)($validationSubject['currency'] ?? ''));

        return $this->createResult(
            $currency === Config::CURRENCY,
            [__('Amwal only supports payments in SAR.')]
        );
    }
}
