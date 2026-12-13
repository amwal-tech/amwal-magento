<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\PaymentLink;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\PaymentStatus;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\Order\QuoteFingerprint;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Creates the Amwal hosted payment link for a quote and records it in amwal_payment.
 *
 * Everything (amount, email, phone) is derived from the quote on the server; the browser only
 * ever receives the resulting redirect URL.
 */
class PaymentLinkCreator
{
    private const MAX_ITEMS = 20;

    public function __construct(
        private readonly AmwalApiClient $client,
        private readonly Config $config,
        private readonly PaymentFactory $paymentFactory,
        private readonly PaymentResource $paymentResource,
        private readonly QuoteFingerprint $fingerprint,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly UrlInterface $urlBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Log $log,
        private readonly \Magento\Framework\App\ProductMetadataInterface $productMetadata,
        private readonly \Magento\Quote\Api\CartRepositoryInterface $quoteRepository
    ) {
    }

    private string $lastReference = '';
    private string $lastCompleteUrl = '';

    /**
     * Reference of the payment the last create() call made, so the browser can ask for a fresh link
     * for the same order later without holding anything else.
     */
    public function getLastReference(): string
    {
        return $this->lastReference;
    }

    /**
     * The store's return page for the last payment made (without the transaction id, which the browser
     * adds once it knows it), so the pop-up can send the shopper there as soon as the card is approved.
     */
    public function getLastCompleteUrl(): string
    {
        return $this->lastCompleteUrl;
    }

    /**
     * @param string|null $mode Config::MODE_* the page will be shown in; null follows the checkout mode
     * @param string|null $entry Which button the shopper used (product, cart, minicart); null for the checkout
     * @return string URL of the Amwal hosted payment page
     * @throws LocalizedException Customer-safe message
     */
    public function create(Quote $quote, ?string $mode = null, ?string $entry = null, ?string $visit = null): string
    {
        $this->lastReference = '';
        $this->lastCompleteUrl = '';

        $store = $this->storeManager->getStore($quote->getStoreId());
        $websiteId = (int)$store->getWebsiteId();

        $method = $this->chosenMethod($quote, $websiteId);
        $this->assertPayable($quote, $websiteId);

        $reference = bin2hex(random_bytes(32));
        $amount = round((float)$quote->getGrandTotal(), 2);
        $billing = $quote->getBillingAddress();

        // Shop name from Stores > Configuration > General > Store Information; the store view name
        // ("Default Store View") is only a fallback.
        $storeName = trim((string)$this->scopeConfig->getValue(
            'general/store_information/name',
            ScopeInterface::SCOPE_STORE,
            $store->getId()
        )) ?: (string)$store->getName();

        $data = [
            // Required by Amwal.
            'title' => mb_substr('Order from ' . $storeName, 0, 200),
            'amount' => $amount,
            'language' => str_starts_with((string)$this->scopeConfig->getValue(
                'general/locale/code',
                ScopeInterface::SCOPE_STORE,
                $store->getId()
            ), 'ar') ? 'ar' : 'en',
            'description' => mb_substr('Order from ' . $storeName, 0, 500),
            'callback_url' => $this->urlBuilder->getUrl('amwal/payment/complete', [
                '_secure' => true,
                '_query' => ['reference' => $reference] + $this->modeQuery($websiteId, $mode),
            ]),
        ];

        if ($method === Config::METHOD_BANK_INSTALLMENTS) {
            // Hides the card option on Amwal's page: only the 0% bank installment plans are offered.
            $data['only_show_bank_installments'] = true;
        }

        $email = (string)($quote->getCustomerEmail() ?: $billing->getEmail());
        if ($email !== '') {
            $data['client_email'] = $email;
        }

        $phone = $this->phoneNormalizer->normalize((string)$billing->getTelephone());
        if ($phone !== null) {
            $data['client_phone_number'] = $phone;
        }

        $data += $this->customerDetails($quote, $billing);
        $data['order_id'] = $this->reserveOrderId($quote);
        $data['singleUse'] = true;
        $data['selectedDate'] = gmdate('Y-m-d\TH:i:s\Z', time() + $this->config->getLinkExpiryMinutes($websiteId) * 60);
        // Amwal texts the link to the customer by default; the customer is already on our checkout.
        $data['send_sms'] = false;
        $data['metadata'] = $this->metadata($quote, $method, $websiteId, (int)$store->getId(), (string)$store->getCode());

        try {
            $link = $this->client->createPayment($data, $websiteId);
        } catch (AmwalApiException $e) {
            $this->log->exception($e, 'Unable to create the Amwal payment link', ['quote_id' => $quote->getId()]);

            throw new LocalizedException(__('Unable to start the payment. Please try again.'), $e);
        }

        $linkId = (string)($link['payment_link_id'] ?? '');
        if ($linkId === '' || !$this->isAmwalUrl((string)($link['payment_url'] ?? ''), $websiteId)) {
            $this->log->error('Amwal returned an unusable payment link', ['quote_id' => $quote->getId()]);

            throw new LocalizedException(__('Unable to start the payment. Please try again.'));
        }

        $payment = $this->paymentFactory->create();
        $payment->setReference($reference)
            ->setPaymentLinkId($linkId)
            ->setWebsiteId($websiteId)
            ->setQuoteId((int)$quote->getId())
            ->setQuoteHash($this->fingerprint->compute($quote))
            ->setCurrency((string)$quote->getQuoteCurrencyCode())
            ->setAmount($amount)
            ->setStatus(PaymentStatus::Pending);
        if ($entry !== null && in_array($entry, ['product', 'cart', 'minicart'], true)) {
            $payment->setData('entry', $entry);
        }
        if ($visit !== null && preg_match('/^[a-f0-9]{32}$/', $visit)) {
            $payment->setData('visit_key', $visit);
        }
        $this->saveOrFail($payment, $linkId, $quote);
        $this->lastReference = $reference;
        $this->lastCompleteUrl = $this->urlBuilder->getUrl('amwal/payment/complete', [
            '_secure' => true,
            '_query' => ['reference' => $reference],
        ]);

        return $link['payment_url'];
    }

