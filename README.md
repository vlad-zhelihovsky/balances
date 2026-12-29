# Balances

PHP 8.4, Symfony 7.4, Doctrine ORM, PostgreSQL 17 и RabbitMQ 4. Для локального запуска нужны Docker Compose и Make.

## Запуск

Выполните `make up`, затем `make status`. Для остановки с сохранением данных используйте `make down`. Перед сменой версии выполните `make down`, затем запустите новую версию через `make up`.

`make test` запускает проверки в отдельном контейнере с базой `balances_test` и vhost `/balances_test`. Настройки локальных сервисов находятся в `.env`, процесса PHP в `.env.dev` и `.env.test`.

## Операции

Отправьте команду через RabbitMQ Management на `localhost:15672` в очередь `balance.commands` виртуального хоста `/`. Учётные данные указаны в `.env`. Сумма задаётся строкой в минимальных единицах валюты. Повтор с тем же `operationId` и параметрами не меняет баланс повторно.

`credit` зачисляет средства. `debit` списывает средства. Для `transfer` укажите также `recipientId`. `reserve` требует `holdId`. Для `confirm` и `cancel` передайте `version`, новый `operationId`, `type` и исходный `holdId`.

Состояние можно проверить через `make balances`, `make operations` и `make events`.

Событие записывается в Outbox в транзакции операции. Издатель повторяет отправку до подтверждения. Подписчик отсеивает дубли по `eventId`. `make failed` показывает ошибки обработки команд. После устранения причины выполните `make retry id=15`, подставив ID записи.

## Протокол взаимодействия

Команда зачисления в `balance.commands`.

```json
{
  "version": 1,
  "operationId": "550e8400-e29b-41d4-a716-446655440000",
  "type": "credit",
  "userId": "12345",
  "currency": "EUR",
  "amountMinor": "10050"
}
```

Событие из `balance.events`.

```json
{
  "eventId": "550e8400-e29b-41d4-a716-446655440000",
  "type": "balance.applied",
  "operationType": "credit",
  "result": "applied",
  "errorCode": null,
  "version": 1,
  "operationId": "550e8400-e29b-41d4-a716-446655440000",
  "userId": "12345",
  "currency": "EUR",
  "amountMinor": "10050"
}
```
