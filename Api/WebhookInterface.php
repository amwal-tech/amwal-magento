<?php
declare(strict_types=1);

namespace Amwal\Payments\Api;

/**
 * Amwal payment webhook (RSA signed, see Model\Webhook\SignatureVerifier).
 *
 * @api
 */
interface WebhookInterface
{
    /**
     * Process a signed Amwal event. The body is read from the raw request.
     *
     * @return string
     * @throws \Magento\Framework\Webapi\Exception
     */
    public function execute(): string;
}
