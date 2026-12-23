<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\QuickCheckout;

use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\PaymentLink\PhoneNormalizer;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Group;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Builds the single-purpose quote behind the product page "Buy now" button.
 *
 * The quote is never the shopper's cart, so a quick checkout cannot change or clear it. Everything
 * is rebuilt on the server from the product id: the browser never sends a price or a total, and the
 * product options are limited to the keys Magento itself validates.
 */
class QuickQuoteBuilder
{
    /** Product form fields that may reach the quote (Magento validates their values). */
    private const REQUEST_KEYS = ['super_attribute', 'options', 'links', 'bundle_option', 'bundle_option_qty'];

    private const ADDRESS_LIMITS = [
        'firstname' => 100, 'lastname' => 100, 'telephone' => 30, 'city' => 100, 'region' => 100,
        'postcode' => 20, 'email' => 150,
    ];

    public function __construct(
        private readonly QuoteFactory $quoteFactory,
        private readonly CartRepositoryInterface $quoteRepository,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly CustomerSession $customerSession,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly AddressRepositoryInterface $addressRepository,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly CheckoutSession $checkoutSession,
        private readonly AddressDirectory $addresses
    ) {
    }

    /**
     * Whether the shopper is logged in with a default shipping address (one click, no form).
     */
    public function hasSavedAddress(): bool
    {
        if (!$this->customerSession->isLoggedIn()) {
            return false;
        }

        try {
            return (bool)$this->customerRepository->getById((int)$this->customerSession->getCustomerId())
                ->getDefaultShipping();
        } catch (NoSuchEntityException) {
            return false;
        }
    }

    /**
     * Quote with the product, the address and the shipping rates collected. Not saved.
     *
     * @param array<string, mixed> $postData Raw POST (untrusted)
     * @param array<string, mixed>|null $address Address from the form; null uses the saved address
     * @throws LocalizedException Customer-safe message
     */
    public function build(int $productId, float $qty, array $postData, ?array $address, bool $needAddress = true): Quote
    {
        $store = $this->storeManager->getStore();
        $product = $this->loadProduct($productId, (int)$store->getId());

        $quote = $this->quoteFactory->create();
        $quote->setStore($store);
        $quote->setBaseCurrencyCode((string)$store->getBaseCurrencyCode());
        $quote->setQuoteCurrencyCode((string)$store->getCurrentCurrencyCode());
        $quote->setIsActive(true);
        $quote->setCheckoutMethod($this->customerSession->isLoggedIn() ? 'customer' : 'guest');

        if ($this->customerSession->isLoggedIn()) {
            $quote->assignCustomer($this->customerRepository->getById((int)$this->customerSession->getCustomerId()));
        } else {
            $quote->setCustomerIsGuest(true);
            $quote->setCustomerGroupId(Group::NOT_LOGGED_IN_ID);
        }

        $request = new DataObject($this->cleanRequest($postData) + ['qty' => $this->cleanQty($qty)]);
        $item = $quote->addProduct($product, $request);
        if (is_string($item)) {
            throw new LocalizedException(__($item));
        }

        if ($address !== null || $needAddress) {
            $this->applyAddress($quote, $address);
        }

        return $quote;
    }

    /**
     * Applies a discount code to the quote (rules decide whether it counts). Totals are collected here.
     * An unknown, expired or not applicable code is refused and the quote keeps what it had.
     *
     * @throws LocalizedException Customer-safe message
     */
    public function applyCoupon(Quote $quote, string $code): void
    {
        $code = trim($code);
        if ($code === '') {
            return;
        }
        if (!preg_match('/^[\p{L}\p{N}_\-.]{1,64}$/u', $code)) {
            throw new LocalizedException(__('That discount code is not valid.'));
        }

        $previous = (string)$quote->getCouponCode();
        // Magento only checks a code against addresses that exist: make sure both do.
        $quote->getBillingAddress();
        $quote->getShippingAddress();
        $quote->setCouponCode($code);
        $quote->setTotalsCollectedFlag(false)->collectTotals();

        // Counted only when a rule really used this code on an address.
        $used = false;
        foreach ($quote->getAllAddresses() as $address) {
            $used = $used || strcasecmp((string)$address->getCouponCode(), $code) === 0;
        }
        if (!$used || strcasecmp((string)$quote->getCouponCode(), $code) !== 0) {
            $quote->setCouponCode($previous);
            $quote->setTotalsCollectedFlag(false)->collectTotals();

            // An automatic offer may already be discounting the cart: say so, so the summary is not a surprise.
            if ($this->summary($quote)['discount'] > 0) {
                throw new LocalizedException(__(
                    'That discount code does not apply to this order. The discount shown comes from an automatic offer.'
                ));
            }

            throw new LocalizedException(__('That discount code is not valid.'));
        }
    }

