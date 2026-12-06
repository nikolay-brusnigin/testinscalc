<?php

declare(strict_types=1);

namespace App\ExchangeRate;

interface ExchangeRateStoreInterface
{
    public function get(): ?ExchangeRateSnapshot;

    public function save(ExchangeRateSnapshot $snapshot): void;
}
