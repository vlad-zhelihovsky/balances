# Balances

PHP 8.4, Symfony 7.4, Doctrine ORM, PostgreSQL 17 и RabbitMQ 4. Для локального запуска нужны Docker Compose и Make.

## Запуск

Выполните `make up`, затем `make status`. Для остановки с сохранением данных используйте `make down`. После обновления кода повторите `make up`.

`make test` запускает проверки в отдельном контейнере с базой `balances_test` и vhost `/balances_test`. Настройки локальных сервисов находятся в `.env`, процесса PHP в `.env.dev` и `.env.test`.

Команда запуска устанавливает зависимости и объявляет очередь `balance.commands`, обменник `balance.events` и очередь `balance.audit`. Проверка состояния выполняет запрос к PostgreSQL и проверяет наличие очереди команд в RabbitMQ.
