<?php

declare(strict_types=1);

namespace App\Insurance;

use App\ExchangeRate\ExchangeRateStoreInterface;
use App\ExchangeRate\ExchangeRateUnavailableException;
use App\Insurance\Dto\CalculateInsuranceRequest;
use App\Insurance\Dto\CalculateInsuranceResponse;
use App\Insurance\Formula\InsuranceCalculationContext;
use App\Insurance\Formula\InsuranceFormulaInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Проверяет запрос и рассчитывает стоимость страхования по выбранной формуле. */
final readonly class InsuranceCalculator
{
    /**
     * Получает формулу, хранилище курсов и настройки допустимых сумм и валют.
     *
     * @param array<int, float> $dailyCoefficients
     * @param list<string> $currencies
     */
    public function __construct(
        private InsuranceFormulaInterface $formula,
        private ExchangeRateStoreInterface $exchangeRateStore,
        private ValidatorInterface $validator,
        #[Autowire(param: 'insurance.daily_coefficients')]
        private array $dailyCoefficients,
        #[Autowire(env: 'csv:EXCHANGE_RATE_CURRENCIES')]
        private array $currencies,
    ) {
    }

    /** Считает дни включительно и возвращает проверенный результат с округлением. */
    public function calculate(
        CalculateInsuranceRequest $request,
    ): CalculateInsuranceResponse {
        $this->validateRequest($request);

        $exchangeRate = $this->getExchangeRate($request->currency);

        $timezone = new \DateTimeZone('UTC');
        $startDate = new \DateTimeImmutable($request->startDate, $timezone);
        $endDate = new \DateTimeImmutable($request->endDate, $timezone);

        $days = (int) $startDate->diff($endDate)->days + 1;
        $dailyCoefficient = (float) $this->dailyCoefficients[
            $request->sumInsured
        ];

        $context = new InsuranceCalculationContext(
            sumInsured: $request->sumInsured,
            days: $days,
            dailyCoefficient: $dailyCoefficient,
            currency: $request->currency,
        );

        $totalCost = round($this->formula->calculate($context), 2);

        $response = new CalculateInsuranceResponse(
            totalCost: $totalCost,
            totalCostRub: round($totalCost * $exchangeRate, 2),
            days: $days,
            dailyCoefficient: $dailyCoefficient,
            exchangeRate: round($exchangeRate, 4),
            sumInsured: $request->sumInsured,
        );

        $violations = $this->validator->validate($response);

        if (
            count($violations) > 0
            || !is_finite($response->totalCost)
            || !is_finite($response->totalCostRub)
        ) {
            throw new \LogicException(
                'Получен некорректный результат расчёта страхования.',
            );
        }

        return $response;
    }

    /** Проверяет поля DTO и допустимые значения из конфигурации до чтения курсов. */
    private function validateRequest(
        CalculateInsuranceRequest $request,
    ): void {
        $context = $this->validator->startContext();

        $context->validate($request);

        $context->atPath('sumInsured')->validate(
            $request->sumInsured,
            new Assert\Choice(
                choices: array_keys($this->dailyCoefficients),
                message: 'Указана недопустимая страховая сумма.',
            ),
        );

        $context->atPath('currency')->validate(
            $request->currency,
            new Assert\Choice(
                choices: $this->currencies,
                message: 'Указанная валюта не поддерживается.',
            ),
        );

        $violations = $context->getViolations();

        if (count($violations) > 0) {
            throw new ValidationFailedException($request, $violations);
        }
    }

    /** Читает положительный конечный курс выбранной валюты из кеша. */
    private function getExchangeRate(string $currency): float
    {
        try {
            $snapshot = $this->exchangeRateStore->get();
        } catch (\Exception $exception) {
            throw new ExchangeRateUnavailableException(
                'Не удалось прочитать курсы валют.',
                previous: $exception,
            );
        }

        $rate = $snapshot?->rates[$currency] ?? null;

        if (
            (!is_float($rate) && !is_int($rate))
            || !is_finite($rate)
            || $rate <= 0
        ) {
            throw new ExchangeRateUnavailableException(
                sprintf('Курс валюты %s недоступен.', $currency),
            );
        }

        return (float) $rate;
    }
}
