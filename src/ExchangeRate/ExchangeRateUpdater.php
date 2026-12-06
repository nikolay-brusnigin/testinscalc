<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ExchangeRateUpdater
{
    /**
     * @param list<string> $currencies
     */
    public function __construct(
        private ExchangeRateProviderInterface $provider,
        private ExchangeRateStoreInterface $store,
        #[Autowire(env: 'csv:EXCHANGE_RATE_CURRENCIES')]
        private array $currencies,
    ) {
        if ($currencies === []) {
            throw new \InvalidArgumentException('Currency list is empty.');
        }

        foreach ($currencies as $currency) {
            if (!is_string($currency) || !preg_match('/\A[A-Z]{3}\z/', $currency)) {
                throw new \InvalidArgumentException('Invalid currency code.');
            }
        }
    }

    public function update(): ExchangeRateSnapshot
    {
        $snapshot = $this->provider->fetch($this->currencies);

        $this->store->save($snapshot);

        return $snapshot;
    }
}
