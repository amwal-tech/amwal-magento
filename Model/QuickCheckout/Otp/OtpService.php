<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\QuickCheckout\Otp;

use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\PaymentLink\PhoneNormalizer;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;

/**
 * Phone one-time code for the guest "Buy now" form. State lives in the shopper's own session; only a
 * salted hash of the code is kept. In the sandbox the code is always 1111 and nothing is sent, so
 * the flow can be tested without an SMS provider. Elsewhere a real code goes out through the
 * configured OtpSenderInterface, and with none configured nobody can verify.
 */
class OtpService
{
    public const TEST_CODE = '1111';
    public const TEST_LENGTH = 4;
    public const LIVE_LENGTH = 6;

    private const TTL = 300;
    private const RESEND_AFTER = 30;
    private const MAX_ATTEMPTS = 5;
    private const COOKIE = 'amwal_phone_ok';
    private const REMEMBER_FOR = 2592000; // 30 days

    public function __construct(
        private readonly CheckoutSession $session,
        private readonly Config $config,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly OtpSenderInterface $sender,
        private readonly CookieManagerInterface $cookies,
        private readonly CookieMetadataFactory $cookieMetadata,
        private readonly DeploymentConfig $deploymentConfig
    ) {
    }

    public function isEnabled(int $websiteId): bool
    {
        return $this->config->isQuickCheckoutOtpEnabled($websiteId);
    }

    public function codeLength(int $websiteId): int
    {
        return $this->config->isSandbox($websiteId) ? self::TEST_LENGTH : self::LIVE_LENGTH;
    }

    /**
     * @return int Digits in the code the customer must enter
     * @throws LocalizedException
     */
    public function send(string $rawPhone, int $websiteId): int
    {
        $phone = $this->phone($rawPhone);
        $state = (array)$this->session->getAmwalOtp();

        if (($state['phone'] ?? '') === $phone && time() - (int)($state['sent_at'] ?? 0) < self::RESEND_AFTER) {
            throw new LocalizedException(__('Please wait a moment before asking for another code.'));
        }

        $sandbox = $this->config->isSandbox($websiteId);
        $code = $sandbox ? self::TEST_CODE : str_pad((string)random_int(0, 999999), self::LIVE_LENGTH, '0', STR_PAD_LEFT);
        $salt = bin2hex(random_bytes(8));

        if (!$sandbox) {
            $this->sender->send($phone, $code);
        }

        $this->session->setAmwalOtp([
            'phone' => $phone,
            'salt' => $salt,
            'hash' => $this->hash($salt, $phone, $code),
            'expires' => time() + self::TTL,
            'sent_at' => time(),
            'attempts' => 0,
        ]);

        return $sandbox ? self::TEST_LENGTH : self::LIVE_LENGTH;
    }

    /**
     * @throws LocalizedException
     */
    public function verify(string $rawPhone, string $code): void
    {
        $phone = $this->phone($rawPhone);
        $state = (array)$this->session->getAmwalOtp();

        if (($state['phone'] ?? '') !== $phone || time() > (int)($state['expires'] ?? 0)) {
            throw new LocalizedException(__('The code has expired. Please ask for a new one.'));
        }

        $attempts = (int)($state['attempts'] ?? 0) + 1;
        if ($attempts > self::MAX_ATTEMPTS) {
            $this->session->setAmwalOtp(null);

            throw new LocalizedException(__('Too many attempts. Please ask for a new code.'));
        }

        $state['attempts'] = $attempts;
        $this->session->setAmwalOtp($state);

        if (!hash_equals((string)$state['hash'], $this->hash((string)$state['salt'], $phone, trim($code)))) {
            throw new LocalizedException(__('The code is incorrect.'));
        }

        $this->session->setAmwalOtp(null);
        $this->session->setAmwalOtpVerified($phone);
        $this->remember($phone);
    }

    /**
     * Whether this session verified exactly this phone number.
     */
    public function isVerified(string $rawPhone): bool
    {
        $phone = $this->phoneNormalizer->normalizeInternational($rawPhone);
        if ($phone === null) {
            return false;
        }

        return hash_equals((string)$this->session->getAmwalOtpVerified(), $phone) || $this->hasValidCookie($phone);
    }

    /**
     * A verified phone is remembered in this browser for 30 days, so a returning customer is not asked
     * again. The cookie holds no phone number: only an expiry and a keyed hash of phone and expiry, so
     * it proves nothing for any other number and cannot be forged without the store's key.
     */
    private function remember(string $phone): void
    {
        try {
            $expires = time() + self::REMEMBER_FOR;
            $metadata = $this->cookieMetadata->createPublicCookieMetadata()
                ->setDuration(self::REMEMBER_FOR)
                ->setPath('/')
                ->setHttpOnly(true)
                ->setSecure(true)
                ->setSameSite('Lax');

            $this->cookies->setPublicCookie(self::COOKIE, $expires . '.' . $this->sign($phone, $expires), $metadata);
        } catch (\Throwable) {
            // The session still remembers it; only the 30-day convenience is lost.
        }
    }

    private function hasValidCookie(string $phone): bool
    {
        $value = (string)$this->cookies->getCookie(self::COOKIE, '');
        [$expires, $signature] = array_pad(explode('.', $value, 2), 2, '');

        return ctype_digit($expires) && (int)$expires > time()
            && hash_equals($this->sign($phone, (int)$expires), $signature);
    }

    private function sign(string $phone, int $expires): string
    {
        return hash_hmac('sha256', $phone . '|' . $expires, (string)$this->deploymentConfig->get('crypt/key'));
    }

    /**
     * @throws LocalizedException
     */
    private function phone(string $raw): string
    {
        $phone = $this->phoneNormalizer->normalizeInternational($raw);
        if ($phone === null) {
            throw new LocalizedException(__('Please enter a valid mobile number.'));
        }

        return $phone;
    }

    private function hash(string $salt, string $phone, string $code): string
    {
        return hash('sha256', $salt . '|' . $phone . '|' . $code);
    }
}
