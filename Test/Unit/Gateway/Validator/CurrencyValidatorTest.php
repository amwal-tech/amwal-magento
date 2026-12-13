<?php
declare(strict_types=1);

namespace Amwal\Payments\Test\Unit\Gateway\Validator;

use Amwal\Payments\Gateway\Validator\CurrencyValidator;
use Magento\Payment\Gateway\Validator\Result;
use Magento\Payment\Gateway\Validator\ResultInterfaceFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CurrencyValidatorTest extends TestCase
{
    #[DataProvider('currencies')]
    public function testOnlySarIsValid(string $currency, bool $valid): void
    {
        $factory = $this->createMock(ResultInterfaceFactory::class);
        $factory->method('create')->willReturnCallback(
            fn(array $data) => new Result($data['isValid'], $data['failsDescription'])
        );

        $result = (new CurrencyValidator($factory))->validate(['currency' => $currency]);

        $this->assertSame($valid, $result->isValid());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function currencies(): array
    {
        return ['SAR' => ['SAR', true], 'lowercase' => ['sar', true], 'USD' => ['USD', false], 'empty' => ['', false]];
    }
}
