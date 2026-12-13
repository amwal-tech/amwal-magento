<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\QuickCheckout\Otp;

/**
 * Delivers a one-time code to a phone (SMS or WhatsApp). The module ships no provider: a store that
 * wants phone verification outside the sandbox plugs its own sender in through a DI preference.
 */
interface OtpSenderInterface
{
    /**
     * @param string $phone E.164 phone number
     * @param string $code The code to deliver
     * @throws \Magento\Framework\Exception\LocalizedException Customer-safe message when delivery fails
     */
    public function send(string $phone, string $code): void;
}
