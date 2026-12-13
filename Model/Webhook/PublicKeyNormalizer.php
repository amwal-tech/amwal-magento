<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Webhook;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA\PublicKey;
use Throwable;

/**
 * Cleans up the webhook public key an admin pastes (ported from V1) and gives it one stable form
 * (PKCS8 PEM), so the signature check always receives a valid key.
 */
class PublicKeyNormalizer
{
    public function __construct(private readonly EncryptorInterface $encryptor)
    {
    }

    /**
     * @throws LocalizedException With a message the admin can act on
     */
    public function normalize(string $key): string
    {
        $clean = $this->unwrap(trim($key));
        $clean = str_replace(["\r\n", '\r\n', '\n', "\r"], "\n", $clean);

        $hasBegin = str_contains($clean, '-----BEGIN');
        $hasEnd = str_contains($clean, '-----END');

        if ($hasEnd && !$hasBegin) {
            throw new LocalizedException(__(
                'Incomplete Public Key: it is missing the "-----BEGIN PUBLIC KEY-----" header. Copy the whole key from the Amwal Merchant Portal.'
            ));
        }

        if ($hasBegin && !$hasEnd) {
            throw new LocalizedException(__(
                'Incomplete Public Key: it is missing the "-----END PUBLIC KEY-----" footer. Copy the whole key from the Amwal Merchant Portal.'
            ));
        }

        if (!$hasBegin) {
            $clean = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(preg_replace('/\s+/', '', $clean), 64, "\n")
                . "-----END PUBLIC KEY-----\n";
        }

        try {
            $loaded = PublicKeyLoader::load($clean);
        } catch (Throwable $e) {
            throw new LocalizedException(__('Invalid RSA Public Key format: %1', $e->getMessage()));
        }

        if (!$loaded instanceof PublicKey) {
            throw new LocalizedException(__('The provided key is not a valid RSA Public Key.'));
        }

        return $loaded->toString('PKCS8');
    }

    /**
     * Older versions stored the key encrypted; return the readable PEM (or the value unchanged).
     */
    public function unwrap(string $value): string
    {
        if ($value === '' || str_contains($value, '-----')) {
            return $value;
        }

        for ($i = 0; $i < 3; $i++) {
            $decrypted = trim((string)$this->encryptor->decrypt($value));
            if ($decrypted === '' || $decrypted === $value) {
                break;
            }
            $value = $decrypted;
            if (str_contains($value, '-----')) {
                break;
            }
        }

        return $value;
    }

    /**
     * Fingerprint of the normalized key (same definition as V1).
     */
    public function fingerprint(string $normalizedPem): string
    {
        return hash('sha256', $normalizedPem);
    }
}
