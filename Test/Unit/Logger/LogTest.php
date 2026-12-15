<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Logger;

use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Monitoring\Sentry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LogTest extends TestCase
{
    private LoggerInterface&MockObject $logger;
    private Sentry&MockObject $monitoring;
    private Config&MockObject $config;
    private Log $log;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->monitoring = $this->createMock(Sentry::class);
        $this->config = $this->createMock(Config::class);
        $this->log = new Log($this->logger, $this->config, $this->monitoring);
    }

    public function testErrorIsLoggedAndReportedWithSecretsMasked(): void
    {
        $this->logger->expects($this->once())->method('error')
            ->with('Boom', ['secret_key' => '***', 'quote_id' => 5]);
        $this->monitoring->expects($this->once())->method('captureMessage')
            ->with('Boom', 'error', ['secret_key' => '***', 'quote_id' => 5]);

        $this->log->error('Boom', ['secret_key' => 'topsecret', 'quote_id' => 5]);
    }

    public function testWarningAndInfoOnlyLeaveABreadcrumb(): void
    {
        $this->monitoring->expects($this->never())->method('captureMessage');
        $this->monitoring->expects($this->never())->method('captureException');
        $this->monitoring->expects($this->exactly(2))->method('breadcrumb');

        $this->log->warning('careful');
        $this->log->info('fyi');
    }

    public function testNotifyIsAWarningThatIsAlsoReported(): void
    {
        $this->logger->expects($this->once())->method('warning');
        $this->monitoring->expects($this->once())->method('captureMessage')->with('Odd', 'warning', []);

        $this->log->notify('Odd');
    }

    public function testExceptionIsReportedOnceAsAnException(): void
    {
        $e = new \RuntimeException('API error (500): boom');

        $this->logger->expects($this->once())->method('error');
        $this->monitoring->expects($this->never())->method('captureMessage');
        $this->monitoring->expects($this->once())->method('captureException')
            ->with($e, $this->anything(), null, 'Unable to create the Amwal payment link');

        $this->log->exception($e, 'Unable to create the Amwal payment link', ['quote_id' => 5]);
    }

    public function testDebugIsSilentUnlessDebugModeIsOn(): void
    {
        $this->config->method('isDebugMode')->willReturn(false);
        $this->logger->expects($this->never())->method('debug');
        $this->monitoring->expects($this->never())->method('breadcrumb');

        $this->log->debug('details');
    }
}
