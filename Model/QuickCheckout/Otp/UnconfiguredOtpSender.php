<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\QuickCheckout\Otp;

use Magento\Framework\Exception\LocalizedException;

/**
 * Default sender: there is no SMS provider, so outside the sandbox no code is ever "sent" and nobody
 * can pass verification.
 */
class UnconfiguredOtpSender implements OtpSenderInterface
{
    /**
     * @inheritDoc
     */
    public function send(string $phone, string $code): void
    {
        throw new LocalizedException(__('Phone verification is not available right now. Please try again later.'));
    }
}
