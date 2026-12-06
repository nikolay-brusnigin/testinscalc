<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\ExchangeRate\ExchangeRateSnapshot;
use App\ExchangeRate\ExchangeRateStoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\Client;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/** Проверяет расчёт и единый формат HTTP-ответов с настоящим Redis. */
final class InsuranceControllerTest extends WebTestCase
{
    private const REQUEST_LIMIT = 3;
    private const RATE_LIMIT_ENVIRONMENT = [
        'INSURANCE_RATE_LIMIT' => '3',
        'INSURANCE_RATE_INTERVAL' => '1 minute',
    ];

    private KernelBrowser $client;
    private RedisAdapter $pool;
    private RedisAdapter $rateLimiterPool;
    private ExchangeRateStoreInterface $store;
    private string $ratesNamespace;
    private string $rateLimiterNamespace;
    private bool $hasPerformedRequest = false;
    private array $savedEnvironment;
    private array $savedServer;
    private array $savedProcessEnvironment = [];

    /** Создаёт отдельное пространство ключей Redis для каждого теста. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->savedEnvironment = $_ENV;
        $this->savedServer = $_SERVER;

        foreach (self::RATE_LIMIT_ENVIRONMENT as $name => $value) {
            $this->savedProcessEnvironment[$name] = getenv($name);
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }

        $this->ratesNamespace = 'test_api_insurance_'.bin2hex(random_bytes(8));
        $this->rateLimiterNamespace = 'test_api_limiter_'.bin2hex(random_bytes(8));
        $this->startClient();
    }

    /** Удаляет только ключи текущего теста. */
    protected function tearDown(): void
    {
        try {
            if (isset($this->pool)) {
                $this->pool->clear();
            }

            if (isset($this->rateLimiterPool)) {
                $this->rateLimiterPool->clear();
            }
        } finally {
            parent::tearDown();

            $_ENV = $this->savedEnvironment;
            $_SERVER = $this->savedServer;

            foreach ($this->savedProcessEnvironment as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }

    /** Проверяет порог из конфигурации и сохранение счётчика после перезапуска ядра. */
    public function testRateLimitPersistsAcrossKernelReboots(): void
    {
        $this->saveRates(['EUR' => 80.0]);

        for ($request = 0; $request < self::REQUEST_LIMIT; ++$request) {
            $this->sendJson(self::validRequest());
            self::assertResponseStatusCodeSame(200);
        }

        $this->sendJson(self::validRequest());

        $this->assertRateLimitResponse();
    }

    /** Проверяет независимые счётчики клиентов с разными IP-адресами. */
    public function testRateLimitIsIndependentForEachClientIp(): void
    {
        $this->saveRates(['EUR' => 80.0]);

        for ($request = 0; $request < self::REQUEST_LIMIT; ++$request) {
            $this->sendJson(self::validRequest(), ['REMOTE_ADDR' => '192.0.2.10']);
            self::assertResponseStatusCodeSame(200);
        }

        $this->sendJson(self::validRequest(), ['REMOTE_ADDR' => '192.0.2.10']);
        $this->assertRateLimitResponse();

        $this->sendJson(self::validRequest(), ['REMOTE_ADDR' => '192.0.2.11']);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->readResponse()->success);
    }

    /** Проверяет расходование лимита запросами с ошибками входных данных. */
    #[DataProvider('invalidLimitedRequests')]
    public function testInvalidRequestConsumesRateLimit(
        string $body,
        string $contentType,
        int $expectedStatus,
    ): void {
        for ($request = 0; $request < self::REQUEST_LIMIT; ++$request) {
            $this->sendRawJson($body, ['CONTENT_TYPE' => $contentType]);
            $this->assertErrorResponse($expectedStatus);
        }

        $this->sendJson(self::validRequest());

        $this->assertRateLimitResponse();
    }

    /** Содержит ошибки валидации, JSON и формата тела запроса. */
    public static function invalidLimitedRequests(): iterable
    {
        yield 'неподдерживаемая страховая сумма' => [
            json_encode(array_replace(self::validRequest(), ['sumInsured' => 40000]), JSON_THROW_ON_ERROR),
            'application/json',
            422,
        ];
        yield 'повреждённый JSON' => ['{', 'application/json', 400];
        yield 'неподдерживаемый Content-Type' => [
            json_encode(self::validRequest(), JSON_THROW_ON_ERROR),
            'text/plain',
            415,
        ];
    }

    /** Проверяет, что неподтверждённый заголовок прокси не обходит лимит по IP. */
    public function testForwardedHeaderDoesNotBypassRateLimit(): void
    {
        $this->saveRates(['EUR' => 80.0]);

        for ($request = 0; $request < self::REQUEST_LIMIT; ++$request) {
            $this->sendJson(self::validRequest(), [
                'REMOTE_ADDR' => '192.0.2.20',
                'HTTP_X_FORWARDED_FOR' => '198.51.100.'.($request + 1),
            ]);
            self::assertResponseStatusCodeSame(200);
        }

        $this->sendJson(self::validRequest(), [
            'REMOTE_ADDR' => '192.0.2.20',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.100',
        ]);

        $this->assertRateLimitResponse();
    }

    /** Проверяет стоимость, оба тарифа и включительное число дней через HTTP. */
    #[DataProvider('tripExamples')]
    public function testCalculatesInsuranceOverHttp(
        string $startDate,
        string $endDate,
        int $sumInsured,
        int $expectedDays,
        float $expectedCoefficient,
        float $expectedCost,
        float $expectedCostRub,
    ): void {
        $this->saveRates(['EUR' => 80.0]);

        $this->sendJson([
            'sumInsured' => $sumInsured,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'currency' => 'EUR',
        ]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->readResponse();

        self::assertTrue($response->success);
        self::assertNull($response->error);
        self::assertEqualsCanonicalizing(
            ['totalCost', 'totalCostRub', 'days', 'dailyCoefficient', 'exchangeRate', 'sumInsured'],
            array_keys(get_object_vars($response->data)),
        );
        self::assertSame($expectedDays, $response->data->days);
        self::assertSame($sumInsured, $response->data->sumInsured);
        self::assertSame($expectedCoefficient, $response->data->dailyCoefficient);
        self::assertSame($expectedCost, $response->data->totalCost);
        self::assertSame($expectedCostRub, $response->data->totalCostRub);
        self::assertSame(80.0, $response->data->exchangeRate);
    }

    /** Содержит пример задания, однодневную поездку и переходы календарных дат. */
    public static function tripExamples(): iterable
    {
        yield 'пример задания и прошедшие даты' => [
            '2025-10-01', '2025-10-03', 30000, 3, 0.6, 1.8, 144.0,
        ];
        yield 'один день и тариф 50000' => [
            '2025-10-01', '2025-10-01', 50000, 1, 0.8, 0.8, 64.0,
        ];
        yield 'високосный день' => [
            '2024-02-28', '2024-03-01', 30000, 3, 0.6, 1.8, 144.0,
        ];
        yield 'переход на следующий год' => [
            '2025-12-31', '2026-01-01', 50000, 2, 0.8, 1.6, 128.0,
        ];
    }

    /** Проверяет округление денег и использование полного курса при конвертации. */
    public function testUsesFullExchangeRatePrecisionOverHttp(): void
    {
        $this->saveRates(['USD' => 83.37823456]);

        $this->sendJson([
            'sumInsured' => 50000,
            'startDate' => '2025-01-01',
            'endDate' => '2025-12-31',
            'currency' => 'USD',
        ]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->readResponse();

        self::assertTrue($response->success);
        self::assertNull($response->error);
        self::assertSame(365, $response->data->days);
        self::assertSame(292.0, $response->data->totalCost);
        self::assertSame(24346.44, $response->data->totalCostRub);
        self::assertSame(83.3782, $response->data->exchangeRate);
    }

    /** Проверяет ошибки полей до обращения к пустому кешу курсов. */
    #[DataProvider('invalidFields')]
    public function testRejectsInvalidFieldsBeforeReadingRates(array $changes): void
    {
        $this->sendJson(array_replace(self::validRequest(), $changes));

        $this->assertErrorResponse(422);
    }

    /** Содержит неподдерживаемые значения, неверные типы и ошибочные даты. */
    public static function invalidFields(): iterable
    {
        yield 'неподдерживаемая страховая сумма' => [['sumInsured' => 40000]];
        yield 'нулевая страховая сумма' => [['sumInsured' => 0]];
        yield 'отрицательная страховая сумма' => [['sumInsured' => -30000]];
        yield 'сумма числовой строкой' => [['sumInsured' => '30000']];
        yield 'сумма строкой' => [['sumInsured' => 'invalid']];
        yield 'сумма целым float' => [['sumInsured' => 30000.0]];
        yield 'сумма дробным float' => [['sumInsured' => 30000.5]];
        yield 'сумма булевым значением' => [['sumInsured' => true]];
        yield 'сумма null' => [['sumInsured' => null]];
        yield 'сумма массивом' => [['sumInsured' => [30000]]];
        yield 'валюта не поддерживается' => [['currency' => 'JPY']];
        yield 'валюта в нижнем регистре' => [['currency' => 'eur']];
        yield 'короткий код валюты' => [['currency' => 'EU']];
        yield 'длинный код валюты' => [['currency' => 'EURO']];
        yield 'пустой код валюты' => [['currency' => '']];
        yield 'код валюты с пробелами' => [['currency' => ' EUR ']];
        yield 'валюта числом' => [['currency' => 123]];
        yield 'валюта массивом' => [['currency' => ['EUR']]];
        yield 'пустая дата начала' => [['startDate' => '']];
        yield 'пустая дата окончания' => [['endDate' => '']];
        yield 'дата в другом формате' => [['startDate' => '01.10.2025']];
        yield 'месяц без ведущего нуля' => [['startDate' => '2025-1-01']];
        yield 'день без ведущего нуля' => [['startDate' => '2025-10-1']];
        yield 'несуществующая дата начала' => [['startDate' => '2025-02-30']];
        yield 'несуществующая дата окончания' => [['endDate' => '2025-11-31']];
        yield 'високосный день в невисокосном году' => [['startDate' => '2025-02-29']];
        yield 'дата с нулевым годом' => [['startDate' => '0000-01-01']];
        yield 'дата вместе со временем' => [['startDate' => '2025-10-01T00:00:00']];
        yield 'дата с пробелами' => [['startDate' => ' 2025-10-01 ']];
        yield 'начало позже окончания' => [['startDate' => '2025-10-04']];
        yield 'дата числом' => [['startDate' => 20251001]];
        yield 'дата массивом' => [['endDate' => ['2025-10-03']]];
        yield 'дата null' => [['startDate' => null]];
        yield 'неизвестное поле' => [['extraField' => 'value']];
    }

    /** Проверяет обязательность каждого поля запроса. */
    #[DataProvider('requiredFields')]
    public function testRejectsMissingField(string $field): void
    {
        $request = self::validRequest();
        unset($request[$field]);

        $this->sendJson($request);

        $this->assertErrorResponse(422);
    }

    /** Перечисляет обязательные поля DTO запроса. */
    public static function requiredFields(): iterable
    {
        yield 'страховая сумма' => ['sumInsured'];
        yield 'начало поездки' => ['startDate'];
        yield 'окончание поездки' => ['endDate'];
        yield 'валюта' => ['currency'];
    }

    /** Проверяет повреждённый и пустой JSON. */
    #[DataProvider('malformedJsonBodies')]
    public function testRejectsMalformedJson(string $body): void
    {
        $this->sendRawJson($body);

        $this->assertErrorResponse(400);
    }

    /** Содержит синтаксические ошибки JSON. */
    public static function malformedJsonBodies(): iterable
    {
        yield 'не закрыт объект' => ['{"sumInsured":30000'];
        yield 'лишняя запятая' => ['{"sumInsured":30000,}'];
        yield 'пустое тело' => [''];
    }

    /** Проверяет корневые значения JSON, которые не являются объектом запроса. */
    #[DataProvider('invalidRootBodies')]
    public function testRejectsInvalidJsonRoot(string $body): void
    {
        $this->sendRawJson($body);

        $this->assertErrorResponse([400, 422]);
    }

    /** Содержит null, скаляры и массивы вместо DTO. */
    public static function invalidRootBodies(): iterable
    {
        yield 'null вместо объекта' => ['null'];
        yield 'строка вместо объекта' => ['"invalid"'];
        yield 'число вместо объекта' => ['30000'];
        yield 'булево значение вместо объекта' => ['true'];
        yield 'пустой массив вместо объекта' => ['[]'];
        yield 'массив объектов вместо объекта' => ['[{}]'];
    }

    /** Проверяет отказ от неподдерживаемого формата тела запроса. */
    public function testRejectsUnsupportedContentType(): void
    {
        $this->client->request(
            'POST',
            '/api/insurance/calculate',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: json_encode(self::validRequest(), JSON_THROW_ON_ERROR),
        );

        $this->assertErrorResponse(415);
    }

    /** Проверяет серверную ошибку, когда курсов в Redis нет. */
    public function testReturnsServiceUnavailableWhenRatesAreMissing(): void
    {
        $this->sendJson(self::validRequest());

        $this->assertErrorResponse(503);
    }

    /** Проверяет серверную ошибку при отсутствии выбранной валюты. */
    public function testReturnsServiceUnavailableWhenRequestedCurrencyIsMissing(): void
    {
        $this->saveRates(['USD' => 80.0]);

        $this->sendJson(self::validRequest());

        $this->assertErrorResponse(503);
    }

    /** Проверяет безопасный формат ответа при внутренней ошибке расчёта. */
    public function testDoesNotExposeInternalExceptionDetails(): void
    {
        $this->saveRates(['EUR' => PHP_FLOAT_MAX]);

        $this->sendJson(self::validRequest());

        $response = $this->assertErrorResponse(500);
        self::assertStringNotContainsString('LogicException', $response->error);
        self::assertStringNotContainsString('InsuranceCalculator', $response->error);
        self::assertStringNotContainsString('/app/', $response->error);
        self::assertStringNotContainsString('некорректный результат', $response->error);
    }

    /** Проверяет единый формат ошибок маршрутизации API без заголовка Accept. */
    #[DataProvider('routingErrors')]
    public function testReturnsEnvelopeForRoutingErrors(
        string $method,
        string $path,
        int $expectedStatus,
    ): void {
        $this->client->request($method, $path);

        $this->assertErrorResponse($expectedStatus);

        if ($expectedStatus === 405) {
            self::assertResponseHasHeader('Allow');
            self::assertStringContainsString('POST', $this->client->getResponse()->headers->get('Allow'));
        }
    }

    /** Перечисляет неизвестный маршрут и запрещённый HTTP-метод. */
    public static function routingErrors(): iterable
    {
        yield 'неизвестный маршрут API' => ['GET', '/api/unknown', 404];
        yield 'запрещённый метод расчёта' => ['GET', '/api/insurance/calculate', 405];
    }

    /** Возвращает корректный запрос с прошедшими датами. */
    private static function validRequest(): array
    {
        return [
            'sumInsured' => 30000,
            'startDate' => '2025-10-01',
            'endDate' => '2025-10-03',
            'currency' => 'EUR',
        ];
    }

    /** Отправляет JSON с сохранением различия между int и float. */
    private function sendJson(array $request, array $server = []): void
    {
        $this->sendRawJson(json_encode(
            $request,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        ), $server);
    }

    /** Отправляет тело запроса через настоящий HTTP-стек Symfony. */
    private function sendRawJson(string $body, array $server = []): void
    {
        if ($this->hasPerformedRequest) {
            self::ensureKernelShutdown();
            $this->startClient();
        }

        $this->client->request(
            'POST',
            '/api/insurance/calculate',
            server: array_replace([
                'CONTENT_TYPE' => 'application/json',
                'REMOTE_ADDR' => '192.0.2.1',
            ], $server),
            content: $body,
        );
        $this->hasPerformedRequest = true;
    }

    /** Подключает к новому ядру реальные Redis-пулы с прежними пространствами ключей. */
    private function startClient(): void
    {
        $this->client = self::createClient();
        $this->pool = new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            $this->ratesNamespace,
        );
        $this->rateLimiterPool = new RedisAdapter(
            new Client($_ENV['TEST_REDIS_URL']),
            $this->rateLimiterNamespace,
        );

        self::getContainer()->set('exchange_rates.cache', $this->pool);
        self::getContainer()->set('insurance_rate_limiter.cache', $this->rateLimiterPool);
        $this->store = self::getContainer()->get(ExchangeRateStoreInterface::class);
    }

    /** Проверяет русский текст ошибки, общий DTO и время до повторного запроса. */
    private function assertRateLimitResponse(): void
    {
        $response = $this->assertErrorResponse(429);

        self::assertSame('Слишком много запросов. Повторите попытку позже.', $response->error);
        self::assertResponseHasHeader('Retry-After');

        $retryAfter = $this->client->getResponse()->headers->get('Retry-After');
        self::assertNotNull($retryAfter);
        self::assertMatchesRegularExpression('/\A[0-9]+\z/', $retryAfter);
        self::assertGreaterThan(0, (int) $retryAfter);
        // Symfony округляет время окна вверх до целой секунды.
        self::assertLessThanOrEqual(61, (int) $retryAfter);
    }

    /** Читает JSON и проверяет обязательные поля общего DTO ответа. */
    private function readResponse(): \stdClass
    {
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $response = json_decode($content, flags: JSON_THROW_ON_ERROR);

        self::assertInstanceOf(\stdClass::class, $response);
        self::assertEqualsCanonicalizing(
            ['success', 'data', 'error'],
            array_keys(get_object_vars($response)),
        );
        self::assertIsBool($response->success);
        self::assertInstanceOf(\stdClass::class, $response->data);

        return $response;
    }

    /** Проверяет статус и пустой объект данных в ошибочном ответе. */
    private function assertErrorResponse(int|array $expectedStatus): \stdClass
    {
        self::assertContains(
            $this->client->getResponse()->getStatusCode(),
            (array) $expectedStatus,
        );
        $response = $this->readResponse();

        self::assertFalse($response->success);
        self::assertSame([], get_object_vars($response->data));
        self::assertIsString($response->error);
        self::assertNotSame('', trim($response->error));

        return $response;
    }

    /** Сохраняет курсы в настоящем Redis с изоляцией текущего теста. */
    private function saveRates(array $rates): void
    {
        $this->store->save(new ExchangeRateSnapshot(
            asOf: new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')),
            fetchedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            rates: $rates,
        ));
    }
}
