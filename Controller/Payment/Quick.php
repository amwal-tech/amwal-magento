<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\PaymentLink\PaymentLinkCreator;
use Amwal\Payments\Model\QuickCheckout\Otp\OtpService;
use Amwal\Payments\Model\QuickCheckout\QuickQuoteBuilder;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Product page "Buy now with Amwal". POST only (form key applies). The product, quantity and options
 * come from the product form but are only ever used to rebuild an isolated quote on the server; the
 * price, shipping and total are always Magento's. The shopper's own cart is not touched.
 */
class Quick implements HttpPostActionInterface
{
    private const MIN_INTERVAL = 3;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly CheckoutSession $checkoutSession,
        private readonly QuickQuoteBuilder $builder,
        private readonly PaymentLinkCreator $creator,
        private readonly Config $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly OtpService $otp,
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

        $post = (array)$this->request->getPostValue();
        $cart = !empty($post['cart']);

        if (!$this->config->isQuickCheckoutEnabled($websiteId)
            || ($cart && !$this->config->isQuickCheckoutCartEnabled($websiteId))
        ) {
            return $result->setHttpResponseCode(404)->setData(['message' => (string)__('Not available.')]);
        }

        try {
            $address = isset($post['address']) && is_array($post['address']) ? $post['address'] : null;

            // A logged-in shopper with a saved address needs no form; otherwise the form must be sent.
            // This is only a question, so it does not count towards the rate limit: the form opens and
            // the shopper may pay a moment later.
            if ($address === null && !$this->builder->hasSavedAddress()) {
                return $result->setHttpResponseCode(422)->setData(['code' => 'address_required']);
            }

            if (time() - (int)$this->checkoutSession->getAmwalLastQuick() < self::MIN_INTERVAL) {
                return $result->setHttpResponseCode(429)->setData(['message' => (string)__('Please wait a moment.')]);
            }
            $this->checkoutSession->setAmwalLastQuick(time());

            // A guest's phone must have been confirmed in this session when verification is on.
            if ($address !== null && $this->otp->isEnabled($websiteId)
                && !$this->otp->isVerified((string)($address['telephone'] ?? ''))
            ) {
                return $result->setHttpResponseCode(403)->setData([
                    'code' => 'otp_required',
                    'message' => (string)__('Please verify your phone number first.'),
                ]);
            }

            // A problem here is about what the shopper entered (address, discount code, shipping), so the
            // browser shows it next to the form. Anything after this point is a payment-service problem.
            try {
                $quote = $cart
                    ? $this->builder->fromCart($address)
                    : $this->builder->build((int)($post['product'] ?? 0), (float)($post['qty'] ?? 1), $post, $address);
                $coupon = trim((string)($post['coupon'] ?? ''));
                if ($coupon !== '') {
                    $this->builder->applyCoupon($quote, $coupon);
                }
                $method = ($post['method'] ?? '') === 'installments'
                    ? Config::METHOD_BANK_INSTALLMENTS
                    : Config::METHOD_CODE;
                $shipping = isset($post['shipping_method']) ? (string)$post['shipping_method'] : null;
                $quote = $this->builder->finalize($quote, $shipping, $method);
            } catch (LocalizedException $e) {
                return $result->setHttpResponseCode(400)
                    ->setData(['code' => 'invalid_input', 'message' => $e->getMessage()]);
            }

            // What the shopper saw must be what is charged. When the pop-up tells us the total it showed and
            // the store's real total is different, nothing is created: the pop-up shows the real total and
            // the shopper confirms it. Checked before the payment link exists.
            $expected = trim((string)($post['expected_total'] ?? ''));
            $actual = round((float)$quote->getGrandTotal(), 2);
            if ($expected !== '' && is_numeric($expected) && abs((float)$expected - $actual) >= 0.005) {
                return $result->setHttpResponseCode(409)->setData([
                    'code' => 'amount_changed',
                    'total' => $actual,
                    'message' => (string)__('The order total changed. Please review it and confirm.'),
                ]);
            }

            // Decided by the admin setting, never by the request. The return page needs to know it runs
            // inside the pop-up, so the same mode goes into the callback URL.
            $displayMode = $this->config->getQuickCheckoutMode($websiteId);

            return $result->setData([
                'redirect_url' => $this->creator->create($quote, $displayMode, (string)($post['entry'] ?? ''), (string)($post['visit'] ?? '')),
                'mode' => $displayMode,
                'reference' => $this->creator->getLastReference(),
                'complete_url' => $this->creator->getLastCompleteUrl(),
                // For the "still waiting" reminders in the browser: the link is fixed, so these are too.
                'total' => round((float)$quote->getGrandTotal(), 2),
                'count' => (int)round((float)$quote->getItemsQty()),
                'expires_in' => $this->config->getLinkExpiryMinutes($websiteId) * 60,
            ]);
        } catch (LocalizedException $e) {
            $data = ['code' => 'service', 'message' => $e->getMessage()];
            // Only with the admin's debug mode: what Amwal answered, for the browser console.
            if ($this->config->isDebugMode($websiteId) && ($details = AmwalApiException::describe($e)) !== null) {
                $data['debug'] = $details;
            }

            return $result->setHttpResponseCode(502)->setData($data);
        } catch (Throwable $e) {
            $this->log->exception($e, 'Quick checkout failed');

            return $result->setHttpResponseCode(500)
                ->setData(['message' => (string)__('Unable to start the payment. Please try again.')]);
        }
    }
}
