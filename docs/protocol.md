# Протокол v1

Отправляйте каждую команду отдельным persistent-сообщением UTF-8 JSON в стандартный обменник RabbitMQ с ключом `balance.commands`. Используйте publisher confirms и mandatory. Дождитесь успешного события перед отправкой зависимой команды.

| Поле | Тип | Обязательность |
|---|---|---|
| `version` | целое число `1` | всегда |
| `operationId` | строка | всегда, уникальный ID операции |
| `type` | строка | всегда, один из типов ниже |
| `userId` | строка | `credit`, `debit`, `transfer`, `reserve` |
| `recipientId` | строка | `transfer` |
| `currency` | строка | `credit`, `debit`, `transfer`, `reserve` |
| `amountMinor` | строка цифр | `credit`, `debit`, `transfer`, `reserve` |
| `holdId` | строка | `reserve`, `confirm`, `cancel` |

Все ID содержат от 1 до 512 символов `A-Z a-z 0-9 _ -`. Подходят UUID, строковые числа вроде `"12345"` и ключи вроде `"order-9"`. JSON-число `12345` для ID недопустимо. Размер сообщения ограничен 16 384 байтами, включая пробелы. Повторяющиеся, лишние и отсутствующие поля приводят к `invalid_message` в `failed` без повторов.

Валюта — три заглавные латинские буквы. Сумма передаётся строкой без ведущих нулей от `1` до `9223372036854775807`. Внешний сервис переводит сумму в минимальные единицы валюты. Например, 100,50 EUR передаются как `"10050"`.

## Команды

#### Зачисление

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

#### Списание

```json
{
  "version": 1,
  "operationId": "1002",
  "type": "debit",
  "userId": "12345",
  "currency": "EUR",
  "amountMinor": "50"
}
```

#### Перевод

```json
{
  "version": 1,
  "operationId": "1003",
  "type": "transfer",
  "userId": "12345",
  "currency": "EUR",
  "amountMinor": "3025",
  "recipientId": "67890"
}
```

#### Резервирование

```json
{
  "version": 1,
  "operationId": "1004",
  "type": "reserve",
  "userId": "12345",
  "currency": "EUR",
  "amountMinor": "3000",
  "holdId": "order-9"
}
```

#### Подтверждение резерва

```json
{
  "version": 1,
  "operationId": "1005",
  "type": "confirm",
  "holdId": "order-9"
}
```

#### Отмена резерва

```json
{
  "version": 1,
  "operationId": "1006",
  "type": "cancel",
  "holdId": "order-9"
}
```

Счёт открывается при первом зачислении или входящем переводе. У пользователя один счёт на валюту. Переводы выполняются в одной валюте. Конвертация, овердрафт и перевод себе запрещены. Резерв уменьшает доступный остаток. Выберите одно завершение резерва. `confirm` списывает сумму, `cancel` освобождает её.

## События

Издатель отправляет события в fanout-обменник `balance.events`. Подписка `balance.audit` создаётся при запуске. Успешный перевод выглядит так.

```json
{"eventId":"1003","type":"balance.applied","operationType":"transfer","result":"applied","errorCode":null,"version":1,"operationId":"1003","userId":"12345","recipientId":"67890","currency":"EUR","amountMinor":"3025"}
```

При недостатке средств поступает событие отказа.

```json
{"eventId":"1007","type":"balance.rejected","operationType":"debit","result":"rejected","errorCode":"insufficient_funds","version":1,"operationId":"1007","userId":"12345","currency":"EUR","amountMinor":"999999"}
```

При успехе `errorCode` равен `null`, при отказе содержит код причины. Подписчик отслеживает повторные доставки по `eventId`, который совпадает с `operationId`.

## Коды ошибок

При бизнес-отказе сервис публикует событие `balance.rejected` с кодом в поле `errorCode`.

| Код | Причина |
|---|---|
| `insufficient_funds` | Недостаточно доступных средств для списания, перевода или резерва |
| `balance_overflow` | Зачисление или перевод превысит максимальный баланс |
| `self_transfer` | Отправитель и получатель совпадают |
| `hold_exists` | Резерв с таким `holdId` уже существует |
| `hold_not_found` | Резерв не найден после повторов |
| `hold_closed` | Резерв уже списан или освобождён |

В выводе `make failed` код `operation_conflict` означает, что под прежним `operationId` пришли другие данные. Для `invalid_message` смотрите столбец `reason` и имя поля в `field`, если оно известно.

| Причина | Описание |
|---|---|
| `invalid_json` | Ошибка разбора JSON |
| `invalid_structure` | Ожидается непустой объект с плоской структурой |
| `missing_field` | Отсутствует обязательное поле |
| `unexpected_field` | Поле не предусмотрено для этой команды |
| `duplicate_field` | Имя поля повторяется |
| `invalid_field_type` | Неверный тип значения |
| `invalid_field_value` | Недопустимое значение, например нулевая сумма |
| `identifier_too_long` | ID длиннее 512 символов |
| `message_too_large` | Сообщение больше 16 384 байт |

## Повторы и ошибки

Если `confirm` или `cancel` пришли раньше резерва, воркер повторяет обработку через 250, 500 и 1000 мс. Если резерв так и не появился, сервис публикует `balance.rejected` с кодом `hold_not_found`.

Невалидные сообщения сразу попадают в `messaging.failed` без бизнес-события. При временной технической ошибке команда попадает туда после трёх неудачных повторов.

**Ручной повтор может изменить баланс.** Сначала устраните причину сбоя. Найдите ID записи через `make failed` и выполните `make retry id=15`, заменив `15` на свой ID. Без ID `make retry` возвращает в очередь все пригодные команды. Исправленный JSON отправляйте через брокер как новую команду.
