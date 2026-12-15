<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Adminhtml\Order;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\FinalizeStatus;
use Amwal\Payments\Model\Order\OrderPlacer;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * "Update Order Status" on the order's Amwal tab: runs the same idempotent finalizer as the return
 * page and the webhook against what Amwal reports now (completes a missed payment, syncs a refund).
 */
class Sync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Amwal_Payments::config';

    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly OrderRepositoryInterface $orders,
        private readonly PaymentFinalizer $finalizer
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
        $linkId = (string)$payment?->getAdditionalInformation(OrderPlacer::INFO_PAYMENT_LINK_ID);

        if (!in_array($payment?->getMethod(), [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true)
            || $transactionId === ''
        ) {
            return $result->setData(['success' => false, 'message' => (string)__('This is not an Amwal payment.')]);
        }

        try {
            $outcome = $this->finalizer->finalize($transactionId, null, $linkId !== '' ? $linkId : null, 'admin');
        } catch (AmwalApiException $e) {
            return $result->setData(['success' => false, 'message' => (string)__('Amwal could not be reached: %1', $e->getMessage())]);
        }

        [$success, $message] = match ($outcome->status) {
            FinalizeStatus::Paid => [true, __('The order is in sync with Amwal.')],
            FinalizeStatus::Refunded => [true, __('The refund was synced from Amwal.')],
            FinalizeStatus::Pending => [false, __('The payment is still pending at Amwal.')],
            FinalizeStatus::Review => [false, __('This payment needs manual review: %1', $outcome->message)],
            FinalizeStatus::Failed => [false, __('Amwal reports this payment as not successful.')],
        };

        return $result->setData(['success' => $success, 'message' => (string)$message]);
    }
}
