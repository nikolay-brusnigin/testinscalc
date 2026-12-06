<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ExchangeRateSnapshot
{
    public function __construct(
        /** Дата актуальности курсов валют. */
        public \DateTimeImmutable $asOf,

        /** Дата и время получения курсов из внешнего источника. */
        public \DateTimeImmutable $fetchedAt,

        /**
         * Курсы в рублях за одну единицу иностранной валюты.
         * Ключ — код валюты (USD, EUR и т. д.).
         *
         * @var array<string, float>
         */
        public array $rates,
    ) {
    }
}
