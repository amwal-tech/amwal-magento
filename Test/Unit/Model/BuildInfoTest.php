<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model;

use Amwal\Payments\Model\BuildInfo;
use Amwal\Payments\Model\Config\Config;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;

class BuildInfoTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/amwal_build_' . uniqid();
        mkdir($this->dir . '/etc', 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/etc/*') ?: []);
        @unlink($this->dir . '/composer.json');
        @rmdir($this->dir . '/etc');
        @rmdir($this->dir);
    }

    private function info(string $merchantKey = 'sandbox-amwal-1'): BuildInfo
    {
        $config = $this->createMock(Config::class);
        $config->method('getMerchantId')->willReturn($merchantKey);
        $config->method('getApiUrl')->willReturn('https://backend.sa.amwal.tech');
        $config->method('getPayUrl')->willReturn('https://pay.sa.amwal.tech');
        $config->method('getCheckoutMode')->willReturn('modal');
        $metadata = $this->createMock(ProductMetadataInterface::class);
        $metadata->method('getName')->willReturn('Magento');
        $metadata->method('getEdition')->willReturn('Community');
        $metadata->method('getVersion')->willReturn('2.4.7-p4');
        $state = $this->createMock(State::class);
        $state->method('getMode')->willReturn('production');

        return new BuildInfo($config, $metadata, $state, $this->dir);
    }

    public function testReadsTheBuildStampAndThePlatform(): void
    {
        file_put_contents($this->dir . '/etc/build.json', json_encode([
            'version' => '2.0.1', 'commit' => 'abc1234', 'built_at' => '2026-11-10 01:00 UTC',
        ]));

        $info = $this->info()->get();

        $this->assertSame('2.0.1', $info['Plugin version']);
        $this->assertSame('abc1234', $info['Build']);
        $this->assertSame('2026-11-10 01:00 UTC', $info['Built at']);
        $this->assertSame('Magento Community 2.4.7-p4', $info['Magento']);
        $this->assertSame('production', $info['Application mode']);
        $this->assertSame('sandbox', $info['Amwal environment']);
        $this->assertSame('modal', $info['Checkout mode']);
    }

    public function testFallsBackToComposerVersionWithoutABuildStamp(): void
    {
        file_put_contents($this->dir . '/composer.json', json_encode(['version' => '2.0.0']));

        $info = $this->info('prod-amwal-1')->get();

        $this->assertSame('2.0.0', $info['Plugin version']);
        $this->assertSame('development (no build stamp)', $info['Build']);
        $this->assertSame('production', $info['Amwal environment']);
    }

    public function testBrokenBuildFileIsIgnored(): void
    {
        file_put_contents($this->dir . '/etc/build.json', '{not json');

        $this->assertSame('unknown', $this->info('')->get()['Plugin version']);
        $this->assertSame('not configured', $this->info('')->get()['Amwal environment']);
    }
}
