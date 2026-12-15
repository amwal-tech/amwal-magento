<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Amwal\Payments\Model\Order\PaymentStatus;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\PaymentLink\PaymentLinkCreator;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Amwal\Payments\Model\Security\RateLimiter;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * The address a merchant sends to a shopper who left without paying (WhatsApp, a message). Payment
 * links live only minutes, so the message carries this store address instead: opening it makes a fresh
 * link for the same unpaid cart and goes straight to Amwal. The reference (a 256-bit secret in the
 * shopper's own message) is what proves it is theirs.
 */
class Revive implements HttpGetActionInterface
{
    private const MAX_AGE = 604800;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentResource $paymentResource,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly PaymentLinkCreator $creator,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messages,
        private readonly Log $log,
        private readonly PaymentFinalizer $finalizer,
        private readonly RateLimiter $limiter
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $redirect = $this->redirectFactory->create();
        $websiteId = (int)$this->storeManager->getStore()->getWebsiteId();
        $reference = (string)$this->request->getParam('reference');

        if (!$this->config->isQuickCheckoutEnabled($websiteId) || !preg_match('/^[a-f0-9]{64}$/', $reference)) {
            return $redirect->setPath('checkout/cart');
        }

        // Opening this address makes a payment link, and mail or chat apps open addresses on their own to make
        // a preview: not more than a few per address and minute.
        if ($this->limiter->blocked('revive', 10, 60)) {
            return $this->gone($redirect);
        }
        $this->limiter->hit('revive', 60);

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
                return $this->gone($redirect);
            }

            // The shopper may have paid already (the pop-up was closed before the return page or the webhook was
            // processed): settle that first, and never open a second payment for a cart that is paid.
            if ($this->alreadyPaid($payment)) {
                $this->messages->addNoticeMessage((string)__('Your payment was received. Your order is being confirmed.'));

                return $redirect->setPath('checkout/cart');
            }

            $quote = $this->quoteRepository->get($payment->getQuoteId());
            if (!$quote->getIsActive() || !$quote->hasItems() || $quote->getHasError()) {
                return $this->gone($redirect);
            }

            $url = $this->creator->create(
                $quote,
                Config::MODE_REDIRECT,
                (string)$payment->getData('entry'),
                (string)$payment->getData('visit_key')
            );

            return $redirect->setUrl($url);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Reopening an unpaid payment failed');

            return $this->gone($redirect);
        }
    }

    /**
     * Amwal being unreachable is not a reason to block the shopper: a new link is then refused by Amwal itself.
     */
    private function alreadyPaid(\Amwal\Payments\Model\Payment $payment): bool
    {
        try {
            return $this->finalizer->finalizeIfPaid($payment) !== null;
        } catch (Throwable $e) {
            $this->log->exception($e, 'Checking the payment before reopening failed');

            return false;
        }
    }

    private function gone($redirect)
    {
        $this->messages->addNoticeMessage((string)__('This payment can no longer be reopened. Please add the items to your cart again.'));

        return $redirect->setPath('checkout/cart');
    }
}
