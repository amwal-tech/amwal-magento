<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\QuickCheckout\Otp;

use Amwal\Payments\Test\Unit\MagicMocks;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\PaymentLink\PhoneNormalizer;
use Amwal\Payments\Model\QuickCheckout\Otp\OtpSenderInterface;
use Amwal\Payments\Model\QuickCheckout\Otp\OtpService;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\Cookie\PublicCookieMetadata;
use Magento\Framework\Stdlib\CookieManagerInterface;
use PHPUnit\Framework\TestCase;

class OtpServiceTest extends TestCase
{
    use MagicMocks;

    private const PHONE = '+966501234567';

    /** @var array<string, mixed> */
    private array $store = [];
    /** @var list<array{string, string}> */
    private array $sent = [];
    /** @var array<string, string> */
    private array $cookies = [];

    private function service(bool $sandbox = true, ?OtpSenderInterface $sender = null): OtpService
    {
        $this->store = [];
        $this->sent = [];

        $session = $this->mockWithMagic(CheckoutSession::class, ['getAmwalOtp', 'setAmwalOtp', 'getAmwalOtpVerified', 'setAmwalOtpVerified']);
        $session->method('getAmwalOtp')->willReturnCallback(fn() => $this->store['otp'] ?? null);
        $session->method('setAmwalOtp')->willReturnCallback(function ($v) use ($session) {
            $this->store['otp'] = $v;

            return $session;
        });
        $session->method('getAmwalOtpVerified')->willReturnCallback(fn() => $this->store['verified'] ?? null);
        $session->method('setAmwalOtpVerified')->willReturnCallback(function ($v) use ($session) {
            $this->store['verified'] = $v;

            return $session;
        });

        $config = $this->createMock(Config::class);
        $config->method('isSandbox')->willReturn($sandbox);
        $config->method('isQuickCheckoutOtpEnabled')->willReturn(true);

        $sender ??= new class($this) implements OtpSenderInterface {
            public function __construct(private readonly OtpServiceTest $test)
            {
            }

            public function send(string $phone, string $code): void
            {
                $this->test->record($phone, $code);
            }
        };

        return new OtpService($session, $config, new PhoneNormalizer(), $sender, $this->cookieManager(), $this->metadataFactory(), $this->deployment());
    }

    private function cookieManager(): CookieManagerInterface
    {
        $manager = $this->createMock(CookieManagerInterface::class);
        $manager->method('setPublicCookie')->willReturnCallback(function (string $name, string $value) {
            $this->cookies[$name] = $value;
        });
        $manager->method('getCookie')->willReturnCallback(fn(string $name, $default = null) => $this->cookies[$name] ?? $default);

        return $manager;
    }

    private function metadataFactory(): CookieMetadataFactory
    {
        $metadata = $this->createMock(PublicCookieMetadata::class);
        foreach (['setDuration', 'setPath', 'setHttpOnly', 'setSecure', 'setSameSite'] as $method) {
            $metadata->method($method)->willReturnSelf();
        }
        $factory = $this->createMock(CookieMetadataFactory::class);
        $factory->method('createPublicCookieMetadata')->willReturn($metadata);

        return $factory;
    }

    private function deployment(): DeploymentConfig
    {
        $config = $this->createMock(DeploymentConfig::class);
        $config->method('get')->willReturn('test-crypt-key');

        return $config;
    }

    public function record(string $phone, string $code): void
    {
        $this->sent[] = [$phone, $code];
    }

    public function testSandboxCodeIs1111AndNothingIsSent(): void
    {
        $service = $this->service();

        $this->assertSame(4, $service->send(self::PHONE, 1));
        $service->verify(self::PHONE, '1111');

        $this->assertSame([], $this->sent);
        $this->assertTrue($service->isVerified(self::PHONE));
    }

    public function testWrongCodeIsRejected(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);

        $this->expectException(LocalizedException::class);
        $service->verify(self::PHONE, '0000');
    }

    public function testNotVerifiedUntilTheCodeIsCorrect(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);

        try {
            $service->verify(self::PHONE, '9999');
        } catch (LocalizedException) {
        }

        $this->assertFalse($service->isVerified(self::PHONE));
    }

    public function testVerificationIsBoundToThePhone(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);
        $service->verify(self::PHONE, '1111');

        $this->assertTrue($service->isVerified('+966501234567'));
        $this->assertFalse($service->isVerified('+966509999999'));
    }

    public function testAVerifiedPhoneIsRememberedInTheBrowser(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);
        $service->verify(self::PHONE, '1111');
        $cookies = $this->cookies;

        // A new session (nothing stored) in the same browser: the cookie still proves this phone.
        $fresh = $this->service();
        $this->cookies = $cookies;

        $this->assertTrue($fresh->isVerified(self::PHONE));
        $this->assertFalse($fresh->isVerified('+966509999999'));
    }

    public function testTamperedOrExpiredCookieProvesNothing(): void
    {
        $service = $this->service();
        $this->cookies['amwal_phone_ok'] = (time() + 1000) . '.' . str_repeat('a', 64);
        $this->assertFalse($service->isVerified(self::PHONE));

        $this->cookies['amwal_phone_ok'] = (time() - 10) . '.' . str_repeat('a', 64);
        $this->assertFalse($service->isVerified(self::PHONE));

        $this->cookies['amwal_phone_ok'] = 'garbage';
        $this->assertFalse($service->isVerified(self::PHONE));
    }

    public function testCodeForAnotherPhoneIsRejected(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);

        $this->expectException(LocalizedException::class);
        $service->verify('+966509999999', '1111');
    }

    public function testTooManyAttemptsLockTheCode(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);

        for ($i = 0; $i < 5; $i++) {
            try {
                $service->verify(self::PHONE, '0000');
            } catch (LocalizedException) {
            }
        }

        $this->expectException(LocalizedException::class);
        $service->verify(self::PHONE, '1111');
    }

    public function testResendIsThrottled(): void
    {
        $service = $this->service();
        $service->send(self::PHONE, 1);

        $this->expectException(LocalizedException::class);
        $service->send(self::PHONE, 1);
    }

    public function testAnyCountryCanBeVerified(): void
    {
        $service = $this->service();
        $service->send('+201033233462', 1);
        $service->verify('+201033233462', '1111');

        $this->assertTrue($service->isVerified('+201033233462'));
        $this->assertFalse($service->isVerified('+966501234567'));
    }

    public function testJunkPhoneIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->service()->send('12345', 1);
    }

    public function testLiveModeSendsARandomSixDigitCode(): void
    {
        $service = $this->service(false);

        $this->assertSame(6, $service->send(self::PHONE, 1));
        $this->assertCount(1, $this->sent);
        $this->assertSame('+966501234567', $this->sent[0][0]);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->sent[0][1]);

        $service->verify(self::PHONE, $this->sent[0][1]);
        $this->assertTrue($service->isVerified(self::PHONE));
    }

    public function testLiveModeNeverAcceptsTheTestCode(): void
    {
        $service = $this->service(false);
        $service->send(self::PHONE, 1);

        if ($this->sent[0][1] === '111111' || $this->sent[0][1] === '1111') {
            $this->markTestSkipped('The random code happened to equal the test code.');
        }

        $this->expectException(LocalizedException::class);
        $service->verify(self::PHONE, '1111');
    }
}
