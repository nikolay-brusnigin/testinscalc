<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\ExchangeRate\CachedExchangeRateStore;
use App\ExchangeRate\ExchangeRateSnapshot;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/** Проверяет хранение снимков курсов в настоящем Redis. */
final class CachedExchangeRateStoreTest extends TestCase
{
    private string $namespace;
    private RedisAdapter $pool;

    /** Создаёт отдельное пространство ключей для каждого теста. */
    protected function setUp(): void
    {
        $this->namespace = 'test_fx_'.bin2hex(random_bytes(8));
        $this->pool = $this->createPool();
    }

    /** Удаляет только ключи текущего теста. */
    protected function tearDown(): void
    {
        if (isset($this->pool)) {
            $this->pool->clear();
        }
    }

    /** Сохранённый снимок читается другим экземпляром хранилища. */
    public function testSavesAndReadsSnapshot(): void
    {
        $snapshot = $this->createSnapshot();

        $writer = new CachedExchangeRateStore($this->pool, 60);
        $writer->save($snapshot);

        $reader = new CachedExchangeRateStore($this->createPool(), 60);

        self::assertEquals($snapshot, $reader->get());
    }

    /** Отсутствующий снимок возвращается как null. */
    public function testMissingSnapshotReturnsNull(): void
    {
        $store = new CachedExchangeRateStore($this->pool, 60);

        self::assertNull($store->get());
    }

    /** Снимок становится недоступным после истечения срока хранения. */
    public function testExpiredSnapshotReturnsNull(): void
    {
        $store = new CachedExchangeRateStore($this->pool, 1);
        $store->save($this->createSnapshot());

        self::assertNotNull($store->get());

        usleep(1_200_000);

        self::assertNull($store->get());
    }

    /** Создаёт Redis-пул в пространстве ключей текущего теста. */
    private function createPool(): RedisAdapter
    {
        return new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            $this->namespace,
        );
    }

    /** Создаёт фиксированный снимок для проверки сохранения данных. */
    private function createSnapshot(): ExchangeRateSnapshot
    {
        return new ExchangeRateSnapshot(
            asOf: new \DateTimeImmutable('2026-12-05T00:00:00+03:00'),
            fetchedAt: new \DateTimeImmutable('2026-12-06T10:00:00+00:00'),
            rates: [
                'USD' => 83.3782,
                'EUR' => 90.2736,
            ],
        );
    }
}
