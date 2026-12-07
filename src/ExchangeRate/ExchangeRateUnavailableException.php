<?php

declare(strict_types=1);

namespace App\ExchangeRate;

/** Сообщает об отсутствии пригодного для расчёта курса валюты. */
final class ExchangeRateUnavailableException extends \RuntimeException
{
}
