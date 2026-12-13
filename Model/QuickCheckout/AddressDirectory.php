<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\QuickCheckout;

use Magento\Directory\Helper\Data as DirectoryHelper;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The countries, states and postal-code rules of the store (Stores > Configuration > General), so the
 * Buy now form asks for the same delivery address fields as Magento's own checkout.
 */
class AddressDirectory
{
    public function __construct(
        private readonly DirectoryHelper $directory,
        private readonly AllowedCountries $allowed,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @return list<string>
     */
    public function countries(): array
    {
        $ids = array_values(array_map('strval', $this->allowed->getAllowedCountries(
            ScopeInterface::SCOPE_STORE,
            (int)$this->storeManager->getStore()->getId()
        )));

        return $ids ?: ['SA'];
    }

    /**
     * Browser settings: allowed countries, regions per country, which need a state, which may skip the postcode.
     *
     * @return array{countries: list<string>, regions: array<string, list<array{id: int, name: string}>>, regionRequired: list<string>, zipOptional: list<string>}
     */
    public function config(): array
    {
        $countries = $this->countries();
        $regions = [];
        foreach ($this->directory->getRegionData() as $iso => $list) {
            if ($iso === 'config' || !in_array($iso, $countries, true) || !is_array($list)) {
                continue;
            }
            foreach ($list as $id => $region) {
                $regions[$iso][] = ['id' => (int)$id, 'name' => (string)($region['name'] ?? $region['code'] ?? '')];
            }
        }

        return [
            'countries' => $countries,
            'regions' => $regions,
            'regionRequired' => array_values(array_intersect($countries, (array)$this->directory->getCountriesWithStatesRequired())),
            'zipOptional' => array_values(array_intersect($countries, (array)$this->directory->getCountriesWithOptionalZip())),
        ];
    }

    /**
     * Checks the country and resolves the state the shopper picked or typed.
     *
     * @return array{country_id: string, region: string, region_id: int|null}
     * @throws LocalizedException
     */
    public function resolve(string $country, int $regionId, string $regionText): array
    {
        $country = strtoupper(trim($country));
        $config = $this->config();

        if (!in_array($country, $config['countries'], true)) {
            throw new LocalizedException(__('We do not deliver to this country.'));
        }

        $list = $config['regions'][$country] ?? [];
        if ($list !== []) {
            foreach ($list as $region) {
                if ($region['id'] === $regionId) {
                    return ['country_id' => $country, 'region' => $region['name'], 'region_id' => $regionId];
                }
            }
            if (in_array($country, $config['regionRequired'], true)) {
                throw new LocalizedException(__('Please choose your state or region.'));
            }

            return ['country_id' => $country, 'region' => '', 'region_id' => null];
        }

        $text = mb_substr(trim(strip_tags($regionText)), 0, 100);
        if ($text === '' && in_array($country, $config['regionRequired'], true)) {
            throw new LocalizedException(__('Please enter your state or region.'));
        }

        return ['country_id' => $country, 'region' => $text, 'region_id' => null];
    }

    public function zipOptional(string $country): bool
    {
        return in_array(strtoupper($country), $this->config()['zipOptional'], true);
    }
}
