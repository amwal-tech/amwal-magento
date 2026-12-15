<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Webhook;

use Amwal\Payments\Exception\AmwalNetworkException;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Webhook\PublicKeyNormalizer;
use Amwal\Payments\Model\Webhook\WebhookDiagnostics;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;

/**
 * Admin "Validate & sync" button for the webhook key. Cleans the pasted key and asks Amwal what it
 * has registered for it. Nothing is saved here: the cleaned key goes back into the field and is
 * stored by the normal "Save Config".
 */
class Validate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::config';

    public function __construct(
        Context $context,
        private readonly PublicKeyNormalizer $normalizer,
        private readonly WebhookDiagnostics $diagnostics,
        private readonly Config $config,
        private readonly JsonFactory $jsonFactory
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $websiteId = (int)$this->getRequest()->getParam('website', 0) ?: null;

        try {
            $key = trim((string)$this->getRequest()->getParam('public_key'));
            if ($key === '') {
                $key = $this->normalizer->unwrap(trim($this->config->getWebhookPublicKey($websiteId)));
            }

            if ($key === '') {
                throw new LocalizedException(
                    __('Paste the RSA public key from the Amwal Merchant Portal into the Webhook Public Key field first.')
                );
            }

            $pem = $this->normalizer->normalize($key);
            $report = $this->diagnostics->check($pem, $websiteId);

            $data = ['success' => true, 'formatted_public_key' => $pem] + $report + [
                'message' => $report['warnings'] === []
                    ? (string)__('Key valid. URL, events and environment match what Amwal has registered.')
                    : (string)__('Key valid, but please review the warnings.'),
            ];
        } catch (LocalizedException $e) {
            $data = ['success' => false, 'message' => $e->getMessage()];
        } catch (AmwalNetworkException) {
            $data = ['success' => false, 'message' => (string)__('Amwal could not be reached. Try again later.')];
        }

        return $this->jsonFactory->create()->setData($data);
    }
}
