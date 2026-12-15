<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Monitoring;

use Amwal\Payments\Model\BuildInfo;
use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Monitoring\Scrubber;
use Amwal\Payments\Model\Monitoring\Sentry;
use Magento\Framework\App\CacheInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\Options;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportFactoryInterface;
use Sentry\Transport\TransportInterface;
use Psr\Log\LoggerInterface;

class SentryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(\Sentry\Transport\TransportInterface::class)) {
            $this->markTestSkipped('sentry/sdk is an optional dependency and is not installed.');
        }
    }

    /** @var array<string, string> */
    private array $cache = [];

    private function sentry(bool $enabled, string $dsn): Sentry
    {
        $config = $this->createMock(Config::class);
        $config->method('isMonitoringEnabled')->willReturn($enabled);
        $config->method('getMonitoringDsn')->willReturn($dsn);

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn(string $key) => $this->cache[$key] ?? false);
        $cache->method('save')->willReturnCallback(function (string $data, string $key): bool {
            $this->cache[$key] = $data;

            return true;
        });

        return new Sentry(
            $config,
            $this->createMock(BuildInfo::class),
            new Scrubber(),
            $this->createMock(StoreManagerInterface::class),
            $cache,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testSwitchedOffDoesNothing(): void
    {
        $sentry = $this->sentry(false, 'https://abc123@sentry.example.com/1');

        $this->assertFalse($sentry->isActive());
        $this->assertSame('Error monitoring is switched off.', $sentry->inactiveReason());
        $this->assertNull($sentry->captureException(new \RuntimeException('x')));
        $this->assertNull($sentry->captureMessage('x'));
        $this->assertFalse($sentry->sendTestEvent()['ok']);
    }

    public function testMissingDsnDoesNothing(): void
    {
        $sentry = $this->sentry(true, '');

        $this->assertSame('The Sentry DSN is missing or invalid.', $sentry->inactiveReason());
        $this->assertNull($sentry->captureMessage('x'));
        $this->assertSame('The Sentry DSN is missing or invalid.', $sentry->sendTestEvent()['message']);
    }

    public function testBreadcrumbWhenInactiveIsANoOp(): void
    {
        $this->sentry(false, '')->breadcrumb('amwal', 'hello', ['a' => 1]);

        $this->addToAssertionCount(1);
    }

    public function testTheSameProblemIsOnlyReportedOncePerMinute(): void
    {
        $sentry = $this->sentry(true, 'https://abc123@sentry.example.com/1');

        $this->assertTrue($sentry->shouldSend('store|api error'));
        $this->assertFalse($sentry->shouldSend('store|api error'));
        $this->assertTrue($sentry->shouldSend('store|another problem'));
        $this->assertTrue($sentry->shouldSend('other-store|api error'));
    }

    /**
     * SDK 4 transports return a Result, SDK 3 a Guzzle promise: build the one that fits the installed SDK.
     */
    private function recordingTransport(): TransportInterface
    {
        if (class_exists(Result::class)) {
            return new class implements TransportInterface {
                /** @var Event[] */
                public array $events = [];

                public function send(Event $event): Result
                {
                    $this->events[] = $event;

                    return new Result(ResultStatus::success(), $event);
                }

                public function close(?int $timeout = null): Result
                {
                    return new Result(ResultStatus::success());
                }
            };
        }

        return new class implements TransportInterface {
            /** @var Event[] */
            public array $events = [];

            public function send(Event $event): \GuzzleHttp\Promise\PromiseInterface
            {
                $this->events[] = $event;

                return new \GuzzleHttp\Promise\FulfilledPromise(new \Sentry\Response(\Sentry\ResponseStatus::success(), $event));
            }

            public function close(?int $timeout = null): \GuzzleHttp\Promise\PromiseInterface
            {
                return new \GuzzleHttp\Promise\FulfilledPromise(true);
            }
        };
    }

    /**
     * Runs the real SDK pipeline (client, scope, before_send scrubbing) with a transport that records
     * events instead of sending them.
     */
    private function recording(): array
    {
        $transport = $this->recordingTransport();
        // SDK 3 builds the transport through a factory, SDK 4 takes the transport itself.
        $factory = interface_exists(TransportFactoryInterface::class)
            ? new class($transport) implements TransportFactoryInterface {
                public function __construct(private readonly TransportInterface $transport)
                {
                }

                public function create(Options $options): TransportInterface
                {
                    return $this->transport;
                }
            }
            : null;

        $config = $this->createMock(Config::class);
        $config->method('isMonitoringEnabled')->willReturn(true);
        $config->method('getMonitoringDsn')->willReturn('https://abc123@sentry.example.com/1');
        $info = $this->createMock(BuildInfo::class);
        $info->method('get')->willReturn([
            'Plugin version' => '2.0.0', 'Build' => 'abc1234', 'Magento' => 'Magento Community 2.4.7',
            'PHP' => '8.3', 'Amwal environment' => 'sandbox', 'Checkout mode' => 'modal', 'Application mode' => 'production',
        ]);
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getCode')->willReturn('default');
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getBaseUrl')->willReturn('https://store.amwal.tech/');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn(string $key) => $this->cache[$key] ?? false);
        $cache->method('save')->willReturnCallback(function (string $data, string $key): bool {
            $this->cache[$key] = $data;

            return true;
        });

        $sentry = new class($config, $info, new Scrubber(), $stores, $cache, $this->createMock(LoggerInterface::class), $transport, $factory) extends Sentry {
            public function __construct(Config $c, BuildInfo $b, Scrubber $s, StoreManagerInterface $m, CacheInterface $ca, LoggerInterface $l, private readonly TransportInterface $transport, private readonly ?object $factory)
            {
                parent::__construct($c, $b, $s, $m, $ca, $l);
            }

            protected function createClient(array $options): object
            {
                $builder = \Sentry\ClientBuilder::create($options);
                method_exists($builder, 'setTransport')
                    ? $builder->setTransport($this->transport)
                    : $builder->setTransportFactory($this->factory);

                return $builder->getClient();
            }
        };

        return [$sentry, $transport];
    }

    public function testExceptionReachesTheTransportScrubbedAndTagged(): void
    {
        [$sentry, $transport] = $this->recording();

        $sentry->breadcrumb('amwal', 'customer mardi@amwal.tech started a payment');
        $id = $sentry->captureException(
            new \RuntimeException('API error (400): bad phone +966512332144 for 83f8d9cf-7618-40a9-8fdf-54c4c4a0365c'),
            ['quote_id' => 55, 'client_phone_number' => '+966512332144', 'note' => 'ask mardi@amwal.tech'],
            null,
            'Unable to create the Amwal payment link'
        );

        $this->assertNotNull($id);
        $this->assertCount(1, $transport->events);
        $event = $transport->events[0];

        $this->assertSame('amwal-magento@2.0.0', $event->getRelease());
        $this->assertSame('production', $event->getEnvironment());
        $this->assertSame('2.0.0', $event->getTags()['plugin_version']);
        $this->assertSame('sandbox', $event->getTags()['amwal_env']);
        $this->assertSame('store.amwal.tech', $event->getTags()['store_domain']);
        $this->assertSame(
            ['Unable to create the Amwal payment link | RuntimeException: api error ({n}): bad phone +{n} for {id}'],
            $event->getFingerprint()
        );

        $extra = $event->getExtra();
        $this->assertSame(55, $extra['quote_id']);
        $this->assertSame('***', $extra['client_phone_number']);
        $this->assertSame('ask [email]', $extra['note']);
        $this->assertSame('Unable to create the Amwal payment link', $extra['what']);

        $this->assertStringNotContainsString('+966512332144', $event->getExceptions()[0]->getValue());
        $this->assertStringContainsString('83f8d9cf-7618-40a9-8fdf-54c4c4a0365c', $event->getExceptions()[0]->getValue());
        $this->assertSame([], $event->getRequest());
        $this->assertNull($event->getUser());
        $this->assertSame('customer [email] started a payment', $event->getBreadcrumbs()[0]->getMessage());
    }

    public function testTheSameProblemIsNotSentTwiceInAMinute(): void
    {
        [$sentry, $transport] = $this->recording();

        $sentry->captureMessage('Amwal payment needs manual review', 'error', ['payment_link_id' => 'a']);
        $sentry->captureMessage('Amwal payment needs manual review', 'error', ['payment_link_id' => 'b']);

        $this->assertCount(1, $transport->events);
    }

    public function testTestEventIsNotRateLimited(): void
    {
        [$sentry, $transport] = $this->recording();

        $first = $sentry->sendTestEvent();
        $second = $sentry->sendTestEvent();

        $this->assertTrue($first['ok']);
        $this->assertNotNull($first['event_id']);
        $this->assertTrue($second['ok']);
        $this->assertCount(2, $transport->events);
    }
}
