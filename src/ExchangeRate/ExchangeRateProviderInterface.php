<?php

declare(strict_types=1);

namespace App\ExchangeRate;

/** Определяет контракт получения курсов из внешнего источника. */
interface ExchangeRateProviderInterface
{
    /**
     * Возвращает снимок курсов запрошенных валют.
     *
     * @param list<string> $currencies
     *
     * @throws ProviderUnavailableException
     */
    public function fetch(array $currencies): ExchangeRateSnapshot;
}
