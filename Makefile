.DEFAULT_GOAL := help
.PHONY: load-test help up dev-up test-up down restart status logs logs-worker logs-publisher logs-errors demo examples balances operations events failed retry test check

# macOS IDEs can start Make with only the system directories in PATH.
ifeq ($(shell uname -s),Darwin)
export PATH := $(PATH):/usr/local/bin:$(HOME)/.docker/bin:/opt/homebrew/bin:/Applications/Docker.app/Contents/Resources/bin
endif

# Let env resolve Docker using the exported PATH even with GNU Make 3.81.
compose = env docker compose
console = $(compose) exec -T worker php bin/console
sql = $(compose) exec -T worker php bin/console dbal:run-sql

help:
	@printf '%s\n' \
	  'make up                Разработка (dev)' \
	  'make dev-up            Псевдоним up' \
	  'make demo              Сквозная проверка в отдельном окружении demo' \
	  'make test-up           Псевдоним dev-up' \
	  'make status            Сервисы и очереди' \
	  'make logs              Логи в реальном времени' \
	  'make logs-worker       Логи воркеров' \
	  'make logs-publisher    Логи издателей' \
	  'make logs-errors       Ошибки и предупреждения' \
	  'make examples          Все сценарии в текущем окружении' \
	  'make examples scenario=credit   Один сценарий' \
	  'make balances          Остатки по счетам' \
	  'make operations        Последние операции' \
	  'make events            События с возвратом в очередь' \
	  'make failed            Ошибочные сообщения' \
	  'make retry id=15       Повтор по ID, без ID все доступные' \
	  'make load-test         Нагрузочный тест в отдельном окружении' \
	  'make test              Автотесты в отдельном окружении' \
	  'make check             Автотесты, статический анализ, стиль, DI и схема БД' \
	  'make restart           Перезапуск текущего окружения' \
	  'make down              Остановка с сохранением данных'

up:
	$(compose) up -d --build --wait

dev-up: up

test-up: dev-up

down:
	$(compose) down

restart:
	$(compose) restart worker publisher
	@$(compose) exec -T worker php bin/console balances:health

status:
	@$(compose) ps
	@$(console) balances:health
	@$(console) balances:status

logs:
	$(compose) logs -f --tail=50 worker publisher

logs-worker:
	$(compose) logs -f --tail=50 worker

logs-publisher:
	$(compose) logs -f --tail=50 publisher

logs-errors:
	@$(compose) logs --tail=500 worker publisher | grep -E '"level_name":"(WARNING|ERROR|CRITICAL|ALERT|EMERGENCY)"' || true

demo: compose += --progress quiet -f compose.yaml -f compose.demo.yaml
demo: up
	@$(console) balances:demo

examples:
	@$(console) balances:examples $(if $(scenario),--scenario=$(scenario))

balances:
	@$(sql) 'SELECT user_id, currency, total_balance, reserved_balance, total_balance - reserved_balance AS available FROM business.account ORDER BY user_id, currency'

operations:
	@$(sql) 'SELECT id, created_at, operation_id, type, status, error_key, amount FROM business.operation ORDER BY id DESC LIMIT 20'

events:
	@$(console) balances:events

failed:
	@$(sql) "SELECT id, body::json ->> 'reason' AS reason, body::json ->> 'field' AS field, \
		(headers::json ->> 'X-Message-Stamp-Symfony\Component\Messenger\Stamp\ErrorDetailsStamp')::json \
			-> -1 ->> 'exceptionMessage' AS error, \
		(SELECT COALESCE(MAX((stamp ->> 'retryCount')::int), 0) \
			FROM json_array_elements((headers::json ->> 'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp')::json) stamp) AS retries \
		FROM messaging.failed ORDER BY id DESC LIMIT 20"

retry:
	@$(console) balances:retry $(id)

test:
	$(compose) run --rm --build test

check: test
	$(compose) run --rm --no-deps test sh -ec 'composer validate --no-check-publish && \
		composer analyse && composer style && \
		php bin/console lint:container && php bin/console doctrine:schema:validate'

export LOAD_SCENARIO := $(if $(filter undefined,$(origin scenario)),mixed,$(value scenario))
export LOAD_COUNT := $(if $(filter undefined,$(origin count)),$(if $(filter retry,$(LOAD_SCENARIO)),100,10000),$(value count))
export LOAD_RATE := $(if $(filter undefined,$(origin rate)),0,$(value rate))

load-test:
	@bash tests/Load/run.sh
