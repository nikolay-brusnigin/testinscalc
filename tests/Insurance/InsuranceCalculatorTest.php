<?php

declare(strict_types=1);

namespace App\Tests\Insurance;

use App\ExchangeRate\CachedExchangeRateStore;
use App\ExchangeRate\ExchangeRateSnapshot;
use App\ExchangeRate\ExchangeRateUnavailableException;
use App\Insurance\Dto\CalculateInsuranceRequest;
use App\Insurance\Formula\DailyInsuranceFormula;
use App\Insurance\Formula\InsuranceFormulaInterface;
use App\Insurance\InsuranceCalculator;
use App\Tests\Insurance\Formula\AdditionalCoefficientFormula;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Проверяет расчёт страхования с настоящими валидатором и Redis. */
final class InsuranceCalculatorTest extends KernelTestCase
{
    private RedisAdapter $pool;
    private CachedExchangeRateStore $store;
    private InsuranceCalculator $calculator;

    /** Создаёт изолированное хранилище и калькулятор для теста. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->pool = new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            'test_insurance_'.bin2hex(random_bytes(8)),
        );
        $this->store = new CachedExchangeRateStore($this->pool, 60);
        $this->calculator = $this->createCalculator();
    }

    /** Удаляет курсы текущего теста и завершает ядро Symfony. */
    protected function tearDown(): void
    {
        try {
            if (isset($this->pool)) {
                $this->pool->clear();
            }
        } finally {
            parent::tearDown();
        }
    }

    /** Расчёт учитывает обе даты, тариф и стоимость в рублях. */
    #[DataProvider('tripExamples')]
    public function testCalculatesTrip(
        string $startDate,
        string $endDate,
        int $sumInsured,
        int $expectedDays,
        float $expectedCoefficient,
        float $expectedCost,
        float $expectedCostRub,
    ): void {
        $this->saveRates(['EUR' => 80.0]);

        $response = $this->calculator->calculate(new CalculateInsuranceRequest(
            sumInsured: $sumInsured,
            startDate: $startDate,
            endDate: $endDate,
            currency: 'EUR',
        ));

        self::assertSame($expectedDays, $response->days);
        self::assertSame($sumInsured, $response->sumInsured);
        self::assertEqualsWithDelta($expectedCoefficient, $response->dailyCoefficient, 0.00000001);
        self::assertEqualsWithDelta($expectedCost, $response->totalCost, 0.00000001);
        self::assertEqualsWithDelta($expectedCostRub, $response->totalCostRub, 0.00000001);
        self::assertEqualsWithDelta(80.0, $response->exchangeRate, 0.00000001);
    }

    /** Возвращает пример задания, однодневную и високосную поездки. */
    public static function tripExamples(): iterable
    {
        yield 'пример из задания' => [
            '2025-10-01', '2025-10-03', 30000, 3, 0.6, 1.8, 144.0,
        ];
        yield 'поездка на один день' => [
            '2025-10-01', '2025-10-01', 50000, 1, 0.8, 0.8, 64.0,
        ];
        yield 'високосный день' => [
            '2024-02-28', '2024-03-01', 30000, 3, 0.6, 1.8, 144.0,
        ];
    }

