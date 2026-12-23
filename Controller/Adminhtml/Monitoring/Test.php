<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Monitoring;

use Amwal\Payments\Model\Monitoring\Sentry;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * "Send test event" in the Advanced settings: sends one event now and reports the result.
 */
class Test extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly Sentry $monitoring
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->monitoring->sendTestEvent();

        return $this->jsonFactory->create()->setData([
            'success' => $result['ok'],
            'message' => (string)__($result['message']),
            'event_id' => $result['event_id'],
        ]);
    }
}
