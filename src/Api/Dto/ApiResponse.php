<?php

declare(strict_types=1);

namespace App\Api\Dto;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Фиксирует общий формат успешных ответов и ошибок API. */
#[Exclude]
final readonly class ApiResponse
{
    /** Создаёт ответ с согласованными состоянием, данными и ошибкой. */
    private function __construct(
        public bool $success,
        public object $data,
        public ?string $error,
    ) {
    }

    /** Формирует успешный ответ с данными расчёта. */
    public static function success(object $data): self
    {
        return new self(true, $data, null);
    }

    /** Формирует ошибку с пустым объектом данных. */
    public static function failure(string $error): self
    {
        return new self(false, new \stdClass(), $error);
    }
}
