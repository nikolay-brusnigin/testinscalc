<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\ExchangeRate\ExchangeRateSnapshot;
use App\ExchangeRate\ExchangeRateStoreInterface;
use Psr\Cache\CacheItemPoolInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

/** Проверяет обновление курсов через HTTP, Redis и файловую блокировку. */
final class RefreshExchangeRatesCommandTest extends KernelTestCase
{
    private array $savedEnvironment;
    private array $savedServer;
    private string $lockDirectory;
    private CacheItemPoolInterface $pool;
    private ExchangeRateStoreInterface $store;

    /** Изолирует окружение и каталог блокировок каждого теста. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->savedEnvironment = $_ENV;
        $this->savedServer = $_SERVER;
        $this->lockDirectory = sys_get_temp_dir()
            .'/testinscalc-lock-'.bin2hex(random_bytes(8));

        $_ENV['LOCK_DSN'] = $_SERVER['LOCK_DSN'] =
            'flock://'.$this->lockDirectory;
    }

    /** Очищает тестовый кеш и восстанавливает окружение. */
    protected function tearDown(): void
    {
        try {
            if (isset($this->pool)) {
                $this->pool->clear();
            }
        } finally {
            parent::tearDown();

            $_ENV = $this->savedEnvironment;
            $_SERVER = $this->savedServer;

            foreach (glob($this->lockDirectory.'/*') ?: [] as $file) {
                unlink($file);
            }

            if (is_dir($this->lockDirectory)) {
                rmdir($this->lockDirectory);
            }
        }
    }

    /** Команда сохраняет выбранные курсы из HTTP-ответа в Redis. */
    public function testCommandSavesRatesFromHttpResponse(): void
    {
        $tester = $this->prepareCommand();

        $status = $tester->run(
            ['command' => 'app:exchange-rates:refresh'],
            ['interactive' => false],
        );

        self::assertSame(Command::SUCCESS, $status);

        $snapshot = $this->store->get();

        self::assertNotNull($snapshot);
        self::assertSame('2026-12-05', $snapshot->asOf->format('Y-m-d'));

        self::assertSame(['USD', 'EUR'], array_keys($snapshot->rates));
        self::assertEqualsWithDelta(83.3782, $snapshot->rates['USD'], 0.00000001);
        self::assertEqualsWithDelta(90.2736, $snapshot->rates['EUR'], 0.00000001);
    }

    /** Ошибка источника сохраняет прежние курсы и освобождает блокировку. */
    #[DataProvider('providerFailures')]
    public function testProviderFailurePreservesRatesAndReleasesLock(
        string $path,
        string $expectedMessage,
    ): void
    {
        $tester = $this->prepareCommand($path);

        $previous = new ExchangeRateSnapshot(
            asOf: new \DateTimeImmutable('2026-12-04T00:00:00+03:00'),
            fetchedAt: new \DateTimeImmutable('2026-12-04T10:00:00+00:00'),
            rates: ['USD' => 80.0, 'EUR' => 90.0],
        );

        $this->store->save($previous);

        $status = $tester->run(
            ['command' => 'app:exchange-rates:refresh'],
            ['interactive' => false],
        );

        self::assertNotSame(Command::SUCCESS, $status);
        self::assertStringContainsString(
            $expectedMessage,
            $tester->getDisplay(),
        );
        self::assertEquals($previous, $this->store->get());

        $lock = $this->createLock();

        try {
            self::assertTrue($lock->acquire());
        } finally {
            $lock->release();
        }
    }

    /** Возвращает ошибку HTTP и успешный HTTP-ответ с невалидным XML. */
    public static function providerFailures(): iterable
    {
        yield 'источник возвращает 503' => [
            '/scripts/XML_daily-unavailable.asp',
            'Сервис курсов валют недоступен.',
        ];
        yield 'успешный ответ не содержит XML курсов' => [
            '/__admin/health',
            'Получен некорректный XML от ЦБ РФ.',
        ];
    }

    /** Занятая блокировка предотвращает повторное обновление курсов. */
    public function testCommandSkipsUpdateWhenLockIsHeld(): void
    {
        $tester = $this->prepareCommand();
        $lock = $this->createLock();

        self::assertTrue($lock->acquire());

        try {
            $status = $tester->run(
                ['command' => 'app:exchange-rates:refresh'],
                ['interactive' => false],
            );

            self::assertSame(Command::SUCCESS, $status);
            self::assertStringContainsString(
                'Another exchange rate update is running.',
                $tester->getDisplay(),
            );
            self::assertNull($this->store->get());
        } finally {
            $lock->release();
        }
    }

    /** Создаёт команду с настоящим HTTP-клиентом и очищенным тестовым кешем. */
    private function prepareCommand(
        string $path = '/scripts/XML_daily.asp',
    ): ApplicationTester {
        $_ENV['EXCHANGE_RATE_URL'] = $_SERVER['EXCHANGE_RATE_URL'] =
            rtrim($_ENV['WIREMOCK_URL'], '/').$path;

        $kernel = self::bootKernel();
        $container = self::getContainer();

        $this->pool = new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            'test_command_exchange_rates_'.bin2hex(random_bytes(8)),
        );
        $container->set('exchange_rates.cache', $this->pool);

        $this->store = $container->get(
            ExchangeRateStoreInterface::class,
        );

        $application = new Application($kernel);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    /** Создаёт блокировку с тем же ресурсом и каталогом, что у команды. */
    private function createLock(): LockInterface
    {
        $factory = new LockFactory(
            new FlockStore($this->lockDirectory),
        );

        return $factory->createLock(
            'testinscalc.exchange_rates.refresh',
            ttl: null,
        );
    }
}
