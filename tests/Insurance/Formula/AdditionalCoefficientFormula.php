<?php

declare(strict_types=1);

namespace App\Tests\Insurance\Formula;

use App\Insurance\Formula\InsuranceCalculationContext;
use App\Insurance\Formula\InsuranceFormulaInterface;

/** Применяет дополнительный коэффициент к дневному тарифу страхования. */
final readonly class AdditionalCoefficientFormula implements InsuranceFormulaInterface
{
    /** Принимает коэффициент для проверки замены формулы расчёта. */
    public function __construct(private float $coefficient)
    {
    }

    /** Рассчитывает стоимость с дополнительным коэффициентом без округления. */
    public function calculate(InsuranceCalculationContext $context): float
    {
        return $context->dailyCoefficient * $context->days * $this->coefficient;
    }
}
