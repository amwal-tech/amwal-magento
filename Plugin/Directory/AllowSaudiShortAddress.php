<?php
declare(strict_types=1);

namespace Amwal\Payments\Plugin\Directory;

use Magento\Directory\Model\Country\Postcode\Validator;

/**
 * Magento only accepts a 5-digit postal code for Saudi Arabia. The Buy now form uses the National Address
 * short address (four letters and four digits, like RRRD2929) in its place, so that format must pass
 * Magento's own address check too, or the order could not be placed.
 */
class AllowSaudiShortAddress
{
    /**
     * @param Validator $subject
     * @param bool $result
     * @param string $postcode
     * @param string $countryId
     * @return bool
     */
    public function afterValidate(Validator $subject, $result, $postcode, $countryId)
    {
        if (!$result && strtoupper((string)$countryId) === 'SA' && preg_match('/^[A-Z]{4}\d{4}$/i', (string)$postcode)) {
            return true;
        }

        return $result;
    }
}
