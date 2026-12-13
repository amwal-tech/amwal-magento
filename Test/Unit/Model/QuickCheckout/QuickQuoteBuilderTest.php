<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\QuickCheckout;

use Amwal\Payments\Model\PaymentLink\PhoneNormalizer;
use Amwal\Payments\Model\QuickCheckout\QuickQuoteBuilder;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteFactory;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuickQuoteBuilderTest extends TestCase
{
    private QuickQuoteBuilder $builder;
    private CustomerSession $session;
    private CheckoutSession $checkoutSession;

    protected function setUp(): void
    {
        $this->session = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isLoggedIn'])
            ->getMock();

        $this->checkoutSession = $this->createMock(CheckoutSession::class);
        $directory = $this->createMock(\Amwal\Payments\Model\QuickCheckout\AddressDirectory::class);
        $directory->method('resolve')->willReturnCallback(
            static fn(string $country) => ['country_id' => strtoupper($country), 'region' => '', 'region_id' => null]
        );
        $directory->method('zipOptional')->willReturn(false);
        $this->builder = new QuickQuoteBuilder(
            $this->createMock(QuoteFactory::class),
            $this->createMock(CartRepositoryInterface::class),
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(StoreManagerInterface::class),
            $this->session,
            $this->createMock(CustomerRepositoryInterface::class),
            $this->createMock(AddressRepositoryInterface::class),
            new PhoneNormalizer(),
            $this->checkoutSession,
            $directory
        );
    }

    private function call(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($this->builder, $method);
        $m->setAccessible(true);

        return $m->invoke($this->builder, ...$args);
    }

    /**
     * @return array<string, mixed>
     */
    private function address(array $override = []): array
    {
        return $override + [
            'firstname' => ' Sara ', 'lastname' => 'Ali', 'email' => 'sara@example.com',
            'telephone' => '+966501234567', 'street' => ['King Fahd Rd', '', 'x', 'y'], 'city' => 'Riyadh',
            'postcode' => 'rrrd2929', 'country_id' => 'sa',
        ];
    }

    public function testAddressIsCleanedAndLimited(): void
    {
        $data = $this->call('cleanAddress', $this->address(['firstname' => '<b>Sara</b>']));

        $this->assertSame('Sara', $data['firstname']);
        $this->assertSame('SA', $data['country_id']);
        $this->assertSame(['King Fahd Rd', 'x'], $data['street']);
    }

    #[DataProvider('invalidAddresses')]
    public function testInvalidAddressIsRejected(array $override): void
    {
        $this->expectException(LocalizedException::class);
        $this->call('cleanAddress', $this->address($override));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidAddresses(): array
    {
        return [
            'no name' => [['firstname' => '']],
            'no phone' => [['telephone' => ' ']],
            'no city' => [['city' => '']],
            'no street' => [['street' => ['']]],
            'bad email' => [['email' => 'nope']],
            'phone without country code' => [['telephone' => '0501234567']],
            'junk phone' => [['telephone' => 'abc']],
            'no postcode' => [['postcode' => '']],
            'short postcode' => [['postcode' => '1234']],
            'letters postcode' => [['postcode' => '12a45']],
            'symbols as first name' => [['firstname' => '^$%$%$8']],
            'symbols as last name' => [['lastname' => '^$%$%$8']],
            'digits in name' => [['firstname' => 'Sara2']],
            'symbols as city' => [['city' => '(*&^']],
            'symbols as street' => [['street' => ['(*&^']]],
            'street without letters' => [['street' => ['123 456']]],
            'symbols in second street line' => [['street' => ['King Fahd Rd', '^$%']]],
        ];
    }

    public function testRealNamesAndStreetsInAnyScriptAreAccepted(): void
    {
        $data = $this->call('cleanAddress', $this->address([
            'firstname' => 'أحمد', 'lastname' => "O'Neil-Al Mardi", 'city' => 'الرياض', 'street' => ['12 شارع الملك فهد، حي العليا', '4B'],
        ]));

        $this->assertSame('أحمد', $data['firstname']);
        $this->assertSame(['12 شارع الملك فهد، حي العليا', '4B'], $data['street']);
    }

    public function testSaudiPostcodeIsTheShortAddress(): void
    {
        $data = $this->call('cleanAddress', $this->address(['postcode' => 'rrrd2929']));

        $this->assertSame('RRRD2929', $data['postcode']);
    }

    public function testFiveDigitPostcodeIsRefusedForSaudiArabia(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);

        $this->call('cleanAddress', $this->address(['postcode' => '12345']));
    }

    public function testAForeignPhoneIsAccepted(): void
    {
        $data = $this->call('cleanAddress', $this->address(['telephone' => '+201033233462']));

        $this->assertSame('+201033233462', $data['telephone']);
    }

    public function testOnlyProductOptionKeysAreKept(): void
    {
        $clean = $this->call('cleanRequest', [
            'price' => '1',
            'custom_price' => '1',
            'super_attribute' => ['93' => '52', 'evil' => ['a' => ['b' => ['c' => 'deep']]]],
            'options' => ['5' => 'text'],
            'qty' => '99',
        ]);

        $this->assertSame(['super_attribute', 'options'], array_keys($clean));
        $this->assertSame('52', $clean['super_attribute']['93']);
        $this->assertArrayNotHasKey('c', $clean['super_attribute']['evil']['a'] ?? []);
    }

    #[DataProvider('quantities')]
    public function testQuantityIsBounded(float $in, float $out): void
    {
        $this->assertSame($out, $this->call('cleanQty', $in));
    }

    /**
     * @return array<string, array{float, float}>
     */
    public static function quantities(): array
    {
        return ['normal' => [3.0, 3.0], 'zero' => [0.0, 1.0], 'negative' => [-4.0, 1.0], 'huge' => [1.0e9, 1.0]];
    }

    public function testNoSavedAddressWhenLoggedOut(): void
    {
        $this->session->method('isLoggedIn')->willReturn(false);

        $this->assertFalse($this->builder->hasSavedAddress());
    }

    public function testAnEmptyCartCannotBePaid(): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getId')->willReturn(7);
        $quote->method('hasItems')->willReturn(false);
        $this->checkoutSession->method('getQuote')->willReturn($quote);

        $this->expectException(LocalizedException::class);
        $this->builder->fromCart($this->address());
    }

    public function testVirtualQuoteHasNoRates(): void
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('isVirtual')->willReturn(true);

        $this->assertSame([], $this->builder->rates($quote));
    }
}
