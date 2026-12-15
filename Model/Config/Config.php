<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Config;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Reads the Amwal payment settings.
 */
class Config
{
    public const DEFAULT_LINK_EXPIRY_MINUTES = 15;
    public const METHOD_CODE = 'amwal_payments';

    /** Second payment method: same hosted page, but only the 0% bank installment plans are shown. */
    public const METHOD_BANK_INSTALLMENTS = 'amwal_payments_bank_installments';

    public const MODE_REDIRECT = 'redirect';
    public const MODE_MODAL = 'modal';

    /** The only currency Amwal supports. */
    public const CURRENCY = 'SAR';

    private const PATH_PREFIX = 'payment/amwal_payments/';

    /** https://<public key>@<host>/<project id> */
    public const DSN_PATTERN = '#^https://[A-Za-z0-9]+(:[A-Za-z0-9]+)?@[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9_.\-/]*)?/\d+$#';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function isActive(?int $websiteId = null): bool
    {
        return $this->isFlag('active', $websiteId);
    }

    public function getMerchantId(?int $websiteId = null): string
    {
        return (string)$this->getValue('merchant_id', $websiteId);
    }

    public function getStoreId(?int $websiteId = null): string
    {
        return trim((string)$this->getValue('store_id', $websiteId));
    }

    public function getSecretKey(?int $websiteId = null): string
    {
        $value = (string)$this->getValue('secret_key', $websiteId);

        return $value === '' ? '' : $this->encryptor->decrypt($value);
    }

    /**
     * Google Analytics 4 Measurement ID (G-XXXXXXXX); empty when the store did not set one or it is malformed.
     */
    public function getGaMeasurementId(?int $websiteId = null): string
    {
        if ((string)$this->getValue('ga_enabled', $websiteId) === '0') {
            return '';
        }
        $id = strtoupper(trim((string)$this->getValue('ga_measurement_id', $websiteId)));

        return preg_match('/^G-[A-Z0-9]{4,20}$/', $id) ? $id : '';
    }

    public function getWebhookPublicKey(?int $websiteId = null): string
    {
        return (string)$this->getValue('webhook_public_key', $websiteId);
    }

    /**
     * How the customer reaches the Amwal payment page: always a full redirect (the option was removed).
     *
     * @return self::MODE_*
     */
    public function getCheckoutMode(?int $websiteId = null): string
    {
        return self::MODE_REDIRECT;
    }

    /**
     * Minutes a payment link stays valid; anything outside 1 to 1440 falls back to the default.
     */
    public function getLinkExpiryMinutes(?int $websiteId = null): int
    {
        $minutes = (int)$this->getValue('link_expiry_minutes', $websiteId);

        return $minutes >= 1 && $minutes <= 1440 ? $minutes : self::DEFAULT_LINK_EXPIRY_MINUTES;
    }

    /**
     * Whether the promotional <amwal-widget> shows on a page.
     *
     * @param string $page product|cart|checkout
     */
    public function isInstallmentWidgetShownOn(string $page, ?int $websiteId = null): bool
    {
        return match ($page) {
            'product', 'cart', 'checkout' => $this->isInstallmentWidgetEnabled($websiteId),
            default => false,
        };
    }

    /**
     * Whether the Buy now button also shows on the cart page.
     */
    public function isQuickCheckoutCartEnabled(?int $websiteId = null): bool
    {
        return $this->isQuickCheckoutEnabled($websiteId) && (string)$this->getValue('quick_checkout_cart', $websiteId) !== '0';
    }

    /**
     * Sandbox merchants (the key says so) get the fixed test code and no SMS.
     */
    public function isSandbox(?int $websiteId = null): bool
    {
        return str_contains(strtolower($this->getMerchantId($websiteId)), 'sandbox');
    }

    /**
     * Whether guests must confirm their phone with a one-time code before the Buy now payment.
     */
    public function isQuickCheckoutOtpEnabled(?int $websiteId = null): bool
    {
        return false;
    }

    /**
     * The Buy now button always opens the Amwal page in a pop-up.
     *
     * @return self::MODE_*
     */
    public function getQuickCheckoutMode(?int $websiteId = null): string
    {
        return self::MODE_MODAL;
    }

    /**
     * Whether the product page "Buy now with Amwal" button is on.
     */
    public function isQuickCheckoutEnabled(?int $websiteId = null): bool
    {
        return $this->isActive($websiteId) && (bool)$this->getValue('quick_checkout_enabled', $websiteId);
    }

    /**
     * "Resume payment" for an unpaid order (reminder bar, button, fresh link). On unless set to No.
     */
    public function isResumeEnabled(?int $websiteId = null): bool
    {
        return $this->isQuickCheckoutEnabled($websiteId) && (string)$this->getValue('resume_enabled', $websiteId) !== '0';
    }

    public function getApiUrl(?int $websiteId = null): string
    {
        return rtrim((string)$this->getValue('api_url', $websiteId), '/');
    }

    public function getPayUrl(?int $websiteId = null): string
    {
        return rtrim((string)$this->getValue('pay_url', $websiteId), '/');
    }

    /**
     * Whether a payment method of this module is enabled. The installments method also needs the
     * main Amwal method to be enabled (it shares its keys).
     */
    public function isMethodActive(string $methodCode, ?int $websiteId = null): bool
    {
        if (!$this->isActive($websiteId)) {
            return false;
        }

        return match ($methodCode) {
            self::METHOD_CODE => true,
            self::METHOD_BANK_INSTALLMENTS => $this->scopeConfig->isSetFlag(
                'payment/' . self::METHOD_BANK_INSTALLMENTS . '/active',
                ScopeInterface::SCOPE_WEBSITE,
                $websiteId
            ),
            default => false,
        };
    }

    public function isInstallmentWidgetEnabled(?int $websiteId = null): bool
    {
        return $this->isActive($websiteId) && $this->isFlag('installment_widget_enabled', $websiteId);
    }

    /**
     * Error monitoring (Sentry). On by default; the merchant can switch it off or send to their own project.
     */
    public function isMonitoringEnabled(): bool
    {
        return $this->isFlag('sentry_enabled', null);
    }

    /**
     * The DSN events are sent to, or '' when the configured value is not a valid Sentry DSN.
     */
    public function getMonitoringDsn(): string
    {
        $dsn = trim((string)$this->getValue('sentry_dsn', null));

        return preg_match(self::DSN_PATTERN, $dsn) === 1 ? $dsn : '';
    }

    public function isDebugMode(?int $websiteId = null): bool
    {
        return $this->isFlag('debug_mode', $websiteId);
    }

    private function getValue(string $field, ?int $websiteId): mixed
    {
        return $this->scopeConfig->getValue(
            self::PATH_PREFIX . $field,
            ScopeInterface::SCOPE_WEBSITE,
            $websiteId
        );
    }

    private function isFlag(string $field, ?int $websiteId): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::PATH_PREFIX . $field,
            ScopeInterface::SCOPE_WEBSITE,
            $websiteId
        );
    }
}
