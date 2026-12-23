<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\PaymentLink\PaymentLinkCreator;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

/**
 * Storefront "Pay with Amwal" action. POST only (Magento's form key / CSRF check applies), and the
 * quote always comes from the customer's own checkout session, never from the request.
 */
class Create implements HttpPostActionInterface
{
    /** Minimum seconds between two payment links for the same session (cheap rate limit). */
    private const MIN_INTERVAL = 3;

    public function __construct(
        private readonly CheckoutSession $checkoutSession,
        private readonly PaymentLinkCreator $creator,
        private readonly Config $config,
        private readonly JsonFactory $jsonFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        $result = $this->jsonFactory->create();

        $last = (int)$this->checkoutSession->getAmwalLastCreate();
        if (time() - $last < self::MIN_INTERVAL) {
            return $result->setHttpResponseCode(429)->setData(['message' => (string)__('Please wait a moment.')]);
        }
        $this->checkoutSession->setAmwalLastCreate(time());

        try {
            $quote = $this->checkoutSession->getQuote();
            $quote->collectTotals();

            return $result->setData([
                'redirect_url' => $this->creator->create($quote),
                // Decided by the admin setting, never by the request.
                'mode' => $this->config->getCheckoutMode((int)$quote->getStore()->getWebsiteId()),
            ]);
        } catch (LocalizedException $e) {
            return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
        } catch (Throwable) {
            return $result->setHttpResponseCode(500)
                ->setData(['message' => (string)__('Unable to start the payment. Please try again.')]);
        }
    }
}
