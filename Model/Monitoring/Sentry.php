<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Monitoring;

use Amwal\Payments\Model\BuildInfo;
use Amwal\Payments\Model\Config\Config;
use Magento\Framework\App\CacheInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The only place that talks to the Sentry SDK.
 *
 * - Soft dependency: without the SDK, or when switched off, every method does nothing.
 * - Isolated: builds its own client and hub instead of calling \Sentry\init(), so a merchant's own
 *   Sentry setup is never replaced, and no global error/exception handlers are installed.
 * - Never throws, never waits long: 2 s timeout, flushed once at shutdown.
 * - Everything is scrubbed in before_send / before_breadcrumb (see Scrubber).
 * - The same problem is reported at most once a minute (per store), so retries cannot flood the quota.
 */
class Sentry
{
    private const RATE_LIMIT_SECONDS = 60;
    private const RATE_LIMIT_PREFIX = 'amwal_sentry_';

    private ?object $hub = null;
    private ?object $client = null;
    private ?array $tags = null;
    private bool $shutdownRegistered = false;

    public function __construct(
        private readonly Config $config,
        private readonly BuildInfo $buildInfo,
        private readonly Scrubber $scrubber,
        private readonly StoreManagerInterface $storeManager,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Why nothing is sent, or null when events are sent.
     */
    public function inactiveReason(): ?string
    {
        return match (true) {
            !$this->config->isMonitoringEnabled() => 'Error monitoring is switched off.',
            $this->config->getMonitoringDsn() === '' => 'The Sentry DSN is missing or invalid.',
            !class_exists(\Sentry\ClientBuilder::class) => 'The Sentry SDK is not installed (composer require sentry/sdk).',
            default => null,
        };
    }

    public function isActive(): bool
    {
        return $this->inactiveReason() === null;
    }

    /**
     * @param array<string, mixed> $context Extra data (cleaned before sending)
     * @param string|null $fingerprint Groups events; defaults to the headline, exception class and message
     * @param string $headline What the code was doing ("Unable to create the Amwal payment link")
     */
    public function captureException(Throwable $exception, array $context = [], ?string $fingerprint = null, string $headline = ''): ?string
    {
        $fingerprint ??= ($headline !== '' ? $headline . ' | ' : '')
            . $exception::class . ': ' . $this->scrubber->fingerprint($exception->getMessage());

        if ($headline !== '') {
            $context['what'] = $headline;
        }

        return $this->send($fingerprint, $context, 'error', true, fn($hub) => $hub->captureException($exception));
    }

    /**
     * @param array<string, mixed> $context
     * @param string $level error|warning|info
     */
    public function captureMessage(string $message, string $level = 'error', array $context = [], ?string $fingerprint = null): ?string
    {
        $fingerprint ??= $this->scrubber->fingerprint($message);

        return $this->send(
            $fingerprint,
            $context,
            $level,
            true,
            fn($hub) => $hub->captureMessage($this->scrubber->scrubString($message), $this->severity($level))
        );
    }

    /**
     * Trail of what happened before an error (not an event by itself).
     *
     * @param array<string, mixed> $data
     */
    public function breadcrumb(string $category, string $message, array $data = [], string $level = 'info'): void
    {
        $hub = $this->hub();
        if ($hub === null) {
            return;
        }

        try {
            $hub->addBreadcrumb(new \Sentry\Breadcrumb(
                $level === 'error' ? \Sentry\Breadcrumb::LEVEL_ERROR : ($level === 'warning' ? \Sentry\Breadcrumb::LEVEL_WARNING : \Sentry\Breadcrumb::LEVEL_INFO),
                \Sentry\Breadcrumb::TYPE_DEFAULT,
                $category,
                $message,
                $data
            ));
        } catch (Throwable) {
            // monitoring must never affect the request
        }
    }

    /**
     * For the admin "Send test event" button: not rate limited, and flushed before returning.
     *
     * @return array{ok: bool, message: string, event_id: ?string}
     */
    public function sendTestEvent(): array
    {
        $reason = $this->inactiveReason();
        if ($reason !== null) {
            return ['ok' => false, 'message' => $reason, 'event_id' => null];
        }

        $id = $this->send(
            'amwal-test-event',
            ['purpose' => 'Test event sent from the Amwal admin settings'],
            'info',
            false,
            fn($hub) => $hub->captureMessage('Amwal test event', $this->severity('info'))
        );

        $this->flush();

        return $id === null
            ? ['ok' => false, 'message' => 'The event could not be created. Check var/log/amwal_payments.log.', 'event_id' => null]
            : ['ok' => true, 'message' => 'Test event sent.', 'event_id' => $id];
    }

    /**
     * True the first time a key is seen in the last minute.
     */
    public function shouldSend(string $key): bool
    {
        $cacheKey = self::RATE_LIMIT_PREFIX . sha1($key);

        if ($this->cache->load($cacheKey) !== false) {
            return false;
        }

        $this->cache->save('1', $cacheKey, [], self::RATE_LIMIT_SECONDS);

        return true;
    }

    /**
     * @param array<string, mixed> $context
     * @param callable(object): mixed $capture
     */
    private function send(string $fingerprint, array $context, string $level, bool $rateLimited, callable $capture): ?string
    {
        $hub = $this->hub();
        if ($hub === null) {
            return null;
        }

        try {
            if ($rateLimited && !$this->shouldSend($this->storeKey() . '|' . $fingerprint)) {
                return null;
            }

            $id = null;
            $hub->withScope(function (\Sentry\State\Scope $scope) use ($hub, $capture, $context, $fingerprint, $level, &$id): void {
                $scope->setLevel($this->severity($level));
                $scope->setFingerprint([$fingerprint]);
                foreach ($this->tags() as $tag => $value) {
                    $scope->setTag($tag, $value);
                }
                foreach ($this->scrubber->scrubArray($context) as $key => $value) {
                    $scope->setExtra((string)$key, $value);
                }

                $result = $capture($hub);
                $id = $result === null ? null : (string)$result;
            });

            return $id;
        } catch (Throwable $e) {
            $this->logger->warning('Amwal monitoring failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Built on first use; null when nothing should be sent.
     */
    private function hub(): ?object
    {
        if ($this->hub !== null) {
            return $this->hub;
        }

        if (!$this->isActive()) {
            return null;
        }

        try {
            $info = $this->buildInfo->get();
            $scrubber = $this->scrubber;

            $this->client = $this->createClient([
                'dsn' => $this->config->getMonitoringDsn(),
                'environment' => (string)($info['Application mode'] ?? 'production'),
                'release' => 'amwal-magento@' . ($info['Plugin version'] ?? 'unknown'),
                'send_default_pii' => false,
                'attach_stacktrace' => true,
                'max_breadcrumbs' => 30,
                'http_timeout' => 2,
                'http_connect_timeout' => 1,
                'in_app_include' => [dirname(__DIR__, 2)],
                'before_send' => static fn(\Sentry\Event $event) => $scrubber->scrubEvent($event),
                'before_breadcrumb' => static fn(\Sentry\Breadcrumb $b) => $scrubber->scrubBreadcrumb($b),
                // No global error handlers (Magento owns them) and no request data (URLs, headers, cookies).
                'integrations' => static fn(array $integrations): array => array_values(array_filter(
                    $integrations,
                    static fn($integration) => !in_array($integration::class, [
                        \Sentry\Integration\ErrorListenerIntegration::class,
                        \Sentry\Integration\ExceptionListenerIntegration::class,
                        \Sentry\Integration\FatalErrorListenerIntegration::class,
                        \Sentry\Integration\RequestIntegration::class,
                    ], true)
                )),
            ]);

            $this->hub = new \Sentry\State\Hub($this->client);

            if (!$this->shutdownRegistered) {
                $this->shutdownRegistered = true;
                register_shutdown_function(fn() => $this->flush());
            }
        } catch (Throwable $e) {
            $this->logger->warning('Amwal monitoring could not start: ' . $e->getMessage());
            $this->hub = null;
        }

        return $this->hub;
    }

    /**
     * Seam for tests (they swap the transport so nothing leaves the machine).
     *
     * @param array<string, mixed> $options
     */
    protected function createClient(array $options): object
    {
        return \Sentry\ClientBuilder::create($options)->getClient();
    }

    private function flush(): void
    {
        try {
            $this->client?->flush(2);
        } catch (Throwable) {
            // nothing to do
        }
    }

    private function severity(string $level): \Sentry\Severity
    {
        return match ($level) {
            'warning' => \Sentry\Severity::warning(),
            'info' => \Sentry\Severity::info(),
            default => \Sentry\Severity::error(),
        };
    }

    /**
     * Where and what this is: plugin build, platform, Amwal environment, store. No personal data.
     *
     * @return array<string, string>
     */
    private function tags(): array
    {
        if ($this->tags !== null) {
            return $this->tags;
        }

        $info = $this->buildInfo->get();
        $tags = [
            'plugin_version' => (string)($info['Plugin version'] ?? ''),
            'build' => (string)($info['Build'] ?? ''),
            'magento' => (string)($info['Magento'] ?? ''),
            'php' => (string)($info['PHP'] ?? ''),
            'amwal_env' => (string)($info['Amwal environment'] ?? ''),
            'checkout_mode' => (string)($info['Checkout mode'] ?? ''),
        ];

        try {
            $store = $this->storeManager->getStore();
            $tags['store_code'] = (string)$store->getCode();
            $tags['website_id'] = (string)$store->getWebsiteId();
            $tags['store_domain'] = (string)parse_url((string)$store->getBaseUrl(), PHP_URL_HOST);
        } catch (Throwable) {
            // no store (CLI, early bootstrap)
        }

        return $this->tags = array_filter($tags, static fn(string $v) => $v !== '');
    }

    private function storeKey(): string
    {
        return $this->tags()['store_domain'] ?? 'cli';
    }
}
