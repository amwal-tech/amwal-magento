<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Security;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;

/**
 * Per-visitor-address counters in the store's cache. The limits kept in the session only stop a browser
 * that keeps its cookie; a script that drops the cookie on every request gets a fresh session each time,
 * so the same limits are also applied here, by address. Fixed windows: simple, cheap, and good enough
 * to stop bulk guessing; it never blocks a payment in progress.
 */
class RateLimiter
{
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly RemoteAddress $remote
    ) {
    }

    /**
     * Whether this address already used up its allowance in the current window.
     */
    public function blocked(string $bucket, int $max, int $windowSeconds): bool
    {
        return $this->count($bucket, $windowSeconds) >= $max;
    }

    /**
     * Counts one use for this address in the current window.
     */
    public function hit(string $bucket, int $windowSeconds): void
    {
        $this->cache->save(
            (string)($this->count($bucket, $windowSeconds) + 1),
            $this->key($bucket, $windowSeconds),
            [],
            $windowSeconds * 2
        );
    }

    private function count(string $bucket, int $windowSeconds): int
    {
        return (int)$this->cache->load($this->key($bucket, $windowSeconds));
    }

    private function key(string $bucket, int $windowSeconds): string
    {
        $address = (string)$this->remote->getRemoteAddress();

        return 'amwal_rl_' . hash('sha256', $bucket . '|' . $address . '|' . intdiv(time(), max(1, $windowSeconds)));
    }
}
