.PHONY: up status down test
.DEFAULT_GOAL := up

# macOS IDEs can start Make with only the system directories in PATH.
ifeq ($(shell uname -s),Darwin)
export PATH := $(PATH):/usr/local/bin:$(HOME)/.docker/bin:/opt/homebrew/bin:/Applications/Docker.app/Contents/Resources/bin
endif

# Let env resolve Docker using the exported PATH even with GNU Make 3.81.
compose = env docker compose
up:
	$(compose) up -d --wait postgres rabbitmq
	$(compose) run --rm --build --no-deps php

status:
	$(compose) ps
	$(compose) run --rm --no-deps php php bin/console balances:health

down:
	$(compose) down

test:
	$(compose) run --rm --build test
