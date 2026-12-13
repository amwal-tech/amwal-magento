<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\FinalizeStatus;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Amwal\Payments\Model\Order\PaymentStatus;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Amwal\Payments\Model\Security\RateLimiter;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * "Was it paid?" for the reminder: a shopper who paid on Amwal's page and then reloaded the store page before
 * the return page or the webhook got through would otherwise keep seeing "Your payment is waiting" with no
 * order. The same idempotent finalizer settles it (Amwal is asked; the browser's word counts for nothing).
 * The reference, a 256-bit secret only that browser holds, is what proves the payment is theirs.
 */
class Status implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentResource $paymentResource,
        private readonly PaymentFinalizer $finalizer,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly RateLimiter $limiter,
        private readonly Log $log,
        private readonly JsonFactory $jsonFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $result = $this->jsonFactory->create();
        $websiteId = (int)$this->storeManager->getStore()->getWebsiteId();
        $reference = (string)$this->request->getParam('reference');

        if (!$this->config->isResumeEnabled($websiteId) || !preg_match('/^[a-f0-9]{64}$/', $reference)) {
            return $result->setHttpResponseCode(404)->setData(['message' => (string)__('Not available.')]);
        }
        if ($this->limiter->blocked('status', 20, 60)) {
            return $result->setHttpResponseCode(429)->setData(['message' => (string)__('Please wait a moment.')]);
        }
        $this->limiter->hit('status', 60);

        $payment = $this->paymentFactory->create();
        $this->paymentResource->loadByReference($payment, $reference);
        if (!$payment->getId() || $payment->getWebsiteId() !== $websiteId) {
            return $result->setData(['state' => 'gone']);
        }

        if ($payment->getStatus() === PaymentStatus::Paid || $payment->getStatus() === PaymentStatus::Refunded) {
            return $result->setData(['state' => 'paid']);
        }
        if ($payment->getStatus() === PaymentStatus::Review) {
            return $result->setData(['state' => 'review']);
        }

        try {
            $outcome = $this->finalizer->finalizeIfPaid($payment);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Checking a payment from the reminder failed');

            return $result->setData(['state' => 'waiting']);
        }

        return $result->setData(['state' => match ($outcome?->status) {
            FinalizeStatus::Paid, FinalizeStatus::Refunded => 'paid',
            FinalizeStatus::Review => 'review',
            null => 'waiting',
            default => 'waiting',
        }]);
    }
}
