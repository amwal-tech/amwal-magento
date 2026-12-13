<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Model\QuickCheckout\Otp\OtpService;
use Amwal\Payments\Model\Security\RateLimiter;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Phone verification for the guest "Buy now" form: `action=status` tells whether this phone is already
 * verified, `action=send` delivers a code, `action=verify` checks it. The result is only remembered in the shopper's own session.
 */
class Otp implements HttpPostActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly OtpService $otp,
        private readonly StoreManagerInterface $storeManager,
        private readonly JsonFactory $jsonFactory,
        private readonly RateLimiter $limiter
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $result = $this->jsonFactory->create();
        $websiteId = (int)$this->storeManager->getStore()->getWebsiteId();

        if (!$this->otp->isEnabled($websiteId)) {
            return $result->setHttpResponseCode(404)->setData(['message' => (string)__('Not available.')]);
        }

        try {
            $phone = (string)$this->request->getParam('telephone');

            if ($this->request->getParam('action') === 'status') {
                return $result->setData(['verified' => $this->otp->isVerified($phone)]);
            }

            if ($this->request->getParam('action') === 'verify') {
                $this->otp->verify($phone, (string)$this->request->getParam('code'));

                return $result->setData(['verified' => true]);
            }

            // A code is an SMS that costs money and reaches a third person: limited by address as well as by session.
            if ($this->limiter->blocked('otp_send', 5, 600)) {
                throw new LocalizedException(__('Please wait a moment before asking for another code.'));
            }
            $this->limiter->hit('otp_send', 600);

            return $result->setData(['length' => $this->otp->send($phone, $websiteId)]);
        } catch (LocalizedException $e) {
            return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
        } catch (Throwable) {
            return $result->setHttpResponseCode(500)
                ->setData(['message' => (string)__('Something went wrong. Please try again.')]);
        }
    }
}
