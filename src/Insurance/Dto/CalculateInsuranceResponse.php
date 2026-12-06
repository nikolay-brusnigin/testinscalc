<?php

declare(strict_types=1);

namespace App\Insurance\Dto;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

/** Описывает рассчитанную стоимость страхования и параметры расчёта. */
#[Exclude]
final readonly class CalculateInsuranceResponse
{
    /** Сохраняет суммы в двух валютах, длительность поездки и применённые значения. */
    public function __construct(
        #[Assert\Positive(
            message: 'Стоимость страхования должна быть положительной.',
        )]
        public float $totalCost,

        #[Assert\Positive(
            message: 'Стоимость страхования в рублях должна быть положительной.',
        )]
        public float $totalCostRub,

        #[Assert\Positive(
            message: 'Поездка должна длиться хотя бы один день.',
        )]
        public int $days,

        #[Assert\Positive(
            message: 'Коэффициент одного дня должен быть положительным.',
        )]
        public float $dailyCoefficient,

        #[Assert\Positive(
            message: 'Курс валюты должен быть положительным.',
        )]
        public float $exchangeRate,

        #[Assert\Positive(
            message: 'Страховая сумма должна быть положительной.',
        )]
        public int $sumInsured,
    ) {
    }
}
