<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Webhook;

use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Security\RateLimiter;
use Magento\Framework\App\ResourceConnection;
use Throwable;

/**
 * One row per received webhook in amwal_webhook_log (the V1 table, same columns), so a merchant can
 * see why a payment did not complete. Unlike V1 it stores only a small summary of the payload,
 * not the whole body (which contains customer names).
 */
class WebhookLog
{
    private const MAX_UNSIGNED_PER_MINUTE = 30;
    private const SUMMARY_FIELDS = ['id', 'payment_link_id', 'status', 'amount'];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Log $log,
        private readonly RateLimiter $limiter
    ) {
    }

    /**
     * Never throws: logging must not change the webhook's response.
     *
     * @param array<string, mixed> $data The "data" object of the webhook
     */
    public function record(
        string $eventType,
        array $data,
        ?string $apiKeyFingerprint,
        bool $signatureVerified,
        ?string $transactionId,
        ?string $incrementId,
        bool $success,
        string $message
    ): void {
        // Anyone can post to the public webhook address: what is not signed is only logged up to a small
        // number of rows per address and minute, so junk cannot fill the table.
        if (!$signatureVerified) {
            if ($this->limiter->blocked('webhook_log_unsigned', self::MAX_UNSIGNED_PER_MINUTE, 60)) {
                return;
            }
            $this->limiter->hit('webhook_log_unsigned', 60);
        }

        try {
            $summary = array_intersect_key($data, array_flip(self::SUMMARY_FIELDS));

            $this->resource->getConnection()->insert($this->resource->getTableName('amwal_webhook_log'), [
                'event_type' => mb_substr($eventType !== '' ? $eventType : 'unknown', 0, 255),
                'payload' => json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                // Only a short hash of the header: the value itself may be a key and does not belong in the database.
                'api_key_fingerprint' => $apiKeyFingerprint === null || $apiKeyFingerprint === ''
                    ? null
                    : substr(hash('sha256', $apiKeyFingerprint), 0, 16),
                'signature_verified' => (int)$signatureVerified,
                'order_id' => $transactionId,
                'magento_order_id' => $incrementId,
                'success' => (int)$success,
                'message' => mb_substr($message, 0, 500),
            ]);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Unable to write the Amwal webhook log');
        }
    }
}
