export LOCAL_UID := $(shell id -u)
export LOCAL_GID := $(shell id -g)

DC := $(shell command -v docker) compose

build:
	$(DC) build --pull
	$(DC) run --rm --no-deps php composer install --no-interaction --prefer-dist

up:
	$(DC) up -d --wait

stop:
	$(DC) stop

down:
	$(DC) down

restart:
	$(DC) restart

logs:
	$(DC) logs -f --tail=100

test:
	$(DC) run --rm --no-deps -e APP_ENV=test php php bin/phpunit $(ARGS)
