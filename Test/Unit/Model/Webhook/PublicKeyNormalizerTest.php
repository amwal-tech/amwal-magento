<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Webhook;

use Amwal\Payments\Model\Webhook\PublicKeyNormalizer;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use phpseclib3\Crypt\RSA;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PublicKeyNormalizerTest extends TestCase
{
    private EncryptorInterface&MockObject $encryptor;
    private PublicKeyNormalizer $normalizer;
    private string $spki;

    protected function setUp(): void
    {
        $this->encryptor = $this->createMock(EncryptorInterface::class);
        $this->normalizer = new PublicKeyNormalizer($this->encryptor);
        $this->spki = (string)RSA::createKey(2048)->getPublicKey()->toString('PKCS8');
    }

    private function body(string $pem): string
    {
        return trim(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem));
    }

    public function testWellFormedKeyIsKeptAsPkcs8(): void
    {
        $this->assertSame($this->spki, $this->normalizer->normalize($this->spki));
    }

    public function testWindowsLineEndingsAndEscapedNewlinesAreFixed(): void
    {
        $crlf = str_replace("\n", "\r\n", $this->spki);
        $escaped = str_replace("\n", '\n', $this->spki);

        $this->assertSame($this->spki, $this->normalizer->normalize($crlf));
        $this->assertSame($this->spki, $this->normalizer->normalize($escaped));
    }

    public function testKeyPastedWithoutHeaderAndFooterIsWrapped(): void
    {
        $this->assertSame($this->spki, $this->normalizer->normalize($this->body($this->spki)));
    }

    public function testPkcs1KeyIsConvertedToPkcs8(): void
    {
        $pkcs1 = (string)RSA::loadPublicKey($this->spki)->toString('PKCS1');

        $this->assertStringContainsString('BEGIN RSA PUBLIC KEY', $pkcs1);
        $this->assertSame($this->spki, $this->normalizer->normalize($pkcs1));
    }

    public function testMissingHeaderIsReported(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('missing the "-----BEGIN PUBLIC KEY-----" header');
        $this->normalizer->normalize($this->body($this->spki) . "\n-----END PUBLIC KEY-----");
    }

    public function testMissingFooterIsReported(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('missing the "-----END PUBLIC KEY-----" footer');
        $this->normalizer->normalize("-----BEGIN PUBLIC KEY-----\n" . $this->body($this->spki));
    }

    public function testGarbageIsRejected(): void
    {
        $this->expectException(LocalizedException::class);
        $this->normalizer->normalize('this is not a key');
    }

    public function testNonRsaKeyIsRejected(): void
    {
        $ec = (string)\phpseclib3\Crypt\EC::createKey('secp256r1')->getPublicKey()->toString('PKCS8');

        $this->expectException(LocalizedException::class);
        $this->normalizer->normalize($ec);
    }

    public function testEncryptedStoredValueFromOlderVersionsIsUnwrapped(): void
    {
        $this->encryptor->method('decrypt')->willReturnMap([['0:3:cipher', $this->spki]]);

        $this->assertSame($this->spki, $this->normalizer->normalize('0:3:cipher'));
        $this->assertSame($this->spki, $this->normalizer->unwrap('0:3:cipher'));
    }

    public function testUnwrapLeavesReadableAndEmptyValuesAlone(): void
    {
        $this->encryptor->expects($this->never())->method('decrypt');

        $this->assertSame($this->spki, $this->normalizer->unwrap($this->spki));
        $this->assertSame('', $this->normalizer->unwrap(''));
    }

    public function testFingerprintIsSha256OfTheNormalizedKey(): void
    {
        $this->assertSame(hash('sha256', $this->spki), $this->normalizer->fingerprint($this->spki));
    }
}
