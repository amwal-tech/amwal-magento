<?php
declare(strict_types=1);

namespace Amwal\Payments\Plugin\Response;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\Response\HeaderProvider\XFrameOptions;

/**
 * Amwal's pop-up shows the payment page in a frame, and a 3-D Secure challenge can run in a frame
 * inside it. When the bank is done the return page loads in that inner frame, where Magento's
 * "X-Frame-Options: SAMEORIGIN" blocks it (a blank box) and the shopper never gets back to the store.
 * Only the return page is exempt, and only in pop-up mode; it sets its own Content-Security-Policy
 * (frame-ancestors) so just this store and Amwal may frame it. The page has no controls: it finalizes
 * the payment and moves the whole window on.
 */
class AllowReturnPageFraming
{
    public function __construct(private readonly RequestInterface $request)
    {
    }

    /**
     * @param XFrameOptions $subject
     * @param bool $result
     * @return bool
     */
    public function afterCanApply(XFrameOptions $subject, $result)
    {
        $path = rtrim((string)$this->request->getPathInfo(), '/');

        if ($path === '/amwal/payment/complete' && $this->request->getParam('mode') === 'modal') {
            return false;
        }

        return $result;
    }
}