    /**
     * The shopper's own cart for the cart page button: the same address and shipping handling, but on the
     * real cart (that is what is being bought). Nothing is saved here; finalize() saves it.
     *
     * @param array<string, mixed>|null $address Address from the form; null uses the saved address
     * @throws LocalizedException
     */
    public function fromCart(?array $address): Quote
    {
        $quote = $this->cartQuote();
        $this->applyAddress($quote, $address);

        return $quote;
    }

    /**
     * The shopper's own cart, as it is.
     *
     * @throws LocalizedException
     */
    public function cartQuote(): Quote
    {
        $quote = $this->checkoutSession->getQuote();

        if (!$quote->getId() || !$quote->hasItems() || $quote->getHasError()) {
            throw new LocalizedException(__('Your cart is empty or needs attention.'));
        }

        return $quote;
    }

    /**
     * What the shopper is paying for, for the order summary sheet: items, subtotal and discount.
     * Shipping is added by the browser from the method picked.
     *
     * @return array{items: list<array{name: string, qty: float, total: float}>, subtotal: float, discount: float}
     */
    public function summary(Quote $quote): array
    {
        $items = [];
        $subtotal = 0.0;
        $discount = 0.0;
        foreach ($quote->getAllVisibleItems() as $item) {
            $qty = (float)$item->getQty();
            $total = (float)$item->getRowTotal();
            if ($total <= 0) {
                $total = (float)$item->getPrice() * $qty;
            }
            $items[] = ['name' => (string)$item->getName(), 'qty' => $qty, 'total' => round($total, 2)];
            $subtotal += $total;
            $discount += abs((float)$item->getDiscountAmount());
        }

        return ['items' => $items, 'subtotal' => round($subtotal, 2), 'discount' => round($discount, 2)];
    }

    /**
     * Rates for the quote's shipping address. Empty for virtual products.
     *
     * @return list<array{code: string, carrier: string, title: string, price: float}>
     */
    public function rates(Quote $quote): array
    {
        if ($quote->isVirtual()) {
            return [];
        }

        // Totals first: the item quantity the carriers price (flat rate per item, weight) is worked out
        // while totals are collected. Asking for rates before that counts a configurable product twice.
        $quote->setTotalsCollectedFlag(false)->collectTotals();

        $shipping = $quote->getShippingAddress();
        $shipping->setCollectShippingRates(true)->collectShippingRates();

        $rates = [];
        foreach ($shipping->getGroupedAllShippingRates() as $group) {
            foreach ($group as $rate) {
                if ($rate->getErrorMessage()) {
                    continue;
                }
                $rates[] = [
                    'code' => (string)$rate->getCode(),
                    'carrier' => (string)$rate->getCarrierTitle(),
                    'title' => (string)$rate->getMethodTitle(),
                    'price' => round((float)$rate->getPrice(), 2),
                ];
            }
        }

        usort($rates, static fn(array $a, array $b) => $a['price'] <=> $b['price']);

        return $rates;
    }

    /**
     * Select the shipping method (the cheapest when none is given), set the payment method, total up
     * and save, so the quote is ready for the payment link.
     *
     * @throws LocalizedException
     */
    public function finalize(Quote $quote, ?string $shippingMethod, string $paymentMethod): Quote
    {
        if (!$quote->isVirtual()) {
            $rates = $this->rates($quote);
            if ($rates === []) {
                throw new LocalizedException(__('No shipping method is available for this address.'));
            }

            $codes = array_column($rates, 'code');
            $chosen = $shippingMethod !== null && $shippingMethod !== '' ? $shippingMethod : $codes[0];
            if (!in_array($chosen, $codes, true)) {
                throw new LocalizedException(__('Please choose a shipping method.'));
            }
            $quote->getShippingAddress()->setShippingMethod($chosen);
        }

        $quote->getPayment()->setMethod($paymentMethod);
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $this->quoteRepository->save($quote);

        return $this->settle($quote);
    }

    /**
     * The payment link is for the quote's total as it is now, but the order is placed from the quote as
     * it is loaded later. Load it the way the order will, and when the total differs, charge that one:
     * what the shopper pays must be what the order will say.
     */
    private function settle(Quote $quote): Quote
    {
        $fresh = $this->quoteRepository->get((int)$quote->getId());
        $fresh->setTotalsCollectedFlag(false)->collectTotals();

        if (abs((float)$fresh->getGrandTotal() - (float)$quote->getGrandTotal()) > 0.009) {
            $this->quoteRepository->save($fresh);

            return $fresh;
        }

        return $quote;
    }

    private function loadProduct(int $productId, int $storeId): \Magento\Catalog\Api\Data\ProductInterface
    {
        try {
            $product = $this->productRepository->getById($productId, false, $storeId);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('This product is not available.'));
        }

        if ((int)$product->getStatus() !== Status::STATUS_ENABLED
            || !$product->isVisibleInSiteVisibility()
            || !$product->isSalable()
        ) {
            throw new LocalizedException(__('This product is not available.'));
        }

