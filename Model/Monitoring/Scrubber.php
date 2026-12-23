<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Monitoring;

use Amwal\Payments\Logger\Log;
use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * Removes secrets and personal data from anything that is sent to Sentry, and turns messages into
 * stable fingerprints. Applied to every event and breadcrumb right before it leaves the server, so a
 * call site that forgets to clean its context cannot leak.
 */
class Scrubber
{
    private const MAX_STRING = 500;
    private const REDACTED = '***';

    /** Merchant keys, e.g. sandbox-amwal-b87482f2-55da-4... */
    private const PATTERNS = [
        '/(?:sandbox|prod)-amwal-[A-Za-z0-9-]+/i' => '[merchant-key]',
        '/\b(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}/i' => '[secret]',
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]{12,}/i' => 'Bearer [token]',
        '/-----BEGIN [A-Z ]+-----.*?-----END [A-Z ]+-----/s' => '[pem]',
        '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[email]',
        '/(?<![\w])\+\d{8,15}\b/' => '[phone]',
        '/(?<![\w.-])0\d{9,10}(?![\w-])/' => '[phone]',
        '/(?<![\w-])\d{13,19}(?![\w-])/' => '[number]',
        '/([?&]reference=)[A-Za-z0-9_-]+/i' => '$1[token]',
    ];

    public function scrubString(string $value): string
    {
        foreach (self::PATTERNS as $pattern => $replacement) {
            $value = (string)preg_replace($pattern, $replacement, $value);
        }

        return mb_strlen($value) > self::MAX_STRING ? mb_substr($value, 0, self::MAX_STRING) . '…' : $value;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public function scrubArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), Log::SENSITIVE_KEYS, true)) {
                $data[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = $this->scrubArray($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->scrubString($value);
            }
        }

        return $data;
    }

    /**
     * Same root cause, same string: ids and numbers are replaced so that retries and different
     * payments group into one issue.
     */
    public function fingerprint(string $message): string
    {
        $message = strtolower($message);
        $message = (string)preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '{id}', $message);
        $message = (string)preg_replace('/\b[0-9a-f]{16,}\b/', '{id}', $message);
        $message = (string)preg_replace('/\d+/', '{n}', $message);

        return trim((string)preg_replace('/\s+/', ' ', $message));
    }

    /**
     * Last line of defence, used as Sentry's before_send: no request, no user, everything else cleaned.
     */
    public function scrubEvent(Event $event): Event
    {
        $event->setRequest([]);
        $event->setUser(null);

        if ($event->getMessage() !== null) {
            $event->setMessage($this->scrubString($event->getMessage()));
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue($this->scrubString($exception->getValue()));
        }

        $event->setExtra($this->scrubArray($event->getExtra()));

        $event->setBreadcrumb(array_map(fn(Breadcrumb $b) => $this->scrubBreadcrumb($b), $event->getBreadcrumbs()));

        return $event;
    }

    public function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        return new Breadcrumb(
            $breadcrumb->getLevel(),
            $breadcrumb->getType(),
            $breadcrumb->getCategory(),
            $message === null ? null : $this->scrubString($message),
            $this->scrubArray($breadcrumb->getMetadata()),
            $breadcrumb->getTimestamp()
        );
    }
}
