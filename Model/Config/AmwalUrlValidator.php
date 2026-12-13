<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Config;

use Magento\Framework\Exception\LocalizedException;

/**
 * The Secret Key is sent to the API URL, and customers are sent to the payment URL, so both may only
 * point to Amwal: https and a host under amwal.tech (production / sandbox) or amwal.dev (QA).
 */
class AmwalUrlValidator
{
    private const ALLOWED_DOMAINS = ['amwal.tech', 'amwal.dev'];

    /**
     * @throws LocalizedException
     */
    public function validate(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($parts === false || empty($parts['host']) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
            throw new LocalizedException(__(
                'Start the URL with https://, for example https://backend.sa.amwal.tech or https://backend.qa.amwal.dev'
            ));
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            throw new LocalizedException(__('Enter the address only, without a port or a user name.'));
        }

        $host = strtolower($parts['host']);
        foreach (self::ALLOWED_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return rtrim($url, '/');
            }
        }

        throw new LocalizedException(__(
            'The URL must be an Amwal address (amwal.tech or amwal.dev). Your keys are sent to it.'
        ));
    }
}
