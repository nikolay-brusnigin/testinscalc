<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(ExchangeRateStoreInterface::class)]
final readonly class CachedExchangeRateStore implements ExchangeRateStoreInterface
{
    private const KEY = 'snapshot';

    public function __construct(
        #[Autowire(service: 'exchange_rates.cache')]
        private CacheItemPoolInterface $cache,
        #[Autowire(env: 'int:EXCHANGE_RATE_TTL')]
        private int $ttl,
    ) {
        if ($ttl <= 0) {
            throw new \InvalidArgumentException(
                'Exchange rate TTL must be positive.',
            );
        }
    }

    public function save(ExchangeRateSnapshot $snapshot): void
    {
        $item = $this->cache->getItem(self::KEY);
        $item->set($snapshot);
        $item->expiresAfter($this->ttl);

        if (!$this->cache->save($item)) {
            throw new \RuntimeException('Failed to save exchange rates.');
        }
    }

    public function get(): ?ExchangeRateSnapshot
    {
        $item = $this->cache->getItem(self::KEY);

        if (!$item->isHit()) {
            return null;
        }

        $snapshot = $item->get();

        if (!$snapshot instanceof ExchangeRateSnapshot) {
            throw new \UnexpectedValueException(
                'Invalid exchange rate snapshot in cache.',
            );
        }

        return $snapshot;
    }
}
