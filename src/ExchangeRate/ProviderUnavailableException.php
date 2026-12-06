<?php

declare(strict_types=1);

namespace App\ExchangeRate;

/** Сообщает об ошибке источника курсов или некорректном ответе источника. */
final class ProviderUnavailableException extends \RuntimeException
{
}
