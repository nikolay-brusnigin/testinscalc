<?php

declare(strict_types=1);

namespace App\ExchangeRate;

final class CbrXmlParser
{
    /**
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
            throw new \InvalidArgumentException('Currency list is empty.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string(
                $content,
                \SimpleXMLElement::class,
                LIBXML_NONET,
            );

            if ($xml === false || $xml->getName() !== 'ValCurs') {
                throw new ProviderUnavailableException('Invalid CBR XML.');
            }

            $date = trim((string) $xml['Date']);

            $asOf = \DateTimeImmutable::createFromFormat(
                '!d.m.Y',
                $date,
                new \DateTimeZone('Europe/Moscow'),
            );

            if ($asOf === false || $asOf->format('d.m.Y') !== $date) {
                throw new ProviderUnavailableException('Invalid CBR rate date.');
            }

            $requested = array_fill_keys($currencies, true);
            $rates = [];

            foreach ($xml->Valute as $currency) {
                $code = trim((string) $currency->CharCode);

                if (!isset($requested[$code])) {
                    continue;
                }

                $nominal = trim((string) $currency->Nominal);
                $value = str_replace(
                    ',',
                    '.',
                    trim((string) $currency->Value),
                );

                if (
                    isset($rates[$code])
                    || !ctype_digit($nominal)
                    || (int) $nominal <= 0
                    || !preg_match('/\A\d+(?:\.\d+)?\z/', $value)
                ) {
                    throw new ProviderUnavailableException(
                        sprintf('Invalid CBR rate for %s.', $code),
                    );
                }

                $rate = (float) $value / (int) $nominal;

                if (!is_finite($rate) || $rate <= 0) {
                    throw new ProviderUnavailableException(
                        sprintf('Invalid CBR rate for %s.', $code),
                    );
                }

                $rates[$code] = $rate;
            }

            if (count($rates) !== count($requested)) {
                throw new ProviderUnavailableException(
                    'CBR response does not contain all requested currencies.',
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
