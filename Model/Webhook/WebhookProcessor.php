<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Webhook;

use Amwal\Payments\Api\WebhookInterface;
use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\FinalizeStatus;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\Rest\Request;

/**
 * Handles Amwal webhooks. The payload is never trusted for business data: it is only used to find
 * our payment row (cheap DB lookup), to pick that website's public key for the signature check,
 * and to know which transaction to re-fetch from Amwal. Amwal is only called after the signature
 * has been verified, so unsigned traffic cannot trigger outbound API calls. (V1 logged a failed
 * signature but still processed the event; V2 rejects it.)
 *
 * Response codes: 401 bad signature (no retry), 200 handled (paid, refunded, failed, review),
 * 503 retry later (pending, refund in progress, Amwal unreachable). Every webhook is recorded in
 * amwal_webhook_log with its outcome.
 */
class WebhookProcessor implements WebhookInterface
{
    /** Not defined by Magento's Webapi exception; Amwal retries on any 5xx. */
    private const HTTP_SERVICE_UNAVAILABLE = 503;

    private const EVENT_LINK_EXPIRED = 'payment_link.expired';

    public function __construct(
        private readonly Request $request,
        private readonly SignatureVerifier $verifier,
        private readonly PublicKeyNormalizer $keys,
        private readonly PaymentFinalizer $finalizer,
        private readonly WebhookLog $webhookLog,
        private readonly Config $config,
        private readonly Log $log
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(): string
    {
        $body = (string)$this->request->getContent();
        $envelope = json_decode($body, true);
        $data = is_array($envelope) && is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        $state = ['verified' => false, 'increment_id' => null];

        try {
            $outcome = $this->process($body, $envelope, $data, $state);
            $this->record($envelope, $data, $state, true, $outcome);

            return $outcome;
        } catch (WebapiException $e) {
            $this->record($envelope, $data, $state, false, $e->getMessage() . ' (HTTP ' . $e->getHttpCode() . ')');

            throw $e;
        }
    }

    /**
     * @param mixed $envelope
     * @param array<string, mixed> $data
     * @param array{verified: bool, increment_id: ?string} $state
     * @throws WebapiException
     */
    private function process(string $body, mixed $envelope, array $data, array &$state): string
    {
        if (!is_array($envelope)) {
            throw new WebapiException(__('Invalid payload.'), 0, WebapiException::HTTP_BAD_REQUEST);
        }

        if (($envelope['event_type'] ?? '') === self::EVENT_LINK_EXPIRED) {
            return $this->processExpired($body, $data, $state);
        }

        $transactionId = (string)($data['id'] ?? '');
        $paymentLinkId = (string)($data['payment_link_id'] ?? '');

        // Amwal sends every event of the merchant key, including ones not created by a payment link
        // (other integrations, V1 orders in flight). Acknowledge them so they are not retried.
        if ($transactionId === '' || $paymentLinkId === '') {
            return 'ignored: not a payment link event';
        }

        $payment = $this->finalizer->locate(null, $paymentLinkId);
        if ($payment === null) {
            // Not ours (or not created yet): acknowledge so Amwal does not retry forever.
            return 'ignored: unknown payment link';
        }
        $state['increment_id'] = $payment->getIncrementId();

        $websiteId = $payment->getWebsiteId();
        $publicKey = $this->keys->unwrap(trim($this->config->getWebhookPublicKey($websiteId)));
        if ($publicKey === '') {
            $this->log->error('Amwal webhook rejected: no webhook public key configured', [
                'website_id' => $websiteId,
            ]);

            throw new WebapiException(__('Invalid signature.'), 0, WebapiException::HTTP_UNAUTHORIZED);
        }

        $state['verified'] = $this->verifier->verify(
            $body,
            (string)$this->request->getHeader('X-Signature'),
            $publicKey
        );

        if (!$state['verified']) {
            $this->log->notify('Amwal webhook signature rejected', ['payment_link_id' => $paymentLinkId]);

            throw new WebapiException(__('Invalid signature.'), 0, WebapiException::HTTP_UNAUTHORIZED);
        }

        try {
            $result = $this->finalizer->finalize($transactionId, null, $paymentLinkId);
        } catch (AmwalApiException) {
            throw new WebapiException(__('Try again later.'), 0, self::HTTP_SERVICE_UNAVAILABLE);
        }

        // Pending means another request is working on it or Amwal is still processing: retry.
        if ($result->status === FinalizeStatus::Pending) {
            throw new WebapiException(__('Try again later.'), 0, self::HTTP_SERVICE_UNAVAILABLE);
        }

        return $result->status->value;
    }

    /**
     * payment_link.expired carries no transaction, only the link. Whatever it says is checked with
     * Amwal (see PaymentFinalizer::expire), so the signature is recorded but does not decide: the
     * documented signing input for this event differs from the order events.
     *
     * @param array<string, mixed> $data
     * @param array{verified: bool, increment_id: ?string} $state
     * @throws WebapiException
     */
    private function processExpired(string $body, array $data, array &$state): string
    {
        $paymentLinkId = (string)($data['payment_link_id'] ?? '');
        if ($paymentLinkId === '') {
            return 'ignored: not a payment link event';
        }

        $payment = $this->finalizer->locate(null, $paymentLinkId);
        if ($payment === null) {
            return 'ignored: unknown payment link';
        }
        $state['increment_id'] = $payment->getIncrementId();

        $publicKey = $this->keys->unwrap(trim($this->config->getWebhookPublicKey($payment->getWebsiteId())));
        $state['verified'] = $publicKey !== ''
            && $this->verifier->verify($body, (string)$this->request->getHeader('X-Signature'), $publicKey);

        try {
            return $this->finalizer->expire($paymentLinkId);
        } catch (AmwalApiException) {
            throw new WebapiException(__('Try again later.'), 0, self::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * @param mixed $envelope
     * @param array<string, mixed> $data
     * @param array{verified: bool, increment_id: ?string} $state
     */
    private function record(mixed $envelope, array $data, array $state, bool $success, string $message): void
    {
        $apiKey = $this->request->getHeader('X-API-Key');

        $this->webhookLog->record(
            is_array($envelope) ? (string)($envelope['event_type'] ?? '') : '',
            $data,
            $apiKey === false ? null : (string)$apiKey,
            $state['verified'],
            isset($data['id']) ? (string)$data['id'] : null,
            $state['increment_id'],
            $success,
            $message
        );
    }
}
