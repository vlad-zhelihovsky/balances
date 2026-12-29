.PHONY: up dev-up test-up down restart status logs logs-worker logs-errors balances operations events test
.DEFAULT_GOAL := up

# macOS IDEs can start Make with only the system directories in PATH.
ifeq ($(shell uname -s),Darwin)
export PATH := $(PATH):/usr/local/bin:$(HOME)/.docker/bin:/opt/homebrew/bin:/Applications/Docker.app/Contents/Resources/bin
endif

# Let env resolve Docker using the exported PATH even with GNU Make 3.81.
compose = env docker compose
console = $(compose) exec -T worker php bin/console
sql = $(compose) exec -T worker php bin/console dbal:run-sql

up:
	$(compose) up -d --build --wait

dev-up: up

test-up: dev-up

down:
	$(compose) down

restart:
	$(compose) restart worker
	@$(compose) exec -T worker php bin/console balances:health

status:
	@$(compose) ps
	@$(console) balances:health

logs:
	$(compose) logs -f --tail=50 worker

logs-worker:
	$(compose) logs -f --tail=50 worker

logs-errors:
	@$(compose) logs --tail=500 worker | grep -E '"level_name":"(WARNING|ERROR|CRITICAL|ALERT|EMERGENCY)"' || true

balances:
	@$(sql) 'SELECT user_id, currency, total_balance, reserved_balance, total_balance - reserved_balance AS available FROM business.account ORDER BY user_id, currency'

operations:
	@$(sql) 'SELECT id, created_at, operation_id, type, status, error_key, amount FROM business.operation ORDER BY id DESC LIMIT 20'

events:
	@$(console) balances:events

test:
	$(compose) run --rm --build test
