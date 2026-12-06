<?php

declare(strict_types=1);

namespace App\Insurance\Formula;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Передаёт формуле параметры расчёта страхования. */
#[Exclude]
final readonly class InsuranceCalculationContext
{
    /** Создаёт неизменяемый набор параметров формулы. */
    public function __construct(
        public int $sumInsured,
        public int $days,
        public float $dailyCoefficient,
        public string $currency,
    ) {
    }
}
