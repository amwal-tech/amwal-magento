<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Connection;

use Amwal\Payments\Exception\AmwalNetworkException;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Admin "Test connection" button: checks the saved merchant key and secret key against Amwal.
 */
class Test extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::config';

    public function __construct(
        Context $context,
        private readonly AmwalApiClient $client,
        private readonly JsonFactory $jsonFactory
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $websiteId = (int)$this->getRequest()->getParam('website', 0);

        try {
            $valid = $this->client->validateMerchant($websiteId ?: null);
            $data = [
                'success' => $valid,
                'message' => $valid
                    ? (string)__('Connection successful.')
                    : (string)__('Amwal rejected the merchant key or secret key.'),
            ];
        } catch (AmwalNetworkException) {
            $data = ['success' => false, 'message' => (string)__('Amwal could not be reached. Try again later.')];
        }

        return $this->jsonFactory->create()->setData($data);
    }
}
