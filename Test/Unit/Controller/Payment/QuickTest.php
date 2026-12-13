<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Controller\Payment;

use Amwal\Payments\Test\Unit\MagicMocks;
use Amwal\Payments\Controller\Payment\Quick;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\PaymentLink\PaymentLinkCreator;
use Amwal\Payments\Model\QuickCheckout\Otp\OtpService;
use Amwal\Payments\Model\QuickCheckout\QuickQuoteBuilder;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Quote\Model\Quote;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class QuickTest extends TestCase
{
    use MagicMocks;

    /**
     * @return array{0: ?int, 1: mixed} the response code (null = 200) and the data that was sent
     */
    private function run_(
        string $expectedTotal,
        float $realTotal,
        bool $linkExpected,
        ?\Throwable $createFails = null,
        bool $debug = false
    ): array
    {
        $post = [
            'product' => 5, 'qty' => 1, 'shipping_method' => 'flatrate_flatrate',
            'address' => ['telephone' => '+966512345678'],
        ];
        if ($expectedTotal !== '') {
            $post['expected_total'] = $expectedTotal;
        }
        $request = $this->createMock(\Magento\Framework\App\Request\Http::class);
        $request->method('getPostValue')->willReturn($post);

        $session = $this->mockWithMagic(CheckoutSession::class, ['getAmwalLastQuick', 'setAmwalLastQuick']);
        $session->method('getAmwalLastQuick')->willReturn(0);

        $quote = $this->mockWithMagic(Quote::class, ['getGrandTotal'], ['getItemsQty']);
        $quote->method('getGrandTotal')->willReturn($realTotal);
        $quote->method('getItemsQty')->willReturn(1.0);

        $builder = $this->createMock(QuickQuoteBuilder::class);
        $builder->method('build')->willReturn($quote);
        $builder->method('finalize')->willReturn($quote);

        $creator = $this->createMock(PaymentLinkCreator::class);
        $creator->expects($linkExpected ? $this->once() : $this->never())->method('create')
            ->willReturnCallback(function () use ($createFails) {
                if ($createFails !== null) {
                    throw $createFails;
                }

                return 'https://pay.example/x';
            });

        $config = $this->createMock(Config::class);
        $config->method('isQuickCheckoutEnabled')->willReturn(true);
        $config->method('getQuickCheckoutMode')->willReturn('redirect');
        $config->method('getLinkExpiryMinutes')->willReturn(15);
        $config->method('isDebugMode')->willReturn($debug);

        $otp = $this->createMock(OtpService::class);
        $otp->method('isEnabled')->willReturn(false);

        $store = $this->createMock(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        $json = $this->createMock(Json::class);
        $code = null;
        $data = null;
        $json->method('setHttpResponseCode')->willReturnCallback(function (int $c) use ($json, &$code) {
            $code = $c;

            return $json;
        });
        $json->method('setData')->willReturnCallback(function ($d) use ($json, &$data) {
            $data = $d;

            return $json;
        });
        $factory = $this->createMock(JsonFactory::class);
        $factory->method('create')->willReturn($json);

        (new Quick($request, $session, $builder, $creator, $config, $stores, $otp, $this->createMock(Log::class), $factory))
            ->execute();

        return [$code, $data];
    }

    private function amwalFailure(): \Magento\Framework\Exception\LocalizedException
    {
        return new \Magento\Framework\Exception\LocalizedException(
            __('Unable to start the payment. Please try again.'),
            new \Amwal\Payments\Exception\AmwalApiException(
                'API error (403): Merchant must be activated',
                403,
                ['detail' => 'Merchant must be activated']
            )
        );
    }

    public function testDebugModeShowsWhatAmwalAnswered(): void
    {
        [$code, $data] = $this->run_('', 29.5, true, $this->amwalFailure(), true);

        $this->assertSame(502, $code);
        $this->assertSame('amwal-api', $data['debug']['source']);
        $this->assertSame(403, $data['debug']['status']);
        $this->assertSame('Merchant must be activated', $data['debug']['response']['detail']);
    }

    public function testWithoutDebugModeNothingFromAmwalReachesTheBrowser(): void
    {
        [$code, $data] = $this->run_('', 29.5, true, $this->amwalFailure(), false);

        $this->assertSame(502, $code);
        $this->assertArrayNotHasKey('debug', $data);
        $this->assertStringNotContainsString('403', json_encode($data));
    }

    public function testTotalThatDiffersFromWhatTheShopperSawCreatesNoLink(): void
    {
        [$code, $data] = $this->run_('27.00', 29.5, false);

        $this->assertSame(409, $code);
        $this->assertSame('amount_changed', $data['code']);
        $this->assertSame(29.5, $data['total']);
    }

    public function testMatchingTotalCreatesTheLink(): void
    {
        [$code, $data] = $this->run_('27.00', 27.0, true);

        $this->assertNull($code);
        $this->assertSame('https://pay.example/x', $data['redirect_url']);
    }

    public function testNoExpectedTotalKeepsTheOldBehaviour(): void
    {
        [$code] = $this->run_('', 27.0, true);

        $this->assertNull($code);
    }
}
