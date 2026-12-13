<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\PaymentLink;

use Amwal\Payments\Model\PaymentLink\PhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{?string, ?string}>
     */
    public static function phones(): array
    {
        return [
            'local with zero' => ['0501234567', '+966501234567'],
            'spaces and dashes' => ['050 123-4567', '+966501234567'],
            'international plus' => ['+966501234567', '+966501234567'],
            'double zero prefix' => ['00966501234567', '+966501234567'],
            'arabic digits' => ['٠٥٠١٢٣٤٥٦٧', '+966501234567'],
            'no zero' => ['501234567', '+966501234567'],
            'other country' => ['+971501234567', null],
            'egyptian number' => ['01033233462', null],
            'saudi landline' => ['0112345678', null],
            'empty' => ['', null],
            'null' => [null, null],
            'too long' => ['+9665012345678', null],
            'letters only' => ['abc', null],
        ];
    }

    #[DataProvider('phones')]
    public function testNormalize(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, (new PhoneNormalizer())->normalize($input));
    }

    /**
     * @return array<string, array{?string, ?string}>
     */
    public static function international(): array
    {
        return [
            'saudi' => ['+966501234567', '+966501234567'],
            'egypt' => ['+201033233462', '+201033233462'],
            'uae with spaces' => ['+971 50 123 4567', '+971501234567'],
            'double zero' => ['00201033233462', '+201033233462'],
            'arabic digits' => ['+٩٦٦٥٠١٢٣٤٥٦٧', '+966501234567'],
            'no plus' => ['201033233462', null],
            'local' => ['0501234567', null],
            'too short' => ['+12345', null],
            'too long' => ['+1234567890123456', null],
            'letters' => ['+abc', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('international')]
    public function testNormalizeInternational(?string $input, ?string $expected): void
    {
        $this->assertSame($expected, (new PhoneNormalizer())->normalizeInternational($input));
    }
}
