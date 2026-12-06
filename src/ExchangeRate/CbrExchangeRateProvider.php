<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsAlias(ExchangeRateProviderInterface::class)]
final readonly class CbrExchangeRateProvider implements ExchangeRateProviderInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private CbrXmlParser $parser,
        #[Autowire(env: 'EXCHANGE_RATE_URL')]
        private string $url,
    ) {
    }

    public function fetch(array $currencies): ExchangeRateSnapshot
    {
        if ($currencies === []) {
            throw new \InvalidArgumentException('Currency list is empty.');
        }

        try {
            $content = $this->httpClient->request('GET', $this->url, [
                'timeout' => 3,
                'max_duration' => 10,
            ])->getContent();
        } catch (ExceptionInterface $exception) {
            throw new ProviderUnavailableException(
                'The exchange rate provider is unavailable.',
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
