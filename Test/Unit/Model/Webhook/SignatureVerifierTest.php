<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Webhook;

use Amwal\Payments\Model\Webhook\SignatureVerifier;
use phpseclib3\Crypt\RSA;
use PHPUnit\Framework\TestCase;

class SignatureVerifierTest extends TestCase
{
    private string $publicPem;
    private $private;

    protected function setUp(): void
    {
        $this->private = RSA::createKey(2048);
        $this->publicPem = (string)$this->private->getPublicKey();
    }

    private function body(array $overrides = []): string
    {
        return json_encode([
            'event_type' => 'order.success',
            'data' => $overrides + [
                'id' => 'txn_1234567890',
                'amount' => 150.5,
                'client_first_name' => 'Ali',
                'client_last_name' => 'Saleh',
                'payment_link_id' => 'link_1234567890',
                'payment_option' => 'card',
                'status' => 'success',
                'extra' => 'not signed',
            ],
        ]);
    }

    private function sign(string $message, int $salt = 222): string
    {
        return base64_encode(
            $this->private->withPadding(RSA::SIGNATURE_PSS)->withHash('sha256')->withMGFHash('sha256')
                ->withSaltLength($salt)->sign($message)
        );
    }

    private const CANONICAL = '{"amount": 150.5, "client_first_name": "Ali", "client_last_name": "Saleh", '
        . '"payment_link_id": "link_1234567890", "payment_option": "card", "status": "success", '
        . '"transaction_id": "txn_1234567890"}';

    public function testValidSignature(): void
    {
        $this->assertTrue((new SignatureVerifier())->verify($this->body(), $this->sign(self::CANONICAL), $this->publicPem));
    }

    public function testValidSignatureWithDigestLengthSalt(): void
    {
        $this->assertTrue((new SignatureVerifier())->verify($this->body(), $this->sign(self::CANONICAL, 32), $this->publicPem));
    }

    public function testUnsignedFieldsCanChangeButSignedFieldsCannot(): void
    {
        $signature = $this->sign(self::CANONICAL);
        $verifier = new SignatureVerifier();

        $this->assertTrue($verifier->verify($this->body(['extra' => 'changed']), $signature, $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(['status' => 'failed']), $signature, $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(['amount' => 1.0]), $signature, $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(['id' => 'txn_other_1234']), $signature, $this->publicPem));
    }

    public function testArabicNamesWithEscapedUnicodeAreAccepted(): void
    {
        $canonical = '{"amount": 150.5, "client_first_name": "علي", "client_last_name": "Saleh", '
            . '"payment_link_id": "link_1234567890", "payment_option": "card", "status": "success", '
            . '"transaction_id": "txn_1234567890"}';

        $this->assertTrue((new SignatureVerifier())->verify(
            $this->body(['client_first_name' => 'علي']),
            $this->sign($canonical),
            $this->publicPem
        ));
    }

    public function testRejectsMissingOrMalformedInput(): void
    {
        $verifier = new SignatureVerifier();
        $good = $this->sign(self::CANONICAL);

        $this->assertFalse($verifier->verify('', $good, $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(), '', $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(), $good, ''));
        $this->assertFalse($verifier->verify($this->body(), '%%%not-base64%%%', $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(), $good, 'not a pem'));
        $this->assertFalse($verifier->verify('not json', $good, $this->publicPem));
    }

    public function testRejectsSignatureFromAnotherKey(): void
    {
        $other = RSA::createKey(2048);
        $signature = base64_encode(
            $other->withPadding(RSA::SIGNATURE_PSS)->withHash('sha256')->withMGFHash('sha256')
                ->withSaltLength(222)->sign(self::CANONICAL)
        );

        $this->assertFalse((new SignatureVerifier())->verify($this->body(), $signature, $this->publicPem));
    }

    /**
     * Amwal signs amount as "29.00000" (see x-signature.php in the store root) while the body may
     * carry a plain number.
     */
    public function testAmountSignedAsFiveDecimalStringWhileBodyHasANumber(): void
    {
        $canonical = '{"amount": "29.00000", "client_first_name": "Ali", "client_last_name": "Saleh", '
            . '"payment_link_id": "link_1234567890", "payment_option": "card", "status": "success", '
            . '"transaction_id": "txn_1234567890"}';
        $verifier = new SignatureVerifier();

        $this->assertTrue($verifier->verify($this->body(['amount' => 29.0]), $this->sign($canonical), $this->publicPem));
        $this->assertTrue($verifier->verify($this->body(['amount' => '29.00000']), $this->sign($canonical), $this->publicPem));
        $this->assertFalse($verifier->verify($this->body(['amount' => 30.0]), $this->sign($canonical), $this->publicPem));
    }

    public function testNamesAreNotTrimmed(): void
    {
        $canonical = '{"amount": 150.5, "client_first_name": "Ali ", "client_last_name": "Saleh", '
            . '"payment_link_id": "link_1234567890", "payment_option": "card", "status": "success", '
            . '"transaction_id": "txn_1234567890"}';

        $this->assertTrue((new SignatureVerifier())->verify(
            $this->body(['client_first_name' => 'Ali ']),
            $this->sign($canonical),
            $this->publicPem
        ));
        $this->assertFalse((new SignatureVerifier())->verify(
            $this->body(['client_first_name' => 'Ali']),
            $this->sign($canonical),
            $this->publicPem
        ));
    }
}
