<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Получает настроенные курсы и сохраняет их единым снимком. */
final readonly class ExchangeRateUpdater
{
    /**
     * Принимает источник, хранилище и проверяет список валют.
     *
     * @param list<string> $currencies
     */
    public function __construct(
        private ExchangeRateProviderInterface $provider,
        private ExchangeRateStoreInterface $store,
        #[Autowire(env: 'csv:EXCHANGE_RATE_CURRENCIES')]
        private array $currencies,
    ) {
        if ($currencies === []) {
            throw new \InvalidArgumentException('Список валют пуст.');
        }

        foreach ($currencies as $currency) {
            if (!is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)) {
                throw new \InvalidArgumentException('Некорректный код валюты.');
            }
        }
    }

    /** Обновляет снимок только после успешного получения всех курсов. */
    public function update(): ExchangeRateSnapshot
    {
        $snapshot = $this->provider->fetch($this->currencies);

        $this->store->save($snapshot);

        return $snapshot;
    }
}
