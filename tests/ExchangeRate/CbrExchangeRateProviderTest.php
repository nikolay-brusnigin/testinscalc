<?php

declare(strict_types=1);

namespace App\Tests\ExchangeRate;

use App\ExchangeRate\CbrExchangeRateProvider;
use App\ExchangeRate\CbrXmlParser;
use App\ExchangeRate\ProviderUnavailableException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

/** Проверяет получение курсов настоящим HTTP-клиентом через WireMock. */
final class CbrExchangeRateProviderTest extends TestCase
{
    /** Провайдер загружает выбранную валюту и фиксирует фактическое время получения. */
    public function testFetchesConfiguredCurrencyAndRecordsFetchTime(): void
    {
        $before = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $snapshot = $this->createProvider()->fetch(['USD']);

        $after = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame(['USD'], array_keys($snapshot->rates));
        self::assertEqualsWithDelta(83.3782, $snapshot->rates['USD'], 0.00000001);
        self::assertGreaterThanOrEqual($before, $snapshot->fetchedAt);
        self::assertLessThanOrEqual($after, $snapshot->fetchedAt);
        self::assertSame('UTC', $snapshot->fetchedAt->getTimezone()->getName());
    }

    /** Пустой список валют отклоняется как ошибка конфигурации. */
    public function testRejectsEmptyCurrencyList(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createProvider()->fetch([]);
    }

    /** Ошибка HTTP сохраняется как причина ошибки доступности провайдера. */
    public function testWrapsHttpFailure(): void
    {
        try {
            $this->createProvider('/scripts/XML_daily-unavailable.asp')->fetch(['USD']);
        } catch (ProviderUnavailableException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(HttpExceptionInterface::class, $previous);
            self::assertSame(503, $previous->getResponse()->getStatusCode());

            return;
        }

        self::fail('Ожидалась ошибка доступности источника курсов.');
    }

    /** Успешный HTTP-статус не делает ответ без XML курсов допустимым. */
    public function testRejectsSuccessfulResponseWithoutRateXml(): void
    {
        $this->expectException(ProviderUnavailableException::class);
        $this->expectExceptionMessage('Получен некорректный XML от ЦБ РФ.');

        $this->createProvider('/__admin/health')->fetch(['USD']);
    }

    /** Создаёт провайдер с реальным HTTP-клиентом без изменения настроек WireMock. */
    private function createProvider(
        string $path = '/scripts/XML_daily.asp',
    ): CbrExchangeRateProvider {
        return new CbrExchangeRateProvider(
            new NativeHttpClient(),
            new CbrXmlParser(),
            rtrim($_ENV['WIREMOCK_URL'], '/').$path,
        );
    }
}