        return $product;
    }

    /**
     * @param array<string, mixed> $postData
     * @return array<string, mixed>
     */
    private function cleanRequest(array $postData): array
    {
        $clean = [];
        foreach (self::REQUEST_KEYS as $key) {
            if (isset($postData[$key]) && is_array($postData[$key])) {
                $clean[$key] = $this->scalars($postData[$key]);
            }
        }

        return $clean;
    }

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private function scalars(array $values, int $depth = 0): array
    {
        $out = [];
        foreach ($values as $k => $v) {
            if (is_array($v) && $depth < 2) {
                $out[$k] = $this->scalars($v, $depth + 1);
            } elseif (is_scalar($v)) {
                $out[$k] = mb_substr((string)$v, 0, 255);
            }
        }

        return $out;
    }

    private function cleanQty(float $qty): float
    {
        return $qty > 0 && $qty <= 10000 ? $qty : 1.0;
    }

    /**
     * @param array<string, mixed>|null $address
     * @throws LocalizedException
     */
    private function applyAddress(Quote $quote, ?array $address): void
    {
        $billing = $quote->getBillingAddress();
        $shipping = $quote->getShippingAddress();

        if ($address !== null) {
            $data = $this->cleanAddress($address);
            $billing->addData($data);
            $shipping->addData($data);
            $quote->setCustomerEmail($data['email']);
            $quote->setCustomerFirstname($data['firstname']);
            $quote->setCustomerLastname($data['lastname']);

            return;
        }

        if (!$this->hasSavedAddress()) {
            throw new LocalizedException(__('Please enter your delivery address.'));
        }

        $customer = $this->customerRepository->getById((int)$this->customerSession->getCustomerId());
        $shipTo = $this->addressRepository->getById((int)$customer->getDefaultShipping());
        $billTo = $customer->getDefaultBilling()
            ? $this->addressRepository->getById((int)$customer->getDefaultBilling())
            : $shipTo;

        $billing->importCustomerAddressData($billTo);
        $shipping->importCustomerAddressData($shipTo);
    }

    /**
     * @param array<string, mixed> $address
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function cleanAddress(array $address): array
    {
        $data = [];
        foreach (self::ADDRESS_LIMITS as $field => $limit) {
            $data[$field] = mb_substr(trim(strip_tags((string)($address[$field] ?? ''))), 0, $limit);
        }

        $street = array_slice(array_filter(array_map(
            static fn($line) => mb_substr(trim(strip_tags((string)$line)), 0, 200),
            (array)($address['street'] ?? [])
        )), 0, 2);
        $data['street'] = array_values($street);

        $data = array_merge($data, $this->addresses->resolve(
            (string)($address['country_id'] ?? 'SA'),
            (int)($address['region_id'] ?? 0),
            (string)($address['region'] ?? '')
        ));

        foreach (['firstname', 'lastname', 'telephone', 'city', 'email', 'postcode'] as $required) {
            if ($data[$required] === '' && !($required === 'postcode' && $this->addresses->zipOptional($data['country_id']))) {
                throw new LocalizedException(__('Please fill in all the required fields.'));
            }
        }
        if ($data['street'] === []) {
            throw new LocalizedException(__('Please fill in all the required fields.'));
        }
        // Names and cities hold letters only; streets may also hold digits and the usual address marks.
        // Both need at least two letters, so a value made of symbols is refused.
        foreach (['firstname' => 'name', 'lastname' => 'name', 'city' => 'city'] as $field => $kind) {
            if (!preg_match('/^[\p{L}\p{M}][\p{L}\p{M} .\'\x{2019}\-]*$/u', $data[$field])
                || preg_match_all('/\p{L}/u', $data[$field]) < 2
            ) {
                throw new LocalizedException(
                    $kind === 'city' ? __('Enter a valid city name.') : __('Enter your name using letters only.')
                );
            }
        }
        foreach ($data['street'] as $index => $line) {
            // Only the first line must read like a street; a second line may be short ("4B").
            if (!preg_match('/^[\p{L}\p{M}\p{N} ,.\'\x{2019}\-\/#():\x{060C}]+$/u', $line)
                || ($index === 0 && preg_match_all('/\p{L}/u', $line) < 2)
            ) {
                throw new LocalizedException(__('Enter a valid street address.'));
            }
        }
        // Any country is fine for the order; only a Saudi number is passed on to Amwal (without one,
        // Amwal's own page asks for the phone).
        if ($this->phoneNormalizer->normalizeInternational($data['telephone']) === null) {
            throw new LocalizedException(__('Please enter a valid mobile number.'));
        }
        // Saudi Arabia: the National Address short address (four letters and four digits) is the postal code.
        if ($data['country_id'] === 'SA') {
            $data['postcode'] = strtoupper($data['postcode']);
            if (!preg_match('/^[A-Z]{4}\d{4}$/', $data['postcode'])) {
                throw new LocalizedException(__('Please enter your National Address: four letters and four digits, like RRRD2929.'));
            }
        }
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            throw new LocalizedException(__('Please enter a valid email address.'));
        }

        return $data;
    }
}
