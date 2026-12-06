<?php

declare(strict_types=1);

namespace App\ExchangeRate;

/** Преобразует XML ЦБ в проверенный снимок курсов за единицу валюты. */
final class CbrXmlParser
{
    /**
     * Разбирает ответ ЦБ и проверяет наличие всех запрошенных валют.
     *
     * @param list<string> $currencies
     *
     * @throws ProviderUnavailableException
     */
    public function parse(
        string $content,
        array $currencies,
        \DateTimeImmutable $fetchedAt,
    ): ExchangeRateSnapshot {
        if ($currencies === []) {
            throw new \InvalidArgumentException('Список валют пуст.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string(
                $content,
                \SimpleXMLElement::class,
                LIBXML_NONET,
            );

            if ($xml === false || $xml->getName() !== 'ValCurs') {
                throw new ProviderUnavailableException('Получен некорректный XML от ЦБ РФ.');
            }

            $date = trim((string) $xml['Date']);

            $asOf = \DateTimeImmutable::createFromFormat(
                '!d.m.Y',
                $date,
                new \DateTimeZone('Europe/Moscow'),
            );

            if ($asOf === false || $asOf->format('d.m.Y') !== $date) {
                throw new ProviderUnavailableException('Некорректная дата курсов валют ЦБ РФ.');
            }

            $requested = array_fill_keys($currencies, true);
            $rates = [];

            foreach ($xml->Valute as $currency) {
                $code = trim((string) $currency->CharCode);

                if (!isset($requested[$code])) {
                    continue;
                }

                $nominal = trim((string) $currency->Nominal);
                $nominalValue = filter_var(
                    ltrim($nominal, '0'),
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]],
                );
                $value = str_replace(
                    ',',
                    '.',
                    trim((string) $currency->Value),
                );

                if (
                    isset($rates[$code])
                    || !ctype_digit($nominal)
                    || $nominalValue === false
                    || !preg_match('/\A\d+(?:\.\d+)?\z/', $value)
                ) {
                    throw new ProviderUnavailableException(
                        sprintf('Некорректный курс валюты %s в ответе ЦБ РФ.', $code),
                    );
                }

                $rate = (float) $value / $nominalValue;

                if (!is_finite($rate) || $rate <= 0) {
                    throw new ProviderUnavailableException(
                        sprintf('Некорректный курс валюты %s в ответе ЦБ РФ.', $code),
                    );
                }

                $rates[$code] = $rate;
            }

            if (count($rates) !== count($requested)) {
                throw new ProviderUnavailableException(
                    'Ответ ЦБ РФ содержит не все запрошенные валюты.',
                );
            }

            return new ExchangeRateSnapshot(
                asOf: $asOf,
                fetchedAt: $fetchedAt,
                rates: $rates,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
