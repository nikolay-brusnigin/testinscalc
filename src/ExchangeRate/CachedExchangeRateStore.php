<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Хранит единый снимок курсов в кеше с заданным сроком действия. */
#[AsAlias(ExchangeRateStoreInterface::class)]
final readonly class CachedExchangeRateStore implements ExchangeRateStoreInterface
{
    private const KEY = 'snapshot';

    /** Принимает пул кеша и проверяет срок хранения курсов. */
    public function __construct(
        #[Autowire(service: 'exchange_rates.cache')]
        private CacheItemPoolInterface $cache,
        #[Autowire(env: 'int:EXCHANGE_RATE_TTL')]
        private int $ttl,
    ) {
        if ($ttl <= 0) {
            throw new \InvalidArgumentException(
                'Срок хранения курсов валют должен быть положительным.',
            );
        }
    }

    /** Сохраняет снимок и заново отсчитывает срок его действия. */
    public function save(ExchangeRateSnapshot $snapshot): void
    {
        $item = $this->cache->getItem(self::KEY);
        $item->set($snapshot);
        $item->expiresAfter($this->ttl);

        if (!$this->cache->save($item)) {
            throw new \RuntimeException('Не удалось сохранить курсы валют.');
        }
    }

    /** Возвращает сохранённый снимок или null при отсутствии данных. */
    public function get(): ?ExchangeRateSnapshot
    {
        $item = $this->cache->getItem(self::KEY);

        if (!$item->isHit()) {
            return null;
        }

        $snapshot = $item->get();

        if (!$snapshot instanceof ExchangeRateSnapshot) {
            throw new \UnexpectedValueException(
                'Некорректные данные курсов валют в кеше.',
            );
        }

        return $snapshot;
    }
}
