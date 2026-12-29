# Balances

PHP 8.4, Symfony 7.4, Doctrine ORM, PostgreSQL 17 и RabbitMQ 4. Для локального запуска нужны Docker Compose и Make.

## Запуск

Выполните `make up`, затем `make status`. Для остановки с сохранением данных используйте `make down`. Перед сменой версии выполните `make down`, затем запустите новую версию через `make up`.

`make test` запускает проверки в отдельном контейнере с базой `balances_test` и vhost `/balances_test`. `make check` дополнительно проверяет Composer, PHPStan, стиль PSR-2, контейнер и схему БД. GitHub Actions запускает эту команду на push и pull request. Настройки локальных сервисов находятся в `.env`, процесса PHP в `.env.dev` и `.env.test`.

## Операции

Отправьте команду через RabbitMQ Management на `localhost:15672` в очередь `balance.commands` виртуального хоста `/`. Учётные данные указаны в `.env`. Сумма задаётся строкой в минимальных единицах валюты. Повтор с тем же `operationId` и параметрами не меняет баланс повторно.

`credit` зачисляет средства. `debit` списывает средства. Для `transfer` укажите также `recipientId`. `reserve` требует `holdId`. Для `confirm` и `cancel` передайте `version`, новый `operationId`, `type` и исходный `holdId`.

Состояние можно проверить через `make balances`, `make operations` и `make events`.

Событие записывается в Outbox в транзакции операции. Издатель повторяет отправку до подтверждения. Подписчик отсеивает дубли по `eventId`. `make failed` показывает ошибки обработки команд. После устранения причины выполните `make retry id=15`, подставив ID записи.

## Архитектура

Воркер получает команду из `balance.commands` и сохраняет результат вместе с событием. Издатель читает событие из таблицы [`messaging.outbox`](config/packages/messenger.yaml#L8) и отправляет его в RabbitMQ.

![В Т1 воркер сохраняет операцию и событие. В Т2 издатель отмечает получение события, затем публикует его вне транзакции. При успехе он удаляет запись, при ошибке сначала создаёт повтор.](docs/architecture.svg)

### Границы Transactional Outbox

Бирюзовая рамка объединяет запись и доставку события. Каждая фиолетовая рамка обозначает отдельную транзакцию PostgreSQL. В Т1 изменения счетов, проводок и резервов зависят от типа операции.

- **Сбой при записи.** Если событие не удалось сохранить, [Т1 откатывается целиком](tests/Integration/OutboxDeliveryTest.php#L26). Балансы остаются прежними.
- **Ошибка публикации.** В Т3 издатель записывает отложенный повтор с тем же `eventId`, в Т4 удаляет исходную запись. Когда наступает время повтора, один из издателей снова начинает с Т2.
- **Остановка после отправки.** Если издатель не успел удалить запись, она снова доступна через [60 секунд](config/packages/messenger.yaml#L11) с момента получения. Подписчик может [получить событие дважды](tests/Integration/OutboxDeliveryTest.php#L92) и должен отсеивать повторы по `eventId`.

<details>
<summary>Реализация в коде</summary>

| Этап | Где смотреть |
|---|---|
| Приём команды | [CommandEnvelopeFactory](src/Gateway/Infrastructure/Messenger/Transport/CommandEnvelopeFactory.php#L31) разбирает сообщение. [BalanceOperationHandler](src/Entrypoint/Messenger/Handler/BalanceOperationHandler.php#L23) передаёт команду в сервис. |
| Т1 · Обработка | [OperationTransaction](src/Gateway/Infrastructure/Doctrine/OperationTransaction.php#L31) управляет транзакцией. [OperationProcessorService](src/Service/OperationProcessorService.php#L56) регистрирует операцию и вызывает [BalanceOperationService](src/Service/BalanceOperationService.php#L39) для изменения баланса. |
| Т1 · Расчёт остатков | [AccountMapper](src/Mapper/AccountMapper.php) читает оба остатка. [AccountBalance](src/ValueObject/AccountBalance.php) рассчитывает новые значения. Маппер записывает их в тот же счёт. [OperationState](src/ValueObject/OperationState.php) и [HoldState](src/ValueObject/HoldState.php) проверяют переходы статусов. |
| Т1 · Запись события | [DatabaseOutboxWriter](src/Gateway/Infrastructure/Messenger/Outbox/DatabaseOutboxWriter.php#L25) сохраняет событие до общего `COMMIT`. |
| Подтверждение команды | [RabbitMqCommandTransport](src/Gateway/Infrastructure/Messenger/Transport/RabbitMqCommandTransport.php#L86) отправляет ACK после Т1. [RabbitMqConnection](src/Gateway/Infrastructure/RabbitMq/RabbitMqConnection.php#L28) обеспечивает отдельные соединения для чтения команд и публикации повторов. |
| Т2 · Получение | [Транспорт Doctrine Messenger](config/packages/messenger.yaml#L11) блокирует строку и обновляет `delivered_at`. После фиксации транзакции событие получает [BalanceEventHandler](src/Entrypoint/Messenger/Handler/BalanceEventHandler.php#L20). |
| Публикация | [BalanceEventPublisher](src/Gateway/Infrastructure/RabbitMq/BalanceEventPublisher.php#L27) кодирует `balance.applied` или `balance.rejected` в JSON. [RabbitMqMessagePublisher](src/Gateway/Infrastructure/RabbitMq/RabbitMqMessagePublisher.php#L29) отправляет событие в `balance.events` и ждёт подтверждения. |
| Т3 и Т4 · Повтор | [Стратегия повторов Messenger](config/packages/messenger.yaml#L12) задаёт задержку следующей попытки. |

</details>

### Проверка и хранение сообщений

[BalanceMessageCodec](src/Gateway/Infrastructure/Codec/BalanceMessageCodec.php) проверяет размер, версию и повторяющиеся ключи JSON. Сумму он переводит из строки в целое без потери точности. Symfony Serializer собирает [BalanceOperationDto](src/Dto/Message/BalanceOperationDto.php), а Validator проверяет его по атрибутам с учётом типа операции.

В `messaging.outbox` и `messaging.failed` Messenger сохраняет DTO и метаданные повторов штатным JSON-сериализатором. [StoredMessageGuard](src/Gateway/Infrastructure/Messenger/Serializer/StoredMessageGuard.php) проверяет тип и содержимое сообщения при чтении и предотвращает удаление повреждённой записи. Старый формат этих таблиц не поддерживается.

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

Все команды, ограничения, коды ошибок и порядок повторной обработки описаны в [протоколе v1](docs/protocol.md).
