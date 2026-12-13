<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\PaymentLink;

use Amwal\Payments\Test\Unit\MagicMocks;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\QuoteFingerprint;
use Amwal\Payments\Model\PaymentFactory;
use Amwal\Payments\Model\PaymentLink\PaymentLinkCreator;
use Amwal\Payments\Model\PaymentLink\PhoneNormalizer;
use Amwal\Payments\Model\ResourceModel\Payment as PaymentResource;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment as QuotePayment;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentLinkCreatorTest extends TestCase
{
    use MagicMocks;

    private AmwalApiClient&MockObject $client;
    private Config&MockObject $config;
    private PaymentLinkCreator $creator;

    private function paymentFactory(): PaymentFactory
    {
        $factory = $this->getMockBuilder(PaymentFactory::class)->disableOriginalConstructor()->onlyMethods(['create'])->getMock();
        $factory->method('create')->willReturnCallback(
            static fn() => (new \ReflectionClass(\Amwal\Payments\Model\Payment::class))->newInstanceWithoutConstructor()
        );

        return $factory;
    }

    protected function setUp(): void
    {
        $this->client = $this->createMock(AmwalApiClient::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isActive')->willReturn(true);
        $this->config->method('isMethodActive')->willReturn(true);
        $this->config->method('getCheckoutMode')->willReturn(Config::MODE_REDIRECT);
        $this->config->method('getLinkExpiryMinutes')->willReturn(15);
        $this->config->method('getPayUrl')->willReturn('https://pay.sa.amwal.tech');

        $store = $this->createMock(StoreInterface::class);
        $store->method('getName')->willReturn('Test Shop');
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(3);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        $url = $this->createMock(UrlInterface::class);
        $url->method('getUrl')->willReturn('https://shop.test/amwal/payment/complete?reference=r');
        $fingerprint = $this->createMock(QuoteFingerprint::class);
        $fingerprint->method('compute')->willReturn('hash');

        $this->creator = new PaymentLinkCreator(
            $this->client,
            $this->config,
            $this->paymentFactory(),
            $this->createMock(PaymentResource::class),
            $fingerprint,
            new PhoneNormalizer(),
            $url,
            $stores,
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(Log::class),
            $this->createMock(\Magento\Framework\App\ProductMetadataInterface::class),
            $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class)
        );
    }

    private function quote(string $method): Quote&MockObject
    {
        $payment = $this->getMockBuilder(QuotePayment::class)->disableOriginalConstructor()
            ->onlyMethods(['getMethod'])->getMock();
        $payment->method('getMethod')->willReturn($method);

        $values = [
            'getCountryId' => 'SA', 'getShippingMethod' => 'flatrate_flatrate', 'getTelephone' => '0501234567',
            'getEmail' => 'buyer@example.com', 'getFirstname' => 'Ahmed', 'getLastname' => 'Mardi',
            'getStreet' => ['Asmaa Fahmi', 'Al Golf'], 'getCity' => 'Ad-Diriyah', 'getRegion' => 'Al Jawf',
            'getPostcode' => '44513', 'getShippingAmount' => 15.0, 'getDiscountAmount' => -5.0, 'getTaxAmount' => 3.0,
        ];
        $real = array_values(array_filter(array_keys($values), fn(string $m) => method_exists(Address::class, $m)));
        $magic = array_values(array_diff(array_keys($values), $real));
        $address = $this->mockWithMagic(Address::class, $magic, $real);
        foreach ($values as $method_ => $value) {
            $address->method($method_)->willReturn($value);
        }

        $item = new \Magento\Framework\DataObject(['sku' => 'SKU-1', 'name' => 'Shirt', 'qty' => 2, 'price_incl_tax' => 100.0]);

        $quote = $this->quoteMock([
            'getId', 'getIsActive', 'hasItems', 'getQuoteCurrencyCode', 'getBaseCurrencyCode', 'getHasError',
            'validateMinimumAmount', 'getBillingAddress', 'getShippingAddress', 'isVirtual', 'getPayment',
            'getGrandTotal', 'getCustomerEmail', 'getStoreId', 'getAllVisibleItems', 'getItemsQty', 'getCustomerId',
            'getCustomerGroupId', 'getSubtotal', 'getCouponCode', 'getCustomerFirstname', 'getCustomerLastname', 'getReservedOrderId', 'reserveOrderId',
        ]);
        $quote->method('getReservedOrderId')->willReturn('000000049');
        $quote->method('getAllVisibleItems')->willReturn([$item]);
        $quote->method('getItemsQty')->willReturn(2);
        $quote->method('getCustomerId')->willReturn(null);
        $quote->method('getCustomerGroupId')->willReturn(0);
        $quote->method('getSubtotal')->willReturn(1240.0);
        $quote->method('getCouponCode')->willReturn('SAVE5');
        $quote->method('getCustomerFirstname')->willReturn('');
        $quote->method('getCustomerLastname')->willReturn('');
        $quote->method('getId')->willReturn(55);
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('hasItems')->willReturn(true);
        $quote->method('getHasError')->willReturn(false);
        $quote->method('getQuoteCurrencyCode')->willReturn('SAR');
        $quote->method('getBaseCurrencyCode')->willReturn('SAR');
        $quote->method('validateMinimumAmount')->willReturn(true);
        $quote->method('getBillingAddress')->willReturn($address);
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('isVirtual')->willReturn(false);
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getGrandTotal')->willReturn(1255.0);
        $quote->method('getCustomerEmail')->willReturn('');
        $quote->method('getStoreId')->willReturn(1);

        return $quote;
    }

    /**
     * Quote has both real and magic (__call) getters; mock the real ones with onlyMethods and the
     * magic ones with addMethods.
     *
     * @param string[] $methods
     */
    private function quoteMock(array $methods): Quote&MockObject
    {
        $real = array_values(array_filter($methods, fn(string $m) => method_exists(Quote::class, $m)));
        $magic = array_values(array_diff($methods, $real));

        return $this->mockWithMagic(Quote::class, $magic, $real);
    }

    /**
     * @return array<string, mixed>
     */
    private function sentPayload(string $method): array
    {
        $sent = [];
        $this->client->method('createPayment')->willReturnCallback(
            function (array $data) use (&$sent) {
                $sent = $data;
                return ['payment_url' => 'https://pay.sa.amwal.tech/p/1', 'payment_link_id' => 'link_1234567890'];
            }
        );

        $this->creator->create($this->quote($method));

        return $sent;
    }

    public function testRegularMethodSendsTheRequiredTitleAndNoInstallmentFlag(): void
    {
        $data = $this->sentPayload(Config::METHOD_CODE);

        $this->assertSame('Order from Test Shop', $data['title']);
        $this->assertSame(1255.0, $data['amount']);
        $this->assertSame('+966501234567', $data['client_phone_number']);
        $this->assertArrayNotHasKey('only_show_bank_installments', $data);
    }

    public function testCustomerAndMagentoDetailsAreSent(): void
    {
        $sent = $this->sentPayload(Config::METHOD_CODE);

        $this->assertSame('000000049', $sent['order_id']);
        $this->assertFalse($sent['send_sms']);
        $this->assertEqualsWithDelta(time() + 900, strtotime($sent['selectedDate']), 5);
        $this->assertSame('Ahmed', $sent['client_first_name']);
        $this->assertSame('Asmaa Fahmi', $sent['client_street1']);
        $this->assertSame('Al Golf', $sent['client_street2']);
        $this->assertSame('SA', $sent['client_country']);
        $this->assertSame('magento', $sent['metadata']['platform']);
        $this->assertSame('guest', $sent['metadata']['customer_type']);
        $this->assertArrayNotHasKey('customer_id', $sent['metadata']);
        $this->assertSame(Config::METHOD_CODE, $sent['metadata']['payment_method']);
        $this->assertSame('SAVE5', $sent['metadata']['coupon_code']);
        $this->assertSame(5.0, $sent['metadata']['discount_amount']);
        $this->assertSame('SKU-1', $sent['metadata']['items'][0]['sku']);
        $this->assertStringNotContainsString('reference=', json_encode($sent['metadata']));
    }

    public function testBankInstallmentsMethodOnlyShowsInstallmentPlans(): void
    {
        $data = $this->sentPayload(Config::METHOD_BANK_INSTALLMENTS);

        $this->assertTrue($data['only_show_bank_installments']);
        $this->assertSame('Order from Test Shop', $data['title']);
    }

    #[DataProvider('foreignMethods')]
    public function testOtherPaymentMethodsCannotStartALink(string $method): void
    {
        $this->client->expects($this->never())->method('createPayment');

        $this->expectException(LocalizedException::class);
        $this->creator->create($this->quote($method));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foreignMethods(): array
    {
        return ['check' => ['checkmo'], 'none' => [''], 'apple pay (not offered)' => ['amwal_payments_apple_pay']];
    }

    public function testDisabledInstallmentsMethodCannotStartALink(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isActive')->willReturn(true);
        $config->method('isMethodActive')->willReturnCallback(fn(string $m) => $m !== Config::METHOD_BANK_INSTALLMENTS);
        $config->method('getCheckoutMode')->willReturn(Config::MODE_REDIRECT);
        $creator = $this->creatorWith($config);
        $this->client->expects($this->never())->method('createPayment');

        $this->expectException(LocalizedException::class);
        $creator->create($this->quote(Config::METHOD_BANK_INSTALLMENTS));
    }

    public function testLinkOutsideAmwalIsRefused(): void
    {
        $this->client->method('createPayment')
            ->willReturn(['payment_url' => 'https://evil.test/pay', 'payment_link_id' => 'link_1234567890']);

        $this->expectException(LocalizedException::class);
        $this->creator->create($this->quote(Config::METHOD_CODE));
    }

    public function testAnotherAmwalHostIsAccepted(): void
    {
        $this->client->method('createPayment')
            ->willReturn(['payment_url' => 'https://pay2.sa.amwal.tech/p/1', 'payment_link_id' => 'link_1234567890']);

        $this->assertSame('https://pay2.sa.amwal.tech/p/1', $this->creator->create($this->quote(Config::METHOD_CODE)));
    }

    public function testNonSarQuoteIsRefused(): void
    {
        $quote = $this->quoteMock([
            'getQuoteCurrencyCode', 'getBaseCurrencyCode', 'getPayment', 'getId', 'getIsActive', 'hasItems',
            'getStoreId', 'getHasError',
        ]);
        $quote->method('getPayment')->willReturn($this->quote(Config::METHOD_CODE)->getPayment());
        $quote->method('getQuoteCurrencyCode')->willReturn('USD');
        $quote->method('getBaseCurrencyCode')->willReturn('SAR');
        $quote->method('getId')->willReturn(1);
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('hasItems')->willReturn(true);
        $quote->method('getHasError')->willReturn(false);
        $quote->method('getStoreId')->willReturn(1);
        $this->client->expects($this->never())->method('createPayment');

        $this->expectException(LocalizedException::class);
        $this->creator->create($quote);
    }

    private function creatorWith(Config $config): PaymentLinkCreator
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getName')->willReturn('Test Shop');
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(3);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        return new PaymentLinkCreator(
            $this->client,
            $config,
            $this->paymentFactory(),
            $this->createMock(PaymentResource::class),
            $this->createMock(QuoteFingerprint::class),
            new PhoneNormalizer(),
            $this->createMock(UrlInterface::class),
            $stores,
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(Log::class),
            $this->createMock(\Magento\Framework\App\ProductMetadataInterface::class),
            $this->createMock(\Magento\Quote\Api\CartRepositoryInterface::class)
        );
    }
}
