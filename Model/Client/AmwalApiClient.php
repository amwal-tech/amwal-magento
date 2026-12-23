<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Client;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Exception\AmwalNetworkException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Throwable;

/**
 * Server-to-server client for the Amwal API.
 *
 * Endpoints mirror https://github.com/amwal-tech/php-composer-amwal (AmwalPay.php):
 *  - POST /api/validate-merchant-api-key/
 *  - POST /payment_links/{store_id}/create
 *  - GET  /payment_links/{payment_link_id}/details
 *  - GET  /transactions/{transaction_id}
 *  - POST /transactions/refund/{transaction_id}/
 *  - POST /api/webhooks/public-key/
 *
 * Auth headers: "Authorization: <secret key>" and "X-Amwal-Key: <merchant key>".
 */
class AmwalApiClient
{
    private const TIMEOUT = 30;
    // Reads are short: the webhook has ~30s to answer, and GETs are retried.
    private const READ_TIMEOUT = 8;
    private const CONNECT_TIMEOUT = 10;
    private const MAX_READ_RETRIES = 1;
    private const ID_PATTERN = '/^[a-zA-Z0-9_-]{10,100}$/';

    public function __construct(
        private readonly CurlFactory $curlFactory,
        private readonly Json $json,
        private readonly Config $config,
        private readonly Log $log
    ) {
    }

