<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Order;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\OrderPlacer;
use Amwal\Payments\Model\Webhook\WebhookLog;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Asks Amwal to send the webhook of the order's transaction again. The secret key stays on the
 * server; the action is recorded in the webhook log with the admin user's name.
 */
class ResendWebhook extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly OrderRepositoryInterface $orders,
        private readonly AmwalApiClient $client,
        private readonly WebhookLog $webhookLog
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();

        try {
            $order = $this->orders->get((int)$this->getRequest()->getParam('order_id'));
        } catch (\Exception) {
            return $result->setData(['success' => false, 'message' => (string)__('Order not found.')]);
        }

        $payment = $order->getPayment();
        $transactionId = (string)$payment?->getAdditionalInformation(OrderPlacer::INFO_TRANSACTION_ID);

        if (!in_array($payment?->getMethod(), [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true)
            || $transactionId === ''
        ) {
            return $result->setData(['success' => false, 'message' => (string)__('This is not an Amwal payment.')]);
        }

        $admin = (string)$this->_auth->getUser()?->getUserName();

        try {
            $this->client->resendWebhook($transactionId, (int)$order->getStore()->getWebsiteId());
            $this->record($transactionId, (string)$order->getIncrementId(), true, 'Webhook resend requested by ' . $admin);

            return $result->setData([
                'success' => true,
                'message' => (string)__('Amwal was asked to resend the webhook. It should arrive in a few seconds.'),
            ]);
        } catch (AmwalApiException $e) {
            $this->record($transactionId, (string)$order->getIncrementId(), false, 'Webhook resend by ' . $admin . ' failed: ' . $e->getMessage());

            return $result->setData(['success' => false, 'message' => (string)__('Failed to resend the webhook: %1', $e->getMessage())]);
        }
    }

    private function record(string $transactionId, string $incrementId, bool $success, string $message): void
    {
        $this->webhookLog->record('webhook.resend', ['id' => $transactionId], null, true, $transactionId, $incrementId, $success, $message);
    }
}
