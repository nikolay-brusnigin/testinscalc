<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\ExchangeRate\CbrXmlParser;
use App\ExchangeRate\ProviderUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Проверяет разбор XML ЦБ без сети и тестовых замен зависимостей. */
final class CbrXmlParserTest extends TestCase
{
    private const XML = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <ValCurs Date="05.12.2026">
            <Valute>
                <CharCode>USD</CharCode>
                <Nominal>100</Nominal>
                <Value>8337,8200</Value>
            </Valute>
            <Valute>
                <CharCode>EUR</CharCode>
                <Nominal>1</Nominal>
                <Value>90,2736</Value>
            </Valute>
            <Valute>
                <CharCode>CNY</CharCode>
                <Nominal>1</Nominal>
                <Value>11,1234</Value>
            </Valute>
        </ValCurs>
        XML;

    /** Парсер выбирает нужные валюты и учитывает номинал курса. */
    public function testParsesRequestedRatesPerCurrencyUnit(): void
    {
        $fetchedAt = new \DateTimeImmutable('2026-12-06T10:00:00+00:00');

        $snapshot = (new CbrXmlParser())->parse(
            self::XML,
            ['USD', 'EUR'],
            $fetchedAt,
        );

        self::assertCount(2, $snapshot->rates);
        self::assertArrayNotHasKey('CNY', $snapshot->rates);

        self::assertEqualsWithDelta(
            83.3782,
            $snapshot->rates['USD'],
            0.0000000001,
        );

        self::assertEqualsWithDelta(
            90.2736,
            $snapshot->rates['EUR'],
            0.0000000001,
        );

        self::assertSame(
            '2026-12-05',
            $snapshot->asOf->format('Y-m-d'),
        );

        self::assertEquals($fetchedAt, $snapshot->fetchedAt);
    }

    /** Парсер отклоняет некорректный XML и неполные данные курсов. */
    #[DataProvider('invalidDocuments')]
    public function testRejectsInvalidDocuments(string $content): void
    {
        $this->expectException(ProviderUnavailableException::class);

        (new CbrXmlParser())->parse(
            $content,
            ['USD', 'EUR'],
            new \DateTimeImmutable('2026-12-06T10:00:00+00:00'),
        );
    }

    /** Возвращает повреждённые и неполные ответы источника. */
    public static function invalidDocuments(): iterable
    {
        yield 'повреждённый XML' => [
            '<ValCurs',
        ];

        yield 'неверный корневой элемент' => [
            '<html/>',
        ];

        yield 'отсутствуют все валюты' => [
            '<ValCurs Date="05.12.2026"/>',
        ];

        yield 'отсутствует запрошенная валюта' => [
            str_replace(
                '<CharCode>EUR</CharCode>',
                '<CharCode>GBP</CharCode>',
                self::XML,
            ),
        ];

        yield 'несуществующая дата' => [
            str_replace('05.12.2026', '31.02.2026', self::XML),
        ];

        yield 'нулевой номинал' => [
            str_replace(
                '<Nominal>100</Nominal>',
                '<Nominal>0</Nominal>',
                self::XML,
            ),
        ];

        yield 'отрицательный курс' => [
            str_replace(
                '<Value>8337,8200</Value>',
                '<Value>-1</Value>',
                self::XML,
            ),
        ];
    }

    /** Парсер запрещает получение снимка с пустым списком валют. */
    public function testRejectsEmptyCurrencyList(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new CbrXmlParser())->parse(
            self::XML,
            [],
            new \DateTimeImmutable('2026-12-06T10:00:00+00:00'),
        );
    }
}