    /**
     * The link exists at Amwal but its row is what lets the return page and the webhook find the payment. A
     * failed save is tried once more; if it still fails the shopper is not given the link (so nobody can pay
     * it) and the merchant is told which link is orphaned.
     *
     * @throws LocalizedException
     */
    private function saveOrFail(Payment $payment, string $linkId, Quote $quote): void
    {
        for ($try = 1; $try <= 2; $try++) {
            try {
                $this->paymentResource->save($payment);

                return;
            } catch (\Throwable $e) {
                $this->log->exception($e, 'Unable to save the Amwal payment record', [
                    'payment_link_id' => $linkId,
                    'quote_id' => $quote->getId(),
                    'attempt' => $try,
                ]);
            }
        }

        $this->log->notify('An Amwal payment link was created but its record could not be saved', [
            'payment_link_id' => $linkId,
            'quote_id' => $quote->getId(),
        ]);

        throw new LocalizedException(__('Unable to start the payment. Please try again.'));
    }

    /**
     * The increment id the sales order will get (Magento places the order with the id reserved on the
     * quote), so Amwal's portal shows the number the merchant sees in Magento. Saved on the quote so
     * it is still there when the order is placed.
     */
    private function reserveOrderId(Quote $quote): string
    {
        if (!$quote->getReservedOrderId()) {
            $quote->reserveOrderId();
            $this->quoteRepository->save($quote);
        }

        return (string)($quote->getReservedOrderId() ?: $quote->getId());
    }

    /**
     * Name and address of the customer, so Amwal's page and receipts are pre-filled. The address is
     * collected by Magento, so Amwal need not ask for it again.
     *
     * @return array<string, mixed>
     */
    private function customerDetails(Quote $quote, $billing): array
    {
        $street = (array)$billing->getStreet();
        $details = [
            'client_first_name' => (string)($billing->getFirstname() ?: $quote->getCustomerFirstname()),
            'client_last_name' => (string)($billing->getLastname() ?: $quote->getCustomerLastname()),
            'client_street1' => (string)($street[0] ?? ''),
            'client_street2' => (string)($street[1] ?? ''),
            'client_city' => (string)$billing->getCity(),
            'client_state' => (string)$billing->getRegion(),
            'client_country' => (string)($billing->getCountryId() ?: 'SA'),
            'client_postcode' => (string)$billing->getPostcode(),
            'address_required' => false,
        ];

        return array_filter($details, static fn($v) => $v !== '');
    }

