<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\ExchangeRate\CachedExchangeRateStore;
use App\ExchangeRate\CbrExchangeRateProvider;
use App\ExchangeRate\CbrXmlParser;
use App\ExchangeRate\ExchangeRateUpdater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\HttpClient\NativeHttpClient;

/** Проверяет настройки обновления и сохранение выбранных курсов в Redis. */
final class ExchangeRateUpdaterTest extends TestCase
{
    private RedisAdapter $pool;
    private CachedExchangeRateStore $store;

    /** Создаёт отдельное пространство ключей Redis для теста. */
    protected function setUp(): void
    {
        $this->pool = new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            'test_updater_'.bin2hex(random_bytes(8)),
        );
        $this->store = new CachedExchangeRateStore($this->pool, 60);
    }

    /** Удаляет только данные текущего теста. */
    protected function tearDown(): void
    {
        $this->pool->clear();
    }

    /** Обновление сохраняет только валюты из настроек, а не все валюты ответа ЦБ. */
    public function testSavesOnlyConfiguredCurrencies(): void
    {
        $snapshot = $this->createUpdater(['EUR'])->update();

        self::assertSame(['EUR'], array_keys($snapshot->rates));
        self::assertEqualsWithDelta(90.2736, $snapshot->rates['EUR'], 0.00000001);
        self::assertEquals($snapshot, $this->store->get());
    }

    /** Неверный список валют отклоняется до получения и сохранения курсов. */
    #[DataProvider('invalidCurrencyLists')]
    public function testRejectsInvalidConfiguredCurrencyList(array $currencies): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createUpdater($currencies);
    }

    /** Возвращает пустой список, неверные коды и значения другого типа. */
    public static function invalidCurrencyLists(): iterable
    {
        yield 'пустой список' => [[]];
        yield 'нижний регистр' => [['usd']];
        yield 'неверная длина кода' => [['US']];
        yield 'нестроковый элемент списка' => [['USD', 123]];
    }

    /** Создаёт обновление с настоящими провайдером и хранилищем. */
    private function createUpdater(array $currencies): ExchangeRateUpdater
    {
        return new ExchangeRateUpdater(
            new CbrExchangeRateProvider(
                new NativeHttpClient(),
                new CbrXmlParser(),
                rtrim($_ENV['WIREMOCK_URL'], '/').'/scripts/XML_daily.asp',
            ),
            $this->store,
            $currencies,
        );
    }
}
