<?php

declare(strict_types=1);

namespace App\Controller;

use App\Api\Dto\ApiResponse;
use App\Insurance\Dto\CalculateInsuranceRequest;
use App\Insurance\InsuranceCalculator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/** Принимает JSON-запросы расчёта стоимости страхования. */
final class InsuranceController
{
    /** Передаёт проверенный запрос калькулятору и возвращает общий DTO ответа. */
    #[Route(
        '/api/insurance/calculate',
        name: 'api_insurance_calculate',
        methods: ['POST'],
        format: 'json',
    )]
    #[RateLimit('insurance_calculation')]
    public function calculate(
        #[MapRequestPayload(
            acceptFormat: 'json',
            serializationContext: [
                AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => false,
                // Все поля обязательны: неверный тип отклоняется до вызова конструктора.
                AbstractNormalizer::SKIP_INVALID_ATTRIBUTES => true,
                DenormalizerInterface::COLLECT_EXTRA_ATTRIBUTES_ERRORS => true,
            ],
        )]
        CalculateInsuranceRequest $request,
        InsuranceCalculator $calculator,
    ): JsonResponse {
        return (new JsonResponse())
            ->setEncodingOptions(
                JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_PRESERVE_ZERO_FRACTION,
            )
            ->setData(ApiResponse::success($calculator->calculate($request)));
    }
}
