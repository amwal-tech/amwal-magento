<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Webhook;

use Amwal\Payments\Exception\AmwalNetworkException;
use Amwal\Payments\Logger\Log;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Order\FinalizeResult;
use Amwal\Payments\Model\Order\PaymentFinalizer;
use Amwal\Payments\Model\Payment;
use Amwal\Payments\Model\Webhook\PublicKeyNormalizer;
use Amwal\Payments\Model\Webhook\SignatureVerifier;
use Amwal\Payments\Model\Webhook\WebhookLog;
use Amwal\Payments\Model\Webhook\WebhookProcessor;
use Magento\Framework\Webapi\Exception as WebapiException;
use Magento\Framework\Webapi\Rest\Request;
use Magento\Sales\Api\Data\OrderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WebhookProcessorTest extends TestCase
{
    private Request&MockObject $request;
    private SignatureVerifier&MockObject $verifier;
    private PaymentFinalizer&MockObject $finalizer;
    private Config&MockObject $config;
    private WebhookLog&MockObject $webhookLog;
    private PublicKeyNormalizer&MockObject $keys;
    private WebhookProcessor $processor;

    protected function setUp(): void
    {
        $this->request = $this->createMock(Request::class);
        $this->verifier = $this->createMock(SignatureVerifier::class);
        $this->finalizer = $this->createMock(PaymentFinalizer::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('getWebhookPublicKey')->willReturn('PEM');
        $this->webhookLog = $this->createMock(WebhookLog::class);
        $this->keys = $this->createMock(PublicKeyNormalizer::class);
        $this->keys->method('unwrap')->willReturnArgument(0);
        $this->request->method('getHeader')->willReturnCallback(
            fn(string $name) => ['X-Signature' => 'sig', 'X-API-Key' => 'fp123'][$name] ?? false
        );

        $this->processor = new WebhookProcessor(
            $this->request,
            $this->verifier,
            $this->keys,
            $this->finalizer,
            $this->webhookLog,
            $this->config,
            $this->createMock(Log::class)
        );
    }

    private function body(array $data = []): void
    {
        $this->request->method('getContent')->willReturn(json_encode([
            'event_type' => 'order.success',
            'data' => $data + ['id' => 'txn_1234567890', 'payment_link_id' => 'link_1234567890'],
        ]));
    }

    private function payment(): Payment
    {
        $payment = (new \ReflectionClass(Payment::class))->newInstanceWithoutConstructor();
        $payment->setData(['id' => 1, 'website_id' => 4]);

        return $payment;
    }

    private function assertHttp(int $code, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected a WebapiException');
        } catch (WebapiException $e) {
            $this->assertSame($code, $e->getHttpCode());
        }
    }

    private function expiredBody(): void
    {
        $this->request->method('getContent')->willReturn(json_encode([
            'event_type' => 'payment_link.expired',
            'data' => ['payment_link_id' => 'link_1234567890', 'status' => 'Expired', 'amount' => '100.00'],
        ]));
    }

    public function testExpiredEventClosesThePaymentEvenWithoutAValidSignatureOrTransaction(): void
    {
        $this->expiredBody();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(false);
        $this->finalizer->expects($this->once())->method('expire')->with('link_1234567890')->willReturn('expired');
        $this->finalizer->expects($this->never())->method('finalize');

        $this->assertSame('expired', $this->processor->execute());
    }

    public function testExpiredEventOfAnUnknownLinkIsAcknowledged(): void
    {
        $this->expiredBody();
        $this->finalizer->method('locate')->willReturn(null);
        $this->finalizer->expects($this->never())->method('expire');

        $this->assertStringStartsWith('ignored', $this->processor->execute());
    }

    public function testExpiredEventIsRetriedWhenAmwalCannotBeReached(): void
    {
        $this->expiredBody();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->finalizer->method('expire')->willThrowException(new AmwalNetworkException('down'));

        $this->assertHttp(503, fn() => $this->processor->execute());
    }

    public function testNotJsonIs400(): void
    {
        $this->request->method('getContent')->willReturn('garbage');

        $this->assertHttp(400, fn() => $this->processor->execute());
    }

    public function testEventWithoutPaymentLinkIsAcknowledgedAndIgnored(): void
    {
        $this->body(['payment_link_id' => null]);
        $this->finalizer->expects($this->never())->method('locate');
        $this->finalizer->expects($this->never())->method('finalize');

        $this->assertStringStartsWith('ignored', $this->processor->execute());
    }

    public function testUnknownLinkIsAcknowledgedWithoutCallingAmwal(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn(null);
        $this->finalizer->expects($this->never())->method('finalize');

        $this->assertStringStartsWith('ignored', $this->processor->execute());
    }

    public function testBadSignatureIs401AndAmwalIsNeverCalled(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(false);
        $this->finalizer->expects($this->never())->method('finalize');

        $this->assertHttp(401, fn() => $this->processor->execute());
    }

    public function testSignatureIsCheckedWithTheKeyOfThePaymentsWebsite(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->config = $this->createMock(Config::class);
        $this->config->expects($this->once())->method('getWebhookPublicKey')->with(4)->willReturn('PEM');
        $this->verifier->method('verify')->willReturn(false);
        $processor = new WebhookProcessor(
            $this->request,
            $this->verifier,
            $this->keys,
            $this->finalizer,
            $this->webhookLog,
            $this->config,
            $this->createMock(Log::class)
        );

        $this->assertHttp(401, fn() => $processor->execute());
    }

    public function testPaidIs200(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(true);
        $this->finalizer->expects($this->once())->method('finalize')
            ->with('txn_1234567890', null, 'link_1234567890')
            ->willReturn(FinalizeResult::paid($this->createMock(OrderInterface::class)));

        $this->assertSame('paid', $this->processor->execute());
    }

    public function testFailedAndReviewAreAcknowledgedWithoutRetry(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(true);
        $this->finalizer->method('finalize')->willReturn(FinalizeResult::review('x'));

        $this->assertSame('review', $this->processor->execute());
    }

    public function testRefundedIs200(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(true);
        $this->finalizer->method('finalize')->willReturn(FinalizeResult::refunded());

        $this->assertSame('refunded', $this->processor->execute());
    }

    public function testPendingAsksAmwalToRetryWith503(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(true);
        $this->finalizer->method('finalize')->willReturn(FinalizeResult::pending());

        $this->assertHttp(503, fn() => $this->processor->execute());
    }

    public function testAmwalOutageAsksForRetryWith503(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(true);
        $this->finalizer->method('finalize')->willThrowException(new AmwalNetworkException('down'));

        $this->assertHttp(503, fn() => $this->processor->execute());
    }

    public function testMissingPublicKeyIs401(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $config = $this->createMock(Config::class);
        $config->method('getWebhookPublicKey')->willReturn('  ');
        $processor = new WebhookProcessor(
            $this->request,
            $this->verifier,
            $this->keys,
            $this->finalizer,
            $this->webhookLog,
            $config,
            $this->createMock(Log::class)
        );
        $this->verifier->expects($this->never())->method('verify');
        $this->finalizer->expects($this->never())->method('finalize');

        $this->assertHttp(401, fn() => $processor->execute());
    }

    public function testEveryOutcomeIsRecordedWithSignatureResultAndApiKeyHeader(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(true);
        $this->finalizer->method('finalize')->willReturn(FinalizeResult::refunded());
        $this->webhookLog->expects($this->once())->method('record')->with(
            'order.success',
            $this->arrayHasKey('payment_link_id'),
            'fp123',
            true,
            'txn_1234567890',
            null,
            true,
            'refunded'
        );

        $this->processor->execute();
    }

    public function testRejectedSignatureIsRecordedAsUnverified(): void
    {
        $this->body();
        $this->finalizer->method('locate')->willReturn($this->payment());
        $this->verifier->method('verify')->willReturn(false);
        $this->webhookLog->expects($this->once())->method('record')->with(
            'order.success',
            $this->anything(),
            'fp123',
            false,
            'txn_1234567890',
            null,
            false,
            $this->stringContains('HTTP 401')
        );

        $this->assertHttp(401, fn() => $this->processor->execute());
    }
}
