<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Api\Dto\ApiResponse;
use App\ExchangeRate\ExchangeRateUnavailableException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/** Приводит ошибки API к общему JSON-формату и сохраняет HTTP-статус. */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -64)]
final class ApiExceptionListener
{
    /** Возвращает сообщение клиенту после штатного логирования исключения. */
    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $exception = $event->getThrowable();
        $status = $exception instanceof HttpExceptionInterface
            ? $exception->getStatusCode()
            : Response::HTTP_INTERNAL_SERVER_ERROR;
        $headers = $exception instanceof HttpExceptionInterface
            ? $exception->getHeaders()
            : [];

        $cause = $exception;

        while ($cause instanceof HttpExceptionInterface && $cause->getPrevious() !== null) {
            $cause = $cause->getPrevious();
        }

        if ($cause instanceof ValidationFailedException) {
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
            $message = $this->validationMessage($cause);
        } elseif ($cause instanceof ExchangeRateUnavailableException) {
            $status = Response::HTTP_SERVICE_UNAVAILABLE;
            $message = 'Курсы валют временно недоступны.';
        } else {
            $message = match ($status) {
                Response::HTTP_BAD_REQUEST => 'Некорректный JSON или структура запроса.',
                Response::HTTP_NOT_FOUND => 'Запрашиваемый ресурс не найден.',
                Response::HTTP_METHOD_NOT_ALLOWED => 'Метод запроса не поддерживается.',
                Response::HTTP_UNSUPPORTED_MEDIA_TYPE => 'Ожидается Content-Type: application/json.',
                Response::HTTP_TOO_MANY_REQUESTS => 'Слишком много запросов. Повторите попытку позже.',
                default => $status >= 500
                    ? 'Внутренняя ошибка сервера.'
                    : 'Некорректный запрос.',
            };
        }

        $event->setResponse(new JsonResponse(
            ApiResponse::failure($message),
            $status,
            $headers,
        ));
    }

    /** Собирает ошибки полей в одно сообщение без технических деталей исключения. */
    private function validationMessage(ValidationFailedException $exception): string
    {
        $messages = [];

        foreach ($exception->getViolations() as $violation) {
            $path = $violation->getPropertyPath();
            $messages[] = $path !== ''
                ? $path.': '.$violation->getMessage()
                : 'Проверьте обязательные поля запроса и их типы.';
        }

        return implode("\n", array_unique($messages)) ?: 'Некорректные данные запроса.';
    }
}
