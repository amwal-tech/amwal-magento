<?php
declare(strict_types=1);

namespace Amwal\Payments\Model;

use Amwal\Payments\Model\Config\Config;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;

/**
 * What is installed here, for support: plugin version and build stamp (written when the plugin is
 * deployed, etc/build.json), the platform it runs on and the Amwal environment it talks to. No secrets.
 */
class BuildInfo
{
    public function __construct(
        private readonly Config $config,
        private readonly ProductMetadataInterface $metadata,
        private readonly State $state,
        private readonly string $moduleDir = ''
    ) {
    }

    /**
     * @return array<string, string> label => value, in display order
     */
    public function get(?int $websiteId = null): array
    {
        $dir = $this->moduleDir !== '' ? $this->moduleDir : dirname(__DIR__);
        $build = $this->readJson($dir . '/etc/build.json');
        $composer = $this->readJson($dir . '/composer.json');

        $commit = (string)($build['commit'] ?? '');
        $builtAt = (string)($build['built_at'] ?? '');

        return [
            'Plugin version' => (string)($build['version'] ?? $composer['version'] ?? 'unknown'),
            'Build' => $commit !== '' ? $commit : 'development (no build stamp)',
            'Built at' => $builtAt !== '' ? $builtAt : 'unknown',
            'Magento' => trim($this->metadata->getName() . ' ' . $this->metadata->getEdition() . ' ' . $this->metadata->getVersion()),
            'PHP' => PHP_VERSION,
            'Application mode' => $this->mode(),
            'Amwal environment' => $this->environment($websiteId),
            'API URL' => $this->config->getApiUrl($websiteId),
            'Payment URL' => $this->config->getPayUrl($websiteId),
            'Checkout mode' => $this->config->getCheckoutMode($websiteId),
            'Error monitoring' => $this->monitoring(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }

        $decoded = json_decode((string)file_get_contents($file), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function monitoring(): string
    {
        $dsn = $this->config->getMonitoringDsn();

        return match (true) {
            !$this->config->isMonitoringEnabled() => 'off',
            $dsn === '' => 'on, but the Sentry DSN is missing or invalid',
            !class_exists(\Sentry\ClientBuilder::class) => 'on, but the Sentry SDK is not installed',
            default => 'on (' . (string)parse_url($dsn, PHP_URL_HOST) . ')',
        };
    }

    private function mode(): string
    {
        try {
            return $this->state->getMode();
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    private function environment(?int $websiteId): string
    {
        $key = strtolower($this->config->getMerchantId($websiteId));

        return match (true) {
            $key === '' => 'not configured',
            str_contains($key, 'sandbox') => 'sandbox',
            default => 'production',
        };
    }
}