    /**
     * Everything useful from Magento that Amwal echoes back in webhooks and transaction queries, so a
     * payment can be traced to its store, cart and customer in the merchant portal. No secrets: the
     * private payment reference is never included.
     *
     * @return array<string, mixed>
     */
    private function metadata(Quote $quote, string $method, int $websiteId, int $storeId, string $storeCode): array
    {
        $items = [];
        foreach (array_slice($quote->getAllVisibleItems(), 0, self::MAX_ITEMS) as $item) {
            $items[] = [
                'sku' => (string)$item->getSku(),
                'name' => mb_substr((string)$item->getName(), 0, 80),
                'qty' => (float)$item->getQty(),
                'price' => round((float)$item->getPriceInclTax(), 2),
            ];
        }

        $shipping = $quote->getShippingAddress();
        $registered = (bool)$quote->getCustomerId();

        $metadata = [
            'platform' => 'magento',
            'platform_version' => $this->productMetadata->getVersion(),
            'source' => 'amwal-magento-v2',
            'payment_method' => $method,
            'website_id' => $websiteId,
            'store_id' => $storeId,
            'store_code' => $storeCode,
            'quote_id' => (int)$quote->getId(),
            'customer_type' => $registered ? 'registered' : 'guest',
            'customer_id' => $registered ? (int)$quote->getCustomerId() : null,
            'customer_group_id' => (int)$quote->getCustomerGroupId(),
            'items_count' => (int)$quote->getItemsQty(),
            'items' => $items,
            'items_truncated' => count($quote->getAllVisibleItems()) > self::MAX_ITEMS,
            'subtotal' => round((float)$quote->getSubtotal(), 2),
            'shipping_amount' => round((float)$shipping->getShippingAmount(), 2),
            'shipping_method' => (string)$shipping->getShippingMethod(),
            'discount_amount' => round(abs((float)$shipping->getDiscountAmount()), 2),
            'coupon_code' => (string)$quote->getCouponCode(),
            'tax_amount' => round((float)$shipping->getTaxAmount(), 2),
            'grand_total' => round((float)$quote->getGrandTotal(), 2),
            'currency' => (string)$quote->getQuoteCurrencyCode(),
        ];

        return array_filter($metadata, static fn($v) => $v !== null && $v !== '');
    }

    /**
     * The return page needs to know it runs inside the modal iframe, to leave it again. Only
     * decides which kind of response is rendered; never where it goes.
     *
     * @return array<string, string>
     */
    private function modeQuery(int $websiteId, ?string $mode): array
    {
        return ($mode ?? $this->config->getCheckoutMode($websiteId)) === Config::MODE_MODAL
            ? ['mode' => Config::MODE_MODAL]
            : [];
    }

    /**
     * The payment method the customer selected on the quote. Only our own methods may start a link,
     * so a quote with another method (or none) cannot be turned into an Amwal payment.
     *
     * @return string Config::METHOD_CODE or Config::METHOD_BANK_INSTALLMENTS
     * @throws LocalizedException
     */
    private function chosenMethod(Quote $quote, int $websiteId): string
    {
        $method = (string)$quote->getPayment()->getMethod();

        if (!in_array($method, [Config::METHOD_CODE, Config::METHOD_BANK_INSTALLMENTS], true)
            || !$this->config->isMethodActive($method, $websiteId)
        ) {
            throw new LocalizedException(__('Please select an Amwal payment method.'));
        }

        return $method;
    }

    /**
     * @throws LocalizedException
     */
    private function assertPayable(Quote $quote, int $websiteId): void
    {
        if (!$this->config->isActive($websiteId)) {
            throw new LocalizedException(__('Amwal is not available.'));
        }

        if (!$quote->getId() || !$quote->getIsActive() || !$quote->hasItems() || $quote->getHasError()) {
            throw new LocalizedException(__('Your cart is empty or needs attention.'));
        }

        // Amwal only charges in SAR: both the currency the customer pays in and the base currency.
        if (strtoupper((string)$quote->getQuoteCurrencyCode()) !== Config::CURRENCY
            || strtoupper((string)$quote->getBaseCurrencyCode()) !== Config::CURRENCY
        ) {
            throw new LocalizedException(__('Amwal only supports payments in SAR.'));
        }

        if (!$quote->validateMinimumAmount()) {
            throw new LocalizedException(__('The order does not reach the minimum order amount.'));
        }

        if (!$quote->getBillingAddress()->getCountryId()) {
            throw new LocalizedException(__('Please enter your billing address first.'));
        }

        if (!$quote->isVirtual()) {
            $shipping = $quote->getShippingAddress();
            if (!$shipping->getCountryId() || !$shipping->getShippingMethod()) {
                throw new LocalizedException(__('Please choose a shipping address and method first.'));
            }
        }
    }

    /**
     * Never redirect the customer anywhere but Amwal: the configured payment host, or any other
     * host of amwal.tech or amwal.dev, over HTTPS.
     */
    private function isAmwalUrl(string $url, int $websiteId): bool
    {
        if (!str_starts_with($url, 'https://')) {
            return false;
        }

        $actual = parse_url($url, PHP_URL_HOST);
        if (!is_string($actual)) {
            return false;
        }

        $actual = strtolower($actual);
        $expected = parse_url($this->config->getPayUrl($websiteId), PHP_URL_HOST);

        return (is_string($expected) && strtolower($expected) === $actual) || str_ends_with($actual, '.amwal.tech')
            || str_ends_with($actual, '.amwal.dev');
    }
}
