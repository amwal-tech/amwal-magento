<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Webhook;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Magento\Framework\Exception\LocalizedException;

/**
 * The checks V1 ran when validating the webhook key, against what Amwal has registered for it:
 * key active, endpoint URL matches and uses HTTPS and is active, the events V2 relies on are
 * selected, and the key's environment matches the store's.
 */
class WebhookDiagnostics
{
    /** Without these the matching feature silently stops working. */
    private const REQUIRED_EVENTS = [
        'order.success' => 'Orders will not be created automatically after a payment unless the customer returns to the store.',
        'order.updated' => 'Refunds made in the Amwal portal will not be reflected in Magento.',
    ];

    /** Events Magento has real logic for (see WebhookProcessor / PaymentFinalizer). Anything else is only logged. */
    private const HANDLED_EVENTS = ['order.success', 'order.failed', 'order.updated', 'payment_link.expired'];

    /** Optional, but with it Magento closes the payment of an unpaid link as soon as it expires. */
    private const RECOMMENDED_EVENTS = ['payment_link.expired'];

    public function __construct(
        private readonly AmwalApiClient $client,
        private readonly EndpointUrl $endpointUrl,
        private readonly Config $config
    ) {
    }

    /**
     * @return array<string, mixed>
     * @throws LocalizedException When Amwal rejects the request or cannot be reached
     */
    public function check(string $normalizedPem, ?int $websiteId = null): array
    {
        $secretMissing = $this->config->getSecretKey($websiteId) === '';
        $merchantMissing = $this->config->getMerchantId($websiteId) === '';
        if ($secretMissing || $merchantMissing) {
            throw new LocalizedException(__('Enter and save the Merchant Key and Secret Key first.'));
        }

        try {
            $data = $this->client->getWebhookDetails($normalizedPem, $websiteId);
        } catch (AmwalApiException $e) {
            $reason = $this->reason($e);
            if (stripos($reason, 'not activated') !== false) {
                // Amwal answers this for a production key of a merchant it has not activated yet. The key is
                // fine and is kept (signatures are checked here, not at Amwal); only Amwal's sending is missing.
                throw new LocalizedException(__(
                    'Amwal could not validate the key: %1. The key is saved and webhook signatures are still checked, but Amwal will not send production webhooks until this merchant is activated for production. While testing, use the sandbox key from the sandbox Merchant Portal.',
                    $reason
                ), $e);
            }

            throw new LocalizedException(__('Amwal could not validate the key: %1', $reason), $e);
        }

        return $this->report($data, $websiteId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function report(array $data, ?int $websiteId): array
    {
        $warnings = [];
        $apiKey = is_array($data['api_key'] ?? null) ? $data['api_key'] : [];
        $endpoint = is_array($data['webhook_endpoint'] ?? null) ? $data['webhook_endpoint'] : [];
        $events = is_array($data['webhook_events'] ?? null) ? array_values($data['webhook_events']) : [];

        $keyActive = (bool)($apiKey['is_active'] ?? true);
        if (!$keyActive) {
            $warnings[] = (string)__('The key is marked as inactive in the Amwal Merchant Portal.');
        }

        $expectedUrl = $this->endpointUrl->get($websiteId);
        $registeredUrl = (string)($endpoint['url'] ?? '');
        $urlMatches = null;
        if ($registeredUrl === '') {
            $warnings[] = (string)__('No webhook URL is registered in the Amwal Merchant Portal.');
        } else {
            $urlMatches = strtolower(rtrim($registeredUrl, '/')) === strtolower(rtrim($expectedUrl, '/'));
            if (!$urlMatches) {
                $warnings[] = (string)__(
                    'Webhook URL mismatch: Amwal has "%1" but this store uses "%2".',
                    $registeredUrl,
                    $expectedUrl
                );
            }
            if (str_starts_with(strtolower($registeredUrl), 'http://')) {
                $warnings[] = (string)__('The registered webhook URL uses insecure HTTP; Amwal needs HTTPS.');
            }
        }

        if (!(bool)($endpoint['is_active'] ?? true)) {
            $warnings[] = (string)__('The webhook endpoint is disabled in the Amwal Merchant Portal.');
        }

        if ($events === []) {
            $warnings[] = (string)__('No webhook events are selected in the Amwal Merchant Portal.');
        } else {
            foreach (self::REQUIRED_EVENTS as $event => $consequence) {
                if (!in_array($event, $events, true)) {
                    $warnings[] = (string)__('Event "%1" is not selected in the Merchant Portal. %2', $event, __($consequence));
                }
            }
        }

        $keyType = strtolower((string)($apiKey['type'] ?? ''));
        $storeEnv = $this->storeEnvironment($websiteId);
        $envMatches = $keyType === '' ? null : $keyType === $storeEnv;
        if ($envMatches === false) {
            $warnings[] = (string)__(
                'Environment mismatch: the store is set up for "%1" but this key is for "%2"; signatures will not verify.',
                $storeEnv,
                $keyType
            );
        }

        return [
            'merchant_name' => is_array($data['merchant'] ?? null) ? ($data['merchant']['name'] ?? null) : null,
            'fingerprint' => $apiKey['key_fingerprint'] ?? null,
            'key_active' => $keyActive,
            'key_type' => $keyType,
            'store_env' => $storeEnv,
            'env_matches' => $envMatches,
            'endpoint_url' => $registeredUrl,
            'expected_endpoint_url' => $expectedUrl,
            'url_matches' => $urlMatches,
            'events' => $events,
            'required_events' => array_keys(self::REQUIRED_EVENTS),
            'recommended_events' => self::RECOMMENDED_EVENTS,
            'handled_events' => self::HANDLED_EVENTS,
            'warnings' => $warnings,
        ];
    }

    private function storeEnvironment(?int $websiteId): string
    {
        return str_contains(strtolower($this->config->getMerchantId($websiteId)), 'sandbox') ? 'sandbox' : 'production';
    }

    private function reason(AmwalApiException $e): string
    {
        $response = $e->getResponse();
        foreach (['detail', 'error', 'message'] as $field) {
            if (isset($response[$field]) && is_string($response[$field]) && $response[$field] !== '') {
                return $response[$field];
            }
        }

        return $e->getStatusCode() > 0 ? 'HTTP ' . $e->getStatusCode() : 'unreachable';
    }
}