    /**
     * Check that the merchant key and secret key are valid.
     *
     * @throws AmwalNetworkException When Amwal cannot be reached
     */
    public function validateMerchant(?int $websiteId = null): bool
    {
        try {
            $this->request(
                'POST',
                '/api/validate-merchant-api-key/',
                [
                    'api_key' => $this->config->getSecretKey($websiteId),
                    'merchant_id' => $this->config->getMerchantId($websiteId),
                ],
                false,
                $websiteId
            );

            return true;
        } catch (AmwalNetworkException $e) {
            // Not a credentials problem: let the caller report "Amwal unreachable".
            throw $e;
        } catch (AmwalApiException $e) {
            $this->log->warning('Amwal merchant validation failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Ask Amwal what it has registered for this webhook public key: the key's status and
     * fingerprint, the webhook URL and the selected events. Used by the admin "Validate" button.
     *
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    public function getWebhookDetails(string $publicKeyPem, ?int $websiteId = null): array
    {
        return $this->request(
            'POST',
            '/api/webhooks/public-key/',
            ['public_key' => $publicKeyPem],
            true,
            $websiteId
        );
    }

    /**
     * Create a hosted payment link.
     *
     * @param array<string, mixed> $paymentData amount (required), language, description,
     *                                          client_email, client_phone_number, callback_url...
     * @return array{payment_url: string, payment_link_id: ?string, environment: ?string}
     * @throws AmwalApiException
     */
    public function createPayment(array $paymentData, ?int $websiteId = null): array
    {
        $storeId = $this->config->getStoreId($websiteId);
        if ($storeId === '') {
            throw new AmwalApiException('Amwal Store ID is not configured.');
        }

        if (!isset($paymentData['amount']) || !is_numeric($paymentData['amount']) || $paymentData['amount'] <= 0) {
            throw new AmwalApiException('Amount must be a positive number.');
        }

        // POST is never retried: a retry could create a duplicate payment link.
        $response = $this->request(
            'POST',
            '/payment_links/' . rawurlencode($storeId) . '/create',
            $paymentData,
            true,
            $websiteId
        );

        if (empty($response['url'])) {
            throw new AmwalApiException('Invalid response from Amwal: payment url is missing.', 0, $response);
        }

        return [
            'payment_url' => (string)$response['url'],
            'payment_link_id' => $response['payment_link_id'] ?? null,
            'environment' => $response['environment'] ?? null,
        ];
    }

    /**
     * Get the payment link details (used by the return page to verify the payment).
     *
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    public function getPaymentLinkDetails(string $paymentLinkId, ?int $websiteId = null): array
    {
        $this->assertValidId($paymentLinkId);

        return $this->request('GET', '/payment_links/' . $paymentLinkId . '/details', [], true, $websiteId);
    }

    /**
     * Get a single transaction.
     *
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    public function getTransactionDetails(
        string $transactionId,
        ?int $websiteId = null,
        ?string $paymentLinkId = null
    ): array {
        $this->assertValidId($transactionId);

        // Amwal expects the id of the payment link the transaction belongs to in X-Payment-Link-Id.
        $headers = [];
        if ($paymentLinkId !== null && $paymentLinkId !== '') {
            $this->assertValidId($paymentLinkId);
            $headers['X-Payment-Link-Id'] = $paymentLinkId;
        }

        return $this->request('GET', '/transactions/' . $transactionId, [], true, $websiteId, 0, $headers);
    }

    /**
     * Asks Amwal to send the webhook of a transaction again (the endpoint expects an empty JSON object).
     *
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    public function resendWebhook(string $transactionId, ?int $websiteId = null): array
    {
        $this->assertValidId($transactionId);

        return $this->request('POST', '/transactions/' . $transactionId . '/resend_webhook/', new \stdClass(), true, $websiteId);
    }

    /**
     * Refund (fully or partially) a transaction.
     *
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    public function refund(string $transactionId, float $amount, ?int $websiteId = null): array
    {
        $this->assertValidId($transactionId);

        if ($amount <= 0) {
            throw new AmwalApiException('Refund amount must be a positive number.');
        }

        return $this->request(
            'POST',
            '/transactions/refund/' . $transactionId . '/',
            ['refund_amount' => round($amount, 2), 'transaction_id' => $transactionId],
            true,
            $websiteId
        );
    }

    /**
     * @param array<string, mixed>|\stdClass $payload
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    private function request(
        string $method,
        string $path,
        array|\stdClass $payload,
        bool $authenticated,
        ?int $websiteId,
        int $attempt = 0,
        array $extraHeaders = []
    ): array {
        $url = $this->config->getApiUrl($websiteId) . $path;
        $startedAt = microtime(true);

        try {
            $curl = $this->curlFactory->create();
            $curl->setTimeout($method === 'GET' ? self::READ_TIMEOUT : self::TIMEOUT);
            $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
            $curl->setHeaders($this->buildHeaders($authenticated, $websiteId) + $extraHeaders);

            if ($method === 'GET') {
                $curl->get($url);
            } else {
                $curl->post($url, $this->json->serialize($payload));
            }

            $status = (int)$curl->getStatus();
            $body = (string)$curl->getBody();
        } catch (Throwable $e) {
            // Transport failure. Only idempotent reads are retried.
            if ($method === 'GET' && $attempt < self::MAX_READ_RETRIES) {
                usleep(200000 * (2 ** $attempt));

                return $this->request($method, $path, $payload, $authenticated, $websiteId, $attempt + 1, $extraHeaders);
            }

            $this->log->error('Amwal API request failed', [
                'method' => $method,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new AmwalNetworkException('Unable to reach Amwal: ' . $e->getMessage(), 0, [], $e);
        }

        $this->log->debug('Amwal API request', [
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'duration' => round(microtime(true) - $startedAt, 3),
        ]);

        return $this->parseResponse($method, $path, $status, $body);
    }

    /**
     * @return array<string, mixed>
     * @throws AmwalApiException
     */
    private function parseResponse(string $method, string $path, int $status, string $body): array
    {
        try {
            $decoded = $body === '' ? [] : $this->json->unserialize($body);
        } catch (Throwable $e) {
            throw new AmwalApiException('Invalid JSON response from Amwal.', $status, [], $e);
        }

        $decoded = is_array($decoded) ? $decoded : [];

        if ($status >= 400) {
            $message = (string)($decoded['message'] ?? $decoded['error'] ?? $decoded['detail'] ?? 'Unknown error');
            $this->log->{$status >= 500 ? 'error' : 'warning'}('Amwal API error', [
                'method' => $method,
                'path' => $path,
                'status' => $status,
                'message' => $message,
            ]);

            throw new AmwalApiException(sprintf('API error (%d): %s', $status, $message), $status, $decoded);
        }

        return $decoded;
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(bool $authenticated, ?int $websiteId): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        if ($authenticated) {
            $headers['X-Amwal-Key'] = $this->config->getMerchantId($websiteId);
            $headers['Authorization'] = $this->config->getSecretKey($websiteId);
        }

        return $headers;
    }

    private function assertValidId(string $id): void
    {
        if (!preg_match(self::ID_PATTERN, $id)) {
            throw new AmwalApiException('Invalid identifier format.');
        }
    }
}
