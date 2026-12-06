<?php

declare(strict_types=1);

namespace App\Insurance\Formula;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Рассчитывает стоимость как произведение дневного тарифа и числа дней. */
#[AsAlias(InsuranceFormulaInterface::class)]
final readonly class DailyInsuranceFormula implements InsuranceFormulaInterface
{
    /** Возвращает стоимость страхования без округления. */
    public function calculate(InsuranceCalculationContext $context): float
    {
        return $context->dailyCoefficient * $context->days;
    }
}
