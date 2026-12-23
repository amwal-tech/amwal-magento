<?php
declare(strict_types=1);

namespace Amwal\Payments\Logger;

use Amwal\Payments\Model\Config\Config;
use Amwal\Payments\Model\Monitoring\Sentry;
use Psr\Log\LoggerInterface;
use Stringable;
use Throwable;

/**
 * Amwal logger facade.
 *
 * - info/warning/error are always written.
 * - debug is only written when "Debug Mode" is enabled in the admin.
 * - sensitive context values (keys, signatures, card data...) are masked.
 */
class Log
{
    private const REDACTED = '***';

    public const SENSITIVE_KEYS = [
        'secret_key',
        'secret',
        'authorization',
        'x-amwal-key',
        'x-amwal-signature',
        'signature',
        'public_key',
        'webhook_public_key',
        'token',
        'session_token',
        'number',
        'card_number',
        'card_holder',
        'card_last_4_digits',
        'client_email',
        'client_phone_number',
        'password',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly Config $config,
        private readonly Sentry $monitoring
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function debug(string|Stringable $message, array $context = []): void
    {
        if ($this->config->isDebugMode()) {
            $this->logger->debug($message, $this->sanitize($context));
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string|Stringable $message, array $context = []): void
    {
        $context = $this->sanitize($context);
        $this->logger->info($message, $context);
        $this->monitoring->breadcrumb('amwal', (string)$message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string|Stringable $message, array $context = []): void
    {
        $context = $this->sanitize($context);
        $this->logger->warning($message, $context);
        $this->monitoring->breadcrumb('amwal', (string)$message, $context, 'warning');
    }

    /**
     * A problem somebody has to look at: logged and reported to error monitoring.
     *
     * @param array<string, mixed> $context
     */
    public function error(string|Stringable $message, array $context = []): void
    {
        $context = $this->sanitize($context);
        $this->logger->error($message, $context);
        $this->monitoring->breadcrumb('amwal', (string)$message, $context, 'error');
        $this->monitoring->captureMessage((string)$message, 'error', $context);
    }

    /**
     * A warning that is also worth reporting (unusual, but not an error): logged at warning level and
     * sent to error monitoring as a warning.
     *
     * @param array<string, mixed> $context
     */
    public function notify(string|Stringable $message, array $context = []): void
    {
        $context = $this->sanitize($context);
        $this->logger->warning($message, $context);
        $this->monitoring->breadcrumb('amwal', (string)$message, $context, 'warning');
        $this->monitoring->captureMessage((string)$message, 'warning', $context);
    }

    /**
     * Log an exception with its trace (trace only in debug mode) and report it to error monitoring.
     *
     * @param array<string, mixed> $context
     */
    public function exception(Throwable $exception, string $message = '', array $context = []): void
    {
        $context['exception'] = [
            'class' => $exception::class,
            'message' => $exception->getMessage(),
            'file' => $exception->getFile() . ':' . $exception->getLine(),
        ];

        if ($this->config->isDebugMode()) {
            $context['exception']['trace'] = $exception->getTraceAsString();
        }

        $context = $this->sanitize($context);
        $headline = $message !== '' ? $message : $exception->getMessage();

        $this->logger->error($headline, $context);
        $this->monitoring->breadcrumb('amwal', $headline, $context, 'error');
        $this->monitoring->captureException($exception, $context, null, $message);
    }

    /**
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private function sanitize(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $context[$key] = self::REDACTED;
                continue;
            }

            if (is_array($value)) {
                $context[$key] = $this->sanitize($value);
            }
        }

        return $context;
    }
}
