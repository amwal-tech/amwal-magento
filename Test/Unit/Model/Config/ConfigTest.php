<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Config;

use Amwal\Payments\Model\Config\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    #[DataProvider('modes')]
    public function testCheckoutModeFallsBackToRedirect(mixed $stored, string $expected): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->with('payment/amwal_payments/checkout_mode')->willReturn($stored);

        $config = new Config($scope, $this->createMock(EncryptorInterface::class));

        $this->assertSame($expected, $config->getCheckoutMode(1));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function modes(): array
    {
        return [
            'modal' => ['modal', 'redirect'],
            'redirect' => ['redirect', 'redirect'],
            'unset' => [null, 'redirect'],
            'garbage' => ['popup', 'redirect'],
            'wrong case' => ['Modal', 'redirect'],
        ];
    }

    #[DataProvider('dsns')]
    public function testMonitoringDsnIsOnlyUsedWhenValid(mixed $stored, string $expected): void
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->with('payment/amwal_payments/sentry_dsn')->willReturn($stored);

        $config = new Config($scope, $this->createMock(EncryptorInterface::class));

        $this->assertSame($expected, $config->getMonitoringDsn());
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function dsns(): array
    {
        $valid = 'https://17c9ec84f8878111e96dd6b9609032c4@o4509389080690688.ingest.us.sentry.io/4512123275313152';

        return [
            'amwal' => [$valid, $valid],
            'trimmed' => ["  $valid \n", $valid],
            'self hosted with port' => ['https://abc123@sentry.example.com:9000/12', 'https://abc123@sentry.example.com:9000/12'],
            'empty' => ['', ''],
            'null' => [null, ''],
            'http' => ['http://abc123@sentry.example.com/12', ''],
            'no project' => ['https://abc123@sentry.example.com', ''],
            'not a url' => ['hello', ''],
        ];
    }
}
