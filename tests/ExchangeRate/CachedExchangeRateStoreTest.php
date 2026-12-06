<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\ExchangeRate\CachedExchangeRateStore;
use App\ExchangeRate\ExchangeRateSnapshot;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Symfony\Component\Cache\Adapter\RedisAdapter;

final class CachedExchangeRateStoreTest extends TestCase
{
    private string $namespace;
    private RedisAdapter $pool;

    protected function setUp(): void
    {
        $this->namespace = 'test_fx_'.bin2hex(random_bytes(8));
        $this->pool = $this->createPool();
    }

    protected function tearDown(): void
    {
        if (isset($this->pool)) {
            $this->pool->clear();
        }
    }

    public function testSavesAndReadsSnapshot(): void
    {
        $snapshot = $this->createSnapshot();

        $writer = new CachedExchangeRateStore($this->pool, 60);
        $writer->save($snapshot);

        $reader = new CachedExchangeRateStore($this->createPool(), 60);

        self::assertEquals($snapshot, $reader->get());
    }

    public function testMissingSnapshotReturnsNull(): void
    {
        $store = new CachedExchangeRateStore($this->pool, 60);

        self::assertNull($store->get());
    }

    public function testExpiredSnapshotReturnsNull(): void
    {
        $store = new CachedExchangeRateStore($this->pool, 1);
        $store->save($this->createSnapshot());

        self::assertNotNull($store->get());

        usleep(1_200_000);

        self::assertNull($store->get());
    }

    private function createPool(): RedisAdapter
    {
        return new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            $this->namespace,
        );
    }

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
