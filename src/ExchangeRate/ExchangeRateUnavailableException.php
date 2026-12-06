<?php

declare(strict_types=1);

namespace App\ExchangeRate;

use Symfony\Component\HttpKernel\Attribute\WithHttpStatus;

/** Сообщает об отсутствии пригодного для расчёта курса валюты. */
#[WithHttpStatus(503)]
final class ExchangeRateUnavailableException extends \RuntimeException
{
}
