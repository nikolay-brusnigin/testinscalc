<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Получает курсы ЦБ по HTTP и передаёт ответ XML-парсеру. */
#[AsAlias(ExchangeRateProviderInterface::class)]
final readonly class CbrExchangeRateProvider implements ExchangeRateProviderInterface
{
    /** Принимает HTTP-клиент, парсер и адрес источника курсов. */
    public function __construct(
        private HttpClientInterface $httpClient,
        private CbrXmlParser $parser,
        #[Autowire(env: 'EXCHANGE_RATE_URL')]
        private string $url,
    ) {
    }

    /** Загружает снимок курсов запрошенных валют. */
    public function fetch(array $currencies): ExchangeRateSnapshot
    {
        if ($currencies === []) {
            throw new \InvalidArgumentException('Список валют пуст.');
        }

        try {
            $content = $this->httpClient->request('GET', $this->url, [
                'timeout' => 3,
                'max_duration' => 10,
            ])->getContent();
        } catch (ExceptionInterface $exception) {
            throw new ProviderUnavailableException(
                'Сервис курсов валют недоступен.',
                previous: $exception,
            );
        }

        return $this->parser->parse(
            content: $content,
            currencies: $currencies,
            fetchedAt: new \DateTimeImmutable(
                'now',
                new \DateTimeZone('UTC'),
            ),
        );
    }
}
