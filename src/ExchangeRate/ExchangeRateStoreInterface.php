<?php

declare(strict_types=1);

namespace App\ExchangeRate;

/** Определяет контракт чтения и сохранения снимка курсов. */
interface ExchangeRateStoreInterface
{
    /** Возвращает снимок или null при отсутствии доступных данных. */
    public function get(): ?ExchangeRateSnapshot;

    /** Сохраняет новый снимок курсов валют. */
    public function save(ExchangeRateSnapshot $snapshot): void;
}