    /** Дни считаются по календарю при смене года и переводе часов. */
    #[DataProvider('calendarBoundaries')]
    public function testCountsDaysAcrossCalendarBoundaries(
        string $startDate,
        string $endDate,
    ): void {
        $this->saveRates(['EUR' => 80.0]);
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try {
            $response = $this->calculator->calculate(new CalculateInsuranceRequest(
                30000, $startDate, $endDate, 'EUR',
            ));
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        self::assertSame(3, $response->days);
        self::assertEqualsWithDelta(1.8, $response->totalCost, 0.00000001);
    }

    /** Возвращает календарные границы с разной длительностью суток. */
    public static function calendarBoundaries(): iterable
    {
        yield 'граница года' => ['2025-12-31', '2026-01-02'];
        yield 'переход на летнее время' => ['2025-03-29', '2025-03-31'];
        yield 'переход на зимнее время' => ['2025-10-25', '2025-10-27'];
    }

    /** Конвертация использует полный курс, а ответ округляет курс до четырёх знаков. */
    public function testUsesFullExchangeRatePrecisionForConversion(): void
    {
        $this->saveRates(['USD' => 83.37823456]);

        $response = $this->calculator->calculate(new CalculateInsuranceRequest(
            sumInsured: 50000,
            startDate: '2025-01-01',
            endDate: '2025-12-31',
            currency: 'USD',
        ));

        self::assertSame(365, $response->days);
        self::assertEqualsWithDelta(292.0, $response->totalCost, 0.00000001);
        self::assertEqualsWithDelta(24346.44, $response->totalCostRub, 0.00000001);
        self::assertEqualsWithDelta(83.3782, $response->exchangeRate, 0.00000001);
    }

    /** Новый тариф и валюта добавляются через конфигурацию калькулятора. */
    public function testSupportsNewTariffAndCurrencyThroughConfiguration(): void
    {
        $this->saveRates(['GBP' => 2.5]);
        $calculator = $this->createCalculator([100000 => 1.2], ['GBP']);

        $response = $calculator->calculate(new CalculateInsuranceRequest(
            sumInsured: 100000,
            startDate: '2025-10-01',
            endDate: '2025-10-03',
            currency: 'GBP',
        ));

        self::assertSame(100000, $response->sumInsured);
        self::assertEqualsWithDelta(1.2, $response->dailyCoefficient, 0.00000001);
        self::assertEqualsWithDelta(3.6, $response->totalCost, 0.00000001);
        self::assertEqualsWithDelta(9.0, $response->totalCostRub, 0.00000001);
    }

    /** Другая формула применяется до округления и конвертации стоимости. */
    public function testSupportsAlternativeFormulaAndRoundsMonetaryAmounts(): void
    {
        $this->saveRates(['EUR' => 83.37825556]);
        $calculator = $this->createCalculator(
            formula: new AdditionalCoefficientFormula(1.237),
        );

        $response = $calculator->calculate(new CalculateInsuranceRequest(
            30000, '2025-10-01', '2025-10-03', 'EUR',
        ));

        self::assertSame(3, $response->days);
        self::assertEqualsWithDelta(0.6, $response->dailyCoefficient, 0.00000001);
        self::assertEqualsWithDelta(2.23, $response->totalCost, 0.00000001);
        self::assertEqualsWithDelta(185.93, $response->totalCostRub, 0.00000001);
        self::assertEqualsWithDelta(83.3783, $response->exchangeRate, 0.00000001);
    }

    /** Некорректный запрос отклоняется даже при отсутствии курсов в кеше. */
    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidRequestWhenRatesAreMissing(
        CalculateInsuranceRequest $request,
        string $expectedPath,
    ): void {
        try {
            $this->calculator->calculate($request);
        } catch (ValidationFailedException $exception) {
            $paths = [];

            foreach ($exception->getViolations() as $violation) {
                $paths[] = $violation->getPropertyPath();
            }

            self::assertContains($expectedPath, $paths);

            return;
        }

        self::fail('Ожидалась ошибка валидации запроса.');
    }

    /** Возвращает запросы с недопустимыми суммами, валютами и датами. */
    public static function invalidRequests(): iterable
    {
        yield 'неподдерживаемая сумма' => [
            new CalculateInsuranceRequest(40000, '2025-10-01', '2025-10-03', 'EUR'),
            'sumInsured',
        ];
        yield 'неподдерживаемая валюта' => [
            new CalculateInsuranceRequest(30000, '2025-10-01', '2025-10-03', 'JPY'),
            'currency',
        ];
        yield 'нулевая сумма' => [
            new CalculateInsuranceRequest(0, '2025-10-01', '2025-10-03', 'EUR'),
            'sumInsured',
        ];
        yield 'пустая дата' => [
            new CalculateInsuranceRequest(30000, '', '2025-10-03', 'EUR'),
            'startDate',
        ];
        yield 'несуществующая дата' => [
            new CalculateInsuranceRequest(30000, '2025-02-30', '2025-03-03', 'EUR'),
            'startDate',
        ];
        yield 'неверный формат даты' => [
            new CalculateInsuranceRequest(30000, '01.10.2025', '2025-10-03', 'EUR'),
            'startDate',
        ];
        yield 'окончание раньше начала' => [
            new CalculateInsuranceRequest(30000, '2025-10-03', '2025-10-01', 'EUR'),
            'endDate',
        ];
    }

    /** Отсутствие снимка курсов приводит к ошибке доступности курса. */
    public function testRejectsMissingExchangeRates(): void
    {
        $this->expectException(ExchangeRateUnavailableException::class);

        $this->calculator->calculate(new CalculateInsuranceRequest(
            30000, '2025-10-01', '2025-10-03', 'EUR',
        ));
    }

    /** Отсутствие нужной валюты в снимке приводит к серверной ошибке. */
    public function testRejectsMissingRequestedCurrency(): void
    {
        $this->saveRates(['USD' => 80.0]);

        $this->expectException(ExchangeRateUnavailableException::class);

        $this->calculator->calculate(new CalculateInsuranceRequest(
            30000, '2025-10-01', '2025-10-03', 'EUR',
        ));
    }

    /** Неположительные и бесконечные курсы не участвуют в расчёте. */
    #[DataProvider('invalidExchangeRates')]
    public function testRejectsInvalidExchangeRate(float $rate): void
    {
        $this->saveRates(['EUR' => $rate]);

        $this->expectException(ExchangeRateUnavailableException::class);

        $this->calculator->calculate(new CalculateInsuranceRequest(
            30000, '2025-10-01', '2025-10-03', 'EUR',
        ));
    }

    /** Возвращает повреждённые числовые значения курсов. */
    public static function invalidExchangeRates(): iterable
    {
        yield 'нулевой курс' => [0.0];
        yield 'отрицательный курс' => [-80.0];
        yield 'не число' => [NAN];
        yield 'положительная бесконечность' => [INF];
        yield 'отрицательная бесконечность' => [-INF];
    }

    /** Ошибка чтения повреждённого снимка сохраняется как причина ошибки курса. */
    public function testWrapsCacheReadFailure(): void
    {
        $item = $this->pool->getItem('snapshot');
        $item->set('повреждённый снимок курсов');
        self::assertTrue($this->pool->save($item));

        try {
            $this->calculator->calculate(new CalculateInsuranceRequest(
                30000, '2025-10-01', '2025-10-03', 'EUR',
            ));
        } catch (ExchangeRateUnavailableException $exception) {
            self::assertInstanceOf(
                \UnexpectedValueException::class,
                $exception->getPrevious(),
            );

            return;
        }

        self::fail('Ожидалась ошибка чтения курсов.');
    }

    /** Некорректный результат формулы считается ошибкой сервера. */
    public function testInvalidResponseIsAServerError(): void
    {
        $this->saveRates(['EUR' => 80.0]);
        $calculator = $this->createCalculator([30000 => 0.00001]);

        $this->expectException(\LogicException::class);

        $calculator->calculate(new CalculateInsuranceRequest(
            30000, '2025-10-01', '2025-10-01', 'EUR',
        ));
    }

    /** Неконечный результат заменённой формулы отклоняется до сериализации. */
    #[DataProvider('nonFiniteFormulaCoefficients')]
    public function testRejectsNonFiniteFormulaResult(float $coefficient): void
    {
        $this->saveRates(['EUR' => 80.0]);
        $calculator = $this->createCalculator(
            formula: new AdditionalCoefficientFormula($coefficient),
        );

        $this->expectException(\LogicException::class);

        $calculator->calculate(new CalculateInsuranceRequest(
            30000, '2025-10-01', '2025-10-03', 'EUR',
        ));
    }

    /** Возвращает коэффициенты, дающие неконечную стоимость. */
    public static function nonFiniteFormulaCoefficients(): iterable
    {
        yield 'не число' => [NAN];
        yield 'бесконечность' => [INF];
    }

    /**
     * Создаёт калькулятор с указанными тарифами и разрешёнными валютами.
     *
     * @param array<int, float>|null $dailyCoefficients
     * @param list<string> $currencies
     */
    private function createCalculator(
        ?array $dailyCoefficients = null,
        array $currencies = ['USD', 'EUR'],
        ?InsuranceFormulaInterface $formula = null,
    ): InsuranceCalculator {
        return new InsuranceCalculator(
            formula: $formula ?? new DailyInsuranceFormula(),
            exchangeRateStore: $this->store,
            validator: self::getContainer()->get(ValidatorInterface::class),
            dailyCoefficients: $dailyCoefficients
                ?? self::getContainer()->getParameter('insurance.daily_coefficients'),
            currencies: $currencies,
        );
    }

    /**
     * Сохраняет заданные курсы для проверки расчёта.
     *
     * @param array<string, float> $rates
     */
    private function saveRates(array $rates): void
    {
        $this->store->save(new ExchangeRateSnapshot(
            asOf: new \DateTimeImmutable('2026-12-05T00:00:00+03:00'),
            fetchedAt: new \DateTimeImmutable('2026-12-06T10:00:00+00:00'),
            rates: $rates,
        ));
    }
}
