# Сервис подсчета страховой суммы

- cron, актуализирующий курсы валют в redis (src/Command/RefreshExchangeRatesCommand.php)
- сам сервис получения курсов валют (src/ExchangeRate)
- контроллер с эндпоинтом подсчета суммы страхования (src/Controller/InsuranceController.php)
- сервис калькуляции (src/Insurance/InsuranceCalculator.php)
- перехват исключений для корректного json-ответа (src/EventListener/ApiExceptionListener.php)
- Rate limit

Первый запуск:
```shell
make build
make up
```

Запуск тестов:
```shell
make test
```

Ручное обновление курсов:
```shell
docker compose exec -T php php bin/console app:exchange-rates:refresh --no-interaction
```

Cron для запуска сбора курсов валют раз в 5мин:
```shell
*/5 * * * * cd /path/to/project && /usr/bin/docker compose exec -T -e APP_ENV=prod php php bin/console app:exchange-rates:refresh --no-interaction
```

Расчёт стоимости страхования выполняется методом `POST /api/insurance/calculate`.
Перед первым расчётом необходимо обновить курсы командой выше.

Пример запроса:
```shell
curl http://localhost:8080/api/insurance/calculate \
    -H 'Content-Type: application/json' \
    --data '{
        "sumInsured": 30000,
        "startDate": "2025-10-01",
        "endDate": "2025-10-03",
        "currency": "EUR"
    }'
```

Все ответы содержат поля `success`, `data` и `error`.
При успехе `data` содержит результат расчёта, а `error` равен `null`.
Например, при курсе EUR 80 рублей ответ будет таким:
```json
{
    "success": true,
    "data": {
        "totalCost": 1.8,
        "totalCostRub": 144.0,
        "days": 3,
        "dailyCoefficient": 0.6,
        "exchangeRate": 80.0,
        "sumInsured": 30000
    },
    "error": null
}
```

При ошибке `data` является пустым объектом, а `error` содержит текст ошибки:
```json
{
    "success": false,
    "data": {},
    "error": "Курсы валют временно недоступны."
}
```

Некорректный JSON возвращает HTTP 400, неподдерживаемый Content-Type — 415,
ошибки полей — 422, превышение лимита запросов — 429, недоступный курс — 503,
внутренняя ошибка — 500.
Технические подробности внутренних ошибок не включаются в ответ.

Допустимые суммы и коэффициенты задаются в `insurance.daily_coefficients` в
`config/services.yaml`, валюты — в `EXCHANGE_RATE_CURRENCIES`.
