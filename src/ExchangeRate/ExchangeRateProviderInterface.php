<?php

declare(strict_types=1);

namespace App\ExchangeRate;

interface ExchangeRateProviderInterface
{
    /**
     * @param list<string> $currencies
     *
     * @throws ProviderUnavailableException
     */
    public function fetch(array $currencies): ExchangeRateSnapshot;
}
