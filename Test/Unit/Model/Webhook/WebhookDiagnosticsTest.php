<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Webhook;

use Amwal\Payments\Exception\AmwalApiException;
use Amwal\Payments\Model\Client\AmwalApiClient;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Webhook\EndpointUrl;
use Amwal\Payments\Model\Webhook\WebhookDiagnostics;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WebhookDiagnosticsTest extends TestCase
{
    private AmwalApiClient&MockObject $client;
    private Config&MockObject $config;
    private WebhookDiagnostics $diagnostics;

    protected function setUp(): void
    {
        $this->client = $this->createMock(AmwalApiClient::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('getSecretKey')->willReturn('secret');
        $this->config->method('getMerchantId')->willReturn('prod-amwal-123');

        $endpoint = $this->createMock(EndpointUrl::class);
        $endpoint->method('get')->willReturn('https://shop.test/rest/V1/amwal/webhook');

        $this->diagnostics = new WebhookDiagnostics($this->client, $endpoint, $this->config);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function response(array $overrides = []): array
    {
        return $overrides + [
            'merchant' => ['name' => 'Shop'],
            'api_key' => ['key_fingerprint' => 'abc', 'type' => 'production', 'is_active' => true],
            'webhook_endpoint' => ['url' => 'https://shop.test/rest/V1/amwal/webhook', 'is_active' => true],
            'webhook_events' => ['order.success', 'order.failed', 'order.updated'],
        ];
    }

    public function testEverythingMatchesGivesNoWarnings(): void
    {
        $this->client->method('getWebhookDetails')->willReturn($this->response());

        $report = $this->diagnostics->check('PEM');

        $this->assertSame([], $report['warnings']);
        $this->assertTrue($report['url_matches']);
        $this->assertTrue($report['env_matches']);
        $this->assertSame('Shop', $report['merchant_name']);
        $this->assertSame(['order.success', 'order.updated'], $report['required_events']);
        $this->assertSame(['order.success', 'order.failed', 'order.updated', 'payment_link.expired'], $report['handled_events']);
        $this->assertSame(['payment_link.expired'], $report['recommended_events']);
    }

    public function testEachProblemProducesAWarning(): void
    {
        $this->client->method('getWebhookDetails')->willReturn($this->response([
            'api_key' => ['type' => 'sandbox', 'is_active' => false],
            'webhook_endpoint' => ['url' => 'http://other.test/hook', 'is_active' => false],
            'webhook_events' => ['order.failed'],
        ]));

        $warnings = implode("\n", $this->diagnostics->check('PEM')['warnings']);

        foreach (['inactive', 'URL mismatch', 'insecure HTTP', 'disabled', 'order.success', 'order.updated', 'Environment mismatch'] as $needle) {
            $this->assertStringContainsString($needle, $warnings, $needle);
        }
    }

    public function testMissingUrlAndEventsAreReported(): void
    {
        $this->client->method('getWebhookDetails')->willReturn($this->response([
            'webhook_endpoint' => [],
            'webhook_events' => [],
        ]));

        $warnings = implode("\n", $this->diagnostics->check('PEM')['warnings']);

        $this->assertStringContainsString('No webhook URL', $warnings);
        $this->assertStringContainsString('No webhook events', $warnings);
    }

    public function testUrlComparisonIgnoresCaseAndTrailingSlash(): void
    {
        $this->client->method('getWebhookDetails')->willReturn($this->response([
            'webhook_endpoint' => ['url' => 'HTTPS://Shop.test/rest/V1/amwal/webhook/', 'is_active' => true],
        ]));

        $this->assertTrue($this->diagnostics->check('PEM')['url_matches']);
    }

    public function testAmwalErrorMessageIsPassedOn(): void
    {
        $this->client->method('getWebhookDetails')
            ->willThrowException(new AmwalApiException('API error (404)', 404, ['detail' => 'No webhook for this key']));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('No webhook for this key');
        $this->diagnostics->check('PEM');
    }

    public function testAProductionKeyOfAnInactiveMerchantGetsAnExplanation(): void
    {
        $this->client->method('getWebhookDetails')->willThrowException(new AmwalApiException(
            'API error (403)',
            403,
            ['detail' => 'Cannot access production webhook because merchant is not activated']
        ));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('until this merchant is activated for production');
        $this->diagnostics->check('PEM');
    }

    public function testCredentialsAreRequiredFirst(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getSecretKey')->willReturn('');
        $config->method('getMerchantId')->willReturn('x');
        $this->client->expects($this->never())->method('getWebhookDetails');

        $this->expectException(LocalizedException::class);
        (new WebhookDiagnostics($this->client, $this->createMock(EndpointUrl::class), $config))->check('PEM');
    }
}
