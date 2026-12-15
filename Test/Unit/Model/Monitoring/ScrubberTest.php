<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Monitoring;

use Amwal\Payments\Model\Monitoring\Scrubber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\UserDataBag;

class ScrubberTest extends TestCase
{
    private Scrubber $scrubber;

    protected function setUp(): void
    {
        $this->scrubber = new Scrubber();
    }

    #[DataProvider('strings')]
    public function testScrubString(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->scrubber->scrubString($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function strings(): array
    {
        return [
            'email' => ['sent to mardi@amwal.tech now', 'sent to [email] now'],
            'e164 phone' => ['phone +966512332144 invalid', 'phone [phone] invalid'],
            'local phone' => ['phone 01033233462 invalid', 'phone [phone] invalid'],
            'card number' => ['card 4111111111111111 declined', 'card [number] declined'],
            'secret key' => ['key sk_live_abcdefghijklmnop used', 'key [secret] used'],
            'bearer token' => ['Authorization: Bearer abc.def-123456789xyz', 'Authorization: Bearer [token]'],
            'merchant key' => ['key sandbox-amwal-b87482f2-55da-4 rejected', 'key [merchant-key] rejected'],
            'return url token' => ['GET /amwal/payment/complete?reference=abc123DEF456_x&transaction_id=1', 'GET /amwal/payment/complete?reference=[token]&transaction_id=1'],
            'pem' => ["x -----BEGIN PUBLIC KEY-----\nMIIB\n-----END PUBLIC KEY----- y", 'x [pem] y'],
            'uuid is kept' => ['link 83f8d9cf-7618-40a9-8fdf-54c4c4a0365c failed', 'link 83f8d9cf-7618-40a9-8fdf-54c4c4a0365c failed'],
            'increment id is kept' => ['order 000000049 paid', 'order 000000049 paid'],
            'plain text' => ['Amwal API error', 'Amwal API error'],
        ];
    }

    public function testLongStringsAreTruncated(): void
    {
        $out = $this->scrubber->scrubString(str_repeat('a', 2000));

        $this->assertLessThan(600, mb_strlen($out));
    }

    public function testArraysAreScrubbedRecursively(): void
    {
        $out = $this->scrubber->scrubArray([
            'secret_key' => 'topsecret',
            'payment_link_id' => '83f8d9cf-7618-40a9-8fdf-54c4c4a0365c',
            'nested' => ['Authorization' => 'abc', 'client_email' => 'a@b.co', 'note' => 'mail me at a@b.co'],
            'count' => 3,
        ]);

        $this->assertSame('***', $out['secret_key']);
        $this->assertSame('83f8d9cf-7618-40a9-8fdf-54c4c4a0365c', $out['payment_link_id']);
        $this->assertSame('***', $out['nested']['Authorization']);
        $this->assertSame('***', $out['nested']['client_email']);
        $this->assertSame('mail me at [email]', $out['nested']['note']);
        $this->assertSame(3, $out['count']);
    }

    public function testFingerprintGroupsTheSameProblemAcrossIds(): void
    {
        $a = $this->scrubber->fingerprint('Unable to finalize 83f8d9cf-7618-40a9-8fdf-54c4c4a0365c after 2 attempts');
        $b = $this->scrubber->fingerprint('Unable to finalize 11111111-2222-3333-4444-555555555555 after 5 attempts');

        $this->assertSame($a, $b);
        $this->assertSame('unable to finalize {id} after {n} attempts', $a);
        $this->assertNotSame($a, $this->scrubber->fingerprint('Amwal API error (500): boom'));
    }

    public function testEventIsStrippedOfRequestUserAndPersonalData(): void
    {
        if (!class_exists(Event::class)) {
            $this->markTestSkipped('sentry/sdk is an optional dependency and is not installed.');
        }
        $event = Event::createEvent();
        $event->setMessage('failed for mardi@amwal.tech');
        $event->setRequest(['url' => 'https://store/amwal/payment/complete?reference=abc123def456', 'cookies' => ['a' => 'b']]);
        $event->setUser(UserDataBag::createFromUserIdentifier('42'));
        $event->setExtra(['client_phone_number' => '+966512332144', 'quote_id' => 55, 'note' => 'call +966512332144']);
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('bad card 4111111111111111'))]);
        $event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'amwal', 'paid by a@b.co', ['secret_key' => 'x'])]);

        $out = $this->scrubber->scrubEvent($event);

        $this->assertSame('failed for [email]', $out->getMessage());
        $this->assertSame([], $out->getRequest());
        $this->assertNull($out->getUser());
        $this->assertSame('***', $out->getExtra()['client_phone_number']);
        $this->assertSame(55, $out->getExtra()['quote_id']);
        $this->assertSame('call [phone]', $out->getExtra()['note']);
        $this->assertSame('bad card [number]', $out->getExceptions()[0]->getValue());
        $this->assertSame('paid by [email]', $out->getBreadcrumbs()[0]->getMessage());
        $this->assertSame('***', $out->getBreadcrumbs()[0]->getMetadata()['secret_key']);
    }
}
