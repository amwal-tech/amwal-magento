<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Plugin;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Model\Monitoring\Sentry;
use Amwal\Payments\Plugin\ReportUncaughtException;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Http;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ReportUncaughtExceptionTest extends TestCase
{
    private Sentry&MockObject $monitoring;
    private ReportUncaughtException $plugin;

    protected function setUp(): void
    {
        $this->monitoring = $this->createMock(Sentry::class);
        $this->plugin = new ReportUncaughtException($this->monitoring);
    }

    private function handle(\Exception $e): void
    {
        $this->plugin->beforeCatchException($this->createMock(Http::class), $this->createMock(Bootstrap::class), $e);
    }

    public function testExceptionOfThisModuleIsReported(): void
    {
        $this->monitoring->expects($this->once())->method('captureException');

        $this->handle(new AmwalApiException('API error (500): boom'));
    }

    public function testExceptionWrappedAroundOurExceptionIsReported(): void
    {
        $this->monitoring->expects($this->once())->method('captureException');

        $this->handle(new \RuntimeException('outer', 0, new AmwalApiException('inner')));
    }

    public function testForeignExceptionIsIgnored(): void
    {
        $this->monitoring->expects($this->never())->method('captureException');

        $this->handle(new \RuntimeException('somebody else\'s problem'));
    }
}
