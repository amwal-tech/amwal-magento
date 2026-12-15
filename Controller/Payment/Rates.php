<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\QuickCheckout\QuickQuoteBuilder;
use Amwal\Payments\Model\Security\RateLimiter;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Throwable;

/**
 * Shipping methods for the product page "Buy now" form: what Magento would offer for this product and
 * address. Nothing is saved; the shopper's cart is not touched.
 */
class Rates implements HttpPostActionInterface
{
    private const MIN_INTERVAL = 1;
    private const MAX_PER_MINUTE = 60;
    private const MAX_COUPON_MISSES = 20;

    public function __construct(
        private readonly RequestInterface $request,
        private readonly CheckoutSession $checkoutSession,
        private readonly QuickQuoteBuilder $builder,
        private readonly Config $config,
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
        $post = (array)$this->request->getPostValue();
        $cart = !empty($post['cart']);

        if (!$this->config->isQuickCheckoutEnabled($websiteId)
            || ($cart && !$this->config->isQuickCheckoutCartEnabled($websiteId))
        ) {
            return $result->setHttpResponseCode(404)->setData(['message' => (string)__('Not available.')]);
        }

        // By address too: the limits kept in the session do not stop a script that drops its cookie each time.
        if ($this->limiter->blocked('rates', self::MAX_PER_MINUTE, 60)) {
            return $result->setHttpResponseCode(429)->setData(['message' => (string)__('Please wait a moment.')]);
        }
        $this->limiter->hit('rates', 60);

        $coupon = trim((string)($post['coupon'] ?? ''));

        if (!empty($post['summary_only'])) {
            try {
                $quote = $cart
                    ? $this->builder->cartQuote()
                    : $this->builder->build((int)($post['product'] ?? 0), (float)($post['qty'] ?? 1), $post, null, false);

                $couponInfo = $this->tryCoupon($quote, $coupon);
                // Without a code nothing has collected the totals yet, so the automatic discounts would be missing.
                // Magento only applies a cart rule to addresses that exist, and a quote that has no address yet (the
                // form has not been filled in) has none: make both exist, as applying a code does.
                $quote->getBillingAddress();
                $quote->getShippingAddress();
                $quote->setTotalsCollectedFlag(false)->collectTotals();

                return $result->setData(['summary' => $this->builder->summary($quote)] + $couponInfo);
            } catch (LocalizedException $e) {
                return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
            }
        }

        if (time() - (int)$this->checkoutSession->getAmwalLastRates() < self::MIN_INTERVAL) {
            return $result->setHttpResponseCode(429)->setData(['message' => (string)__('Please wait a moment.')]);
        }
        $this->checkoutSession->setAmwalLastRates(time());

        try {
            $address = isset($post['address']) && is_array($post['address']) ? $post['address'] : null;
            $quote = $cart
                ? $this->builder->fromCart($address)
                : $this->builder->build((int)($post['product'] ?? 0), (float)($post['qty'] ?? 1), $post, $address);

            $couponInfo = $this->tryCoupon($quote, $coupon);

            return $result->setData([
                'virtual' => $quote->isVirtual(),
                'rates' => $this->builder->rates($quote),
                'summary' => $this->builder->summary($quote),
            ] + $couponInfo);
        } catch (LocalizedException $e) {
            return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
        } catch (Throwable) {
            return $result->setHttpResponseCode(500)
                ->setData(['message' => (string)__('Unable to load the shipping methods. Please try again.')]);
        }
    }

    /**
     * A discount code never blocks the rest of the page: a bad one is reported and left out. Wrong guesses
     * are limited per visit so codes cannot be tried in bulk.
     *
     * @return array{coupon?: string, coupon_error?: string}
     */
    private function tryCoupon(\Magento\Quote\Model\Quote $quote, string $code): array
    {
        if ($code === '') {
            return [];
        }

        if ($this->limiter->blocked('coupon_miss', self::MAX_COUPON_MISSES, 600)) {
            return ['coupon_error' => (string)__('Too many attempts. Please try again in a few minutes.')];
        }

        $tries = (array)$this->checkoutSession->getAmwalCouponTries();
        if (($tries['since'] ?? 0) < time() - 600) {
            $tries = ['since' => time(), 'count' => 0];
        }
        if ((int)$tries['count'] >= 8) {
            return ['coupon_error' => (string)__('Too many attempts. Please try again in a few minutes.')];
        }

        try {
            $this->builder->applyCoupon($quote, $code);
        } catch (LocalizedException $e) {
            $this->limiter->hit('coupon_miss', 600);
            $tries['count'] = (int)$tries['count'] + 1;
            $this->checkoutSession->setAmwalCouponTries($tries);

            return ['coupon_error' => $e->getMessage()];
        }

        return ['coupon' => $code];
    }
}
