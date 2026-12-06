# Сервис подсчета страховой суммы

Первый запуск:
```shell
make build
make up
```

Ручное обновление курсов:
```shell
docker compose exec -T php php bin/console app:exchange-rates:refresh --no-interaction
```

Cron для запуска сбора курсов валют раз в 5мин:
```shell
*/5 * * * * cd /path/to/project && /usr/bin/docker compose exec -T -e APP_ENV=prod php php bin/console app:exchange-rates:refresh --no-interaction
```
