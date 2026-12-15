<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\Webhook;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Crypt\RSA;
use phpseclib3\Crypt\RSA\PublicKey;
use Throwable;

/**
 * Verifies the RSA-PSS (SHA-256) signature Amwal sends in the X-Signature header.
 *
 * Amwal signs a canonical JSON of 7 fields (not the whole body), produced like Python's
 * json.dumps(sort_keys=True): keys sorted, ", " and ": " separators. In the live webhook the
 * transaction id is called "id" while the signature calls it "transaction_id".
 *
 * Whether non-ASCII characters (Arabic names) are escaped is not documented, so both
 * encodings are tried; both are only accepted with a valid signature, which is safe.
 */
class SignatureVerifier
{
    /** Salt lengths seen from Amwal's Python signer: PSS.MAX_LENGTH for 2048-bit keys, then digest length. */
    private const SALT_LENGTHS = [222, 32];

    /**
     * @param string $rawBody The exact HTTP body
     * @param string $signature Base64 X-Signature header
     * @param string $publicKey PEM public key
     */
    public function verify(string $rawBody, string $signature, string $publicKey): bool
    {
        if ($rawBody === '' || $signature === '' || trim($publicKey) === '') {
            return false;
        }

        $signatureBytes = base64_decode($signature, true);
        if ($signatureBytes === false || $signatureBytes === '') {
            return false;
        }

        try {
            $key = PublicKeyLoader::load(trim($publicKey));
            if (!$key instanceof PublicKey) {
                return false;
            }

            $signed = $this->signedFields($rawBody);
            if ($signed === null) {
                return false;
            }

            foreach ($this->candidates($signed) as $message) {
                foreach (self::SALT_LENGTHS as $salt) {
                    $ok = $key->withPadding(RSA::SIGNATURE_PSS)
                        ->withHash('sha256')
                        ->withMGFHash('sha256')
                        ->withSaltLength($salt)
                        ->verify($message, $signatureBytes);

                    if ($ok) {
                        return true;
                    }
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function signedFields(string $rawBody): ?array
    {
        $envelope = json_decode($rawBody, true);
        if (!is_array($envelope) || !is_array($envelope['data'] ?? null)) {
            return null;
        }

        $data = $envelope['data'];

        $signed = [
            'amount' => $data['amount'] ?? null,
            'client_first_name' => $data['client_first_name'] ?? null,
            'client_last_name' => $data['client_last_name'] ?? null,
            'payment_link_id' => $data['payment_link_id'] ?? null,
            'payment_option' => $data['payment_option'] ?? null,
            'status' => $data['status'] ?? null,
            'transaction_id' => $data['id'] ?? null,
        ];
        ksort($signed);

        return $signed;
    }

    /**
     * Amwal signs the amount as a decimal string ("29.00000"), but the JSON body may carry it as a
     * number, which PHP decodes to a float and loses the formatting. So numeric amounts are also
     * tried as 5-, 2- and 0-decimal strings. Every variant still needs a valid signature.
     *
     * @param array<string, mixed> $signed
     * @return string[]
     */
    private function candidates(array $signed): array
    {
        $amounts = [$signed['amount']];
        if (is_int($signed['amount']) || is_float($signed['amount'])) {
            foreach ([5, 2, 0] as $decimals) {
                $amounts[] = number_format((float)$signed['amount'], $decimals, '.', '');
            }
        }

        $flagSets = [
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            JSON_UNESCAPED_SLASHES,
        ];

        $candidates = [];
        foreach ($amounts as $amount) {
            foreach ($flagSets as $flags) {
                $parts = [];
                foreach (array_merge($signed, ['amount' => $amount]) as $key => $value) {
                    $parts[] = json_encode($key, $flags) . ': ' . json_encode($value, $flags);
                }
                $candidates[] = '{' . implode(', ', $parts) . '}';
            }
        }

        return array_values(array_unique($candidates));
    }
}
