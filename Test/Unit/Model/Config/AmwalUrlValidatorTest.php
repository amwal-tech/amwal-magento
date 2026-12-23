<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Model\Config;

use Amwal\Payments\Model\Config\AmwalUrlValidator;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmwalUrlValidatorTest extends TestCase
{
    #[DataProvider('valid')]
    public function testAcceptsAmwalHttpsUrls(string $input, string $expected): void
    {
        $this->assertSame($expected, (new AmwalUrlValidator())->validate($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function valid(): array
    {
        return [
            'production api' => ['https://backend.sa.amwal.tech', 'https://backend.sa.amwal.tech'],
            'trailing slash is removed' => ['https://pay.sa.amwal.tech/', 'https://pay.sa.amwal.tech'],
            'qa api' => ['https://qa.amwal.dev', 'https://qa.amwal.dev'],
            'whitespace and case' => ['  HTTPS://Pay.Amwal.Dev ', 'HTTPS://Pay.Amwal.Dev'],
            'path is kept' => ['https://backend.sa.amwal.tech/v1', 'https://backend.sa.amwal.tech/v1'],
        ];
    }

    #[DataProvider('invalid')]
    public function testRejectsEverythingElse(string $input): void
    {
        $this->expectException(LocalizedException::class);
        (new AmwalUrlValidator())->validate($input);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalid(): array
    {
        return [
            'empty' => [''],
            'plain http' => ['http://backend.sa.amwal.tech'],
            'other host' => ['https://evil.test'],
            'lookalike suffix' => ['https://amwal.tech.evil.test'],
            'lookalike prefix' => ['https://notamwal.tech'],
            'credentials in url' => ['https://user:pw@backend.sa.amwal.tech'],
            'custom port' => ['https://backend.sa.amwal.tech:8443'],
            'no scheme' => ['backend.sa.amwal.tech'],
            'javascript' => ['javascript:alert(1)'],
        ];
    }
}
