<?php
declare(strict_types=1);

namespace Amwal\Payments\Controller\Payment;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\FinalizeStatus;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;

/**
 * The page Amwal sends the customer back to (the "final check"). Query parameters are only used
 * to find our payment row and the transaction; the outcome comes from Amwal's API response.
 *
 * In pop-up mode this page loads inside the payment iframe, so instead of redirecting it renders
 * a tiny page that moves the top window to the destination. The destination is always one of our
 * own fixed paths, never taken from the request.
 */
class Complete implements HttpGetActionInterface
{
    private const TOKEN_PATTERN = '/^[a-zA-Z0-9_-]{10,100}$/';
    private const PATH_SUCCESS = 'checkout/onepage/success';
    private const PATH_CART = 'checkout/cart';

    public function __construct(
        private readonly RequestInterface $request,
        private readonly PaymentFinalizer $finalizer,
        private readonly CheckoutSession $checkoutSession,
        private readonly RedirectFactory $redirectFactory,
        private readonly RawFactory $rawFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly Repository $assetRepository,
        private readonly ManagerInterface $messages
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute()
    {
        if ($this->request->getParam('mode') === Config::MODE_MODAL) {
            // Inside the payment iframe the store session cookie is not available (third-party
            // context), so nothing saved here would reach the shopper's own window. Instead the top
            // window is sent to this same page, where finalizing and the session both work.
            $reference = (string)$this->request->getParam('reference');
            $transactionId = (string)($this->request->getParam('transaction_id') ?: $this->request->getParam('id'));
            if (preg_match(self::TOKEN_PATTERN, $reference) && preg_match(self::TOKEN_PATTERN, $transactionId)) {
                return $this->breakOut($this->urlBuilder->getUrl('amwal/payment/complete', [
                    '_secure' => true,
                    '_query' => ['reference' => $reference, 'transaction_id' => $transactionId],
                ]));
            }

            // No payment came back (the shopper pressed Close on Amwal's page): only close the pop-up, so the
            // shopper stays on the page they started from instead of landing on an empty cart.
            return $this->breakOut($this->urlBuilder->getUrl('amwal/payment/complete', ['_secure' => true]), true);
        }

        $path = $this->resolvePath();

        return $this->redirectFactory->create()->setPath($path);
    }

    /**
     * Finalizes the payment and returns the path to send the customer to (messages are queued).
     */
    private function resolvePath(): string
    {
        $reference = (string)$this->request->getParam('reference');
        $transactionId = (string)($this->request->getParam('transaction_id') ?: $this->request->getParam('id'));

        if (!preg_match(self::TOKEN_PATTERN, $reference) || !preg_match(self::TOKEN_PATTERN, $transactionId)) {
            return $this->toCart((string)__('We could not verify your payment.'), true);
        }

        try {
            $result = $this->finalizer->finalize($transactionId, $reference);
        } catch (AmwalApiException) {
            return $this->toCart(
                (string)__('We could not confirm your payment yet. If you were charged, your order will be created shortly.'),
                false
            );
        }

        switch ($result->status) {
            case FinalizeStatus::Paid:
                $order = $result->order;
                $this->checkoutSession
                    ->setLastQuoteId($order->getQuoteId())
                    ->setLastSuccessQuoteId($order->getQuoteId())
                    ->setLastOrderId($order->getEntityId())
                    ->setLastRealOrderId($order->getIncrementId())
                    ->setLastOrderStatus($order->getStatus());

                return self::PATH_SUCCESS;
            case FinalizeStatus::Refunded:
                return $this->toCart((string)__('This payment was refunded.'), true);
            case FinalizeStatus::Pending:
                return $this->toCart(
                    (string)__('Your payment is being processed. You will receive an email once the order is confirmed.'),
                    false
                );
            case FinalizeStatus::Review:
                // The message is for admins; customers only get a generic one.
                return $this->toCart(
                    (string)__('We received your payment and are verifying your order. Our team will contact you shortly.'),
                    false
                );
            default:
                return $this->toCart((string)__('The payment was not completed. Please try again.'), true);
        }
    }

    private function toCart(string $message, bool $error): string
    {
        $error ? $this->messages->addErrorMessage($message) : $this->messages->addNoticeMessage($message);

        return self::PATH_CART;
    }

    /**
     * Leaves the payment iframe. Uses a script file (not inline) so a strict CSP does not block it.
     */
    private function breakOut(string $url, bool $closeOnly = false)
    {
        $escaped = htmlspecialchars($url, ENT_QUOTES);
        $script = htmlspecialchars($this->assetRepository->getUrl('Amwal_Payments::js/breakout.js'), ENT_QUOTES);

        $result = $this->rawFactory->create()->setContents(
            '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Amwal</title>'
            . '<script src="' . $script . '" data-url="' . $escaped . '"' . ($closeOnly ? ' data-close' : '') . '></script></head>'
            . '<body><noscript><a href="' . $escaped . '" target="_top">Continue</a></noscript></body></html>'
        );
        // A 3-D Secure step can load this page in a frame inside Amwal's frame (see
        // AllowReturnPageFraming): only this store and Amwal may frame it.
        $result->setHeader('Content-Security-Policy', "frame-ancestors 'self' https://*.amwal.tech https://*.amwal.dev", true);

        return $result;
    }
}
