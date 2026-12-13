<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Amwal\Payments\Model\Order\PaymentStatus;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\PaymentLink\PaymentLinkCreator;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * "Resume payment": a payment link is single-use and short-lived, so it cannot be opened a second
 * time. This makes a fresh link for the same, still unpaid order. The reference (a 256-bit secret that
 * only the shopper's browser holds) is what proves it is theirs.
 */
class Resume implements HttpPostActionInterface
{
    private const MIN_INTERVAL = 3;
    private const MAX_AGE = 86400;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly CheckoutSession $checkoutSession,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentResource $paymentResource,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly PaymentLinkCreator $creator,
        private readonly PaymentFinalizer $finalizer,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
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

        if (time() - (int)$this->checkoutSession->getAmwalLastResume() < self::MIN_INTERVAL) {
            return $result->setHttpResponseCode(429)->setData(['message' => (string)__('Please wait a moment.')]);
        }
        $this->checkoutSession->setAmwalLastResume(time());

        try {
            $payment = $this->paymentFactory->create();
            $this->paymentResource->loadByReference($payment, $reference);

            $age = time() - (int)strtotime((string)$payment->getCreatedAt() . ' UTC');
            if (!$payment->getId()
                || $payment->getWebsiteId() !== $websiteId
                || $payment->getOrderId()
                || !in_array($payment->getStatus(), [PaymentStatus::Pending, PaymentStatus::Expired], true)
                || $age > self::MAX_AGE
            ) {
                return $result->setHttpResponseCode(410)->setData(['code' => 'gone', 'message' => (string)__('This payment can no longer be resumed.')]);
            }

            // The customer may have paid already (the pop-up was closed before the return page or the webhook was
            // processed): settle that first, and never open a second payment for a cart that is paid.
            if ($this->alreadyPaid($payment)) {
                return $result->setHttpResponseCode(410)->setData(['code' => 'paid', 'message' => (string)__('This payment was already completed.')]);
            }

            $quote = $this->quoteRepository->get($payment->getQuoteId());
            if (!$quote->getIsActive() || !$quote->hasItems() || $quote->getHasError()) {
                return $result->setHttpResponseCode(410)->setData(['code' => 'gone', 'message' => (string)__('This payment can no longer be resumed.')]);
            }

            $mode = $this->config->getQuickCheckoutMode($websiteId);

            return $result->setData([
                'redirect_url' => $this->creator->create($quote, $mode, (string)$payment->getData('entry'), (string)$payment->getData('visit_key')),
                'mode' => $mode,
                'reference' => $this->creator->getLastReference(),
                'complete_url' => $this->creator->getLastCompleteUrl(),
                'total' => round((float)$quote->getGrandTotal(), 2),
                'count' => (int)round((float)$quote->getItemsQty()),
                'expires_in' => $this->config->getLinkExpiryMinutes($websiteId) * 60,
            ]);
        } catch (LocalizedException $e) {
            $data = ['message' => $e->getMessage()];
            if ($this->config->isDebugMode($websiteId) && ($details = AmwalApiException::describe($e)) !== null) {
                $data['debug'] = $details;
            }

            return $result->setHttpResponseCode(400)->setData($data);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Resuming a payment failed');

            return $result->setHttpResponseCode(500)
                ->setData(['message' => (string)__('Unable to resume the payment. Please try again.')]);
        }
    }

    /**
     * Amwal being unreachable is not a reason to block the customer: a new link is then refused by Amwal itself.
     */
    private function alreadyPaid(\Amwal\Payments\Model\Payment $payment): bool
    {
        try {
            return $this->finalizer->finalizeIfPaid($payment) !== null;
        } catch (Throwable $e) {
            $this->log->exception($e, 'Checking the payment before resuming failed');

            return false;
        }
    }
}
