<?php

declare(strict_types=1);

namespace App\Insurance\Dto;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Validator\Constraints as Assert;

/** Описывает входные данные расчёта и ограничения формата полей. */
#[Exclude]
final readonly class CalculateInsuranceRequest
{
    /** Сохраняет страховую сумму, даты поездки и код валюты. */
    public function __construct(
        #[Assert\Positive(
            message: 'Страховая сумма должна быть положительным числом.',
        )]
        public int $sumInsured,

        #[Assert\NotBlank(
            message: 'Укажите дату начала поездки.',
        )]
        #[Assert\Date(
            message: 'Дата начала должна быть корректной датой в формате YYYY-MM-DD.',
        )]
        public string $startDate,

        #[Assert\NotBlank(
            message: 'Укажите дату окончания поездки.',
        )]
        #[Assert\Date(
            message: 'Дата окончания должна быть корректной датой в формате YYYY-MM-DD.',
        )]
        #[Assert\GreaterThanOrEqual(
            propertyPath: 'startDate',
            message: 'Дата окончания не может быть раньше даты начала поездки.',
        )]
        public string $endDate,

        #[Assert\NotBlank(
            message: 'Укажите валюту страхования.',
        )]
        #[Assert\Regex(
            pattern: '/\A[A-Z]{3}\z/',
            message: 'Код валюты должен содержать три заглавные латинские буквы.',
        )]
        public string $currency,
    ) {
    }
}
