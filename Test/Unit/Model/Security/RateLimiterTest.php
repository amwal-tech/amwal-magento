<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Security;

use Amwal\Payments\Model\Security\RateLimiter;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use PHPUnit\Framework\TestCase;

class RateLimiterTest extends TestCase
{
    private array $store = [];

    private function limiter(string $ip): RateLimiter
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn(string $k) => $this->store[$k] ?? false);
        $cache->method('save')->willReturnCallback(function (string $v, string $k): bool {
            $this->store[$k] = $v;

            return true;
        });
        $remote = $this->createMock(RemoteAddress::class);
        $remote->method('getRemoteAddress')->willReturn($ip);

        return new RateLimiter($cache, $remote);
    }

    public function testBlocksAnAddressAfterTheAllowanceIsUsed(): void
    {
        $limiter = $this->limiter('1.2.3.4');
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse($limiter->blocked('coupon', 3, 600));
            $limiter->hit('coupon', 600);
        }

        $this->assertTrue($limiter->blocked('coupon', 3, 600));
    }

    public function testOtherAddressesAndBucketsAreNotAffected(): void
    {
        $limiter = $this->limiter('1.2.3.4');
        $limiter->hit('coupon', 600);
        $limiter->hit('coupon', 600);

        $this->assertFalse($this->limiter('5.6.7.8')->blocked('coupon', 2, 600));
        $this->assertFalse($limiter->blocked('revive', 2, 600));
        $this->assertTrue($limiter->blocked('coupon', 2, 600));
    }
}
