<?php

declare(strict_types=1);

namespace App\Insurance\Formula;

/** Позволяет заменять формулу расчёта независимо от калькулятора. */
interface InsuranceFormulaInterface
{
    /** Возвращает стоимость в валюте страхования без округления. */
    public function calculate(InsuranceCalculationContext $context): float;
}
