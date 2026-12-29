# Balances

Микросервис хранит баланс каждого пользователя по валютам. Внешние системы отправляют команды и получают события только через RabbitMQ.

[Возможности и стек](#возможности-и-стек) · [Быстрая проверка](#быстрая-проверка) · [Тестирование](#тестирование) · [Архитектура](#архитектура)<br>
[Протокол взаимодействия](#протокол-взаимодействия) · [Ручная проверка сценариев](#ручная-проверка-сценариев) · [Мониторинг и диагностика](#мониторинг-и-диагностика) · [Окружения и управление проектом](#окружения-и-управление-проектом)

## Возможности и стек

- Зачисление, списание и перевод между пользователями в одной валюте.
- Резервирование средств с последующим списанием или разблокировкой.
- Параллельная обработка команд с защитой от двойного списания.
- Публикация результатов через Transactional Outbox и автоматические повторы при сбоях.

**Стек** — PHP 8.4, Symfony 7.4 (Messenger, Serializer, Validator, Console, Translation), Doctrine ORM/DBAL и Migrations, PostgreSQL 17, RabbitMQ 4, php-amqplib, Monolog.

## Быстрая проверка

Запустите Docker. Нужны Docker Compose 2.30+, Make и свободные порты `5433`, `5673`, `15672`. Если порты заняты, задайте другие значения через переменные окружения `POSTGRES_PORT`, `RABBITMQ_PORT` и `RABBITMQ_MANAGEMENT_PORT` соответственно. PHP и Composer работают в контейнерах. Из корня проекта выполните одну команду.

```sh
make demo
```

Команда поднимает окружение `demo` и проверяет обработку команд и публикацию результатов. По умолчанию работают три воркера и три издателя.

Демо отправляет три серии операций с разными суммами в EUR, USD и GBP. В очередь поступают 48 уникальных команд и шесть повторов. Ожидаемый результат — 42 успешные операции и шесть отказов по бизнес-правилам. Демо сверяет балансы, резервы, статусы и движения в PostgreSQL, а через временную подписку RabbitMQ проверяет 48 событий. Сообщения в `balance.audit` остаются доступны для просмотра.

В конце отчёта вы увидите `28/28 checks passed` и распределение работы по контейнерам. Команда `balances:demo` считает команды и события по идентификатору прогона в JSON-логах `demo`. В отчёте указан hostname каждого контейнера. Нагрузка между процессами распределяется по-разному. Если в логах не хватает записей, отчёт показывает `Incomplete activity data`. Количество проверенных событий определяется по сообщениям RabbitMQ.

```text
Activity by container
  worker     16eee2fb3891   23 commands
  worker     4c1679cebdd0   17 commands
  worker     5d1a4220ceba   14 commands
  publisher  26790f0537de   16 result events
  publisher  c5266f218fd8   16 result events
  publisher  ff3d25781c1d   16 result events
```

При расхождении или истечении 20 секунд ожидания событий команда выводит `[FAIL]` и завершается с ненулевым кодом. Для [диагностики](#мониторинг-и-диагностика) выполните `make status` и `make logs`. По идентификатору `demo-…` из начала отчёта можно найти операции этого прогона.

Остановить стенд можно через `make down`.

## Тестирование

```sh
make test
```

Команда собирает тестовый образ и запускает модульные и интеграционные тесты PHPUnit, включая [конкурентные операции](tests/Integration/ConcurrentBalanceTest.php) и [восстановление после сбоев](tests/Integration/FailedMessageRetryTest.php). PostgreSQL и RabbitMQ запускаются автоматически.

Тесты можно запускать при работающем `dev` или `demo`. Выполняйте полные прогоны по одному, так как они очищают общую тестовую базу и тестовые очереди.

Для полной проверки выполните `make check`. После тестов команда проверяет конфигурацию Composer, запускает PHPStan и PHP CS Fixer, проверяет контейнер Symfony и соответствие схемы PostgreSQL маппингу Doctrine. Эту же команду выполняет [GitHub Actions](.github/workflows/ci.yml) при push и создании или обновлении pull request.

| Проверка | Результат последнего запуска |
|---|---|
| Модульные тесты | 188 пройдено |
| Интеграционные тесты | 32 пройдено |
| Покрытие строк модульными тестами | 100% (1038 из 1038) |
| PHPStan, уровень 9 | Без ошибок |
| PHP CS Fixer, PSR-2 | Без замечаний |

<details>
<summary>Отдельные команды для модульных тестов, покрытия, PHPStan и PHP CS Fixer</summary>

Отдельные проверки в тестовом образе можно выполнять без PostgreSQL и RabbitMQ.

```sh
docker compose run --rm --build --no-deps test composer test:unit
docker compose run --rm --build --no-deps test composer test:coverage
docker compose run --rm --build --no-deps test composer analyse
docker compose run --rm --build --no-deps test composer style
```

Для сохранения HTML-отчёта на хосте в `dev` выполните `docker compose exec -T worker composer test:coverage`. Откройте `var/coverage/index.html`.

</details>

## Нагрузочное тестирование

```bash
make load-test
```

Команда создаёт отдельный Compose-проект с собственными сетью, томами, PostgreSQL и RabbitMQ без проброса портов. Временный образ содержит тестовый код. После сверки и очистки ресурсов выводится PASS. Ошибка проверки или очистки даёт ненулевой код возврата. Нужны Docker Compose с поддержкой `!reset` и `!override`, Bash и OpenSSL.

| scenario | Нагрузка |
|---|---|
| mixed | Блоки из 10 операций с одной копией, резервированием и закрытием резервов |
| throughput | Зачисления на распределённые счета |
| hot-account | Списания с одного счёта, ожидаемые отказы и повтор после пополнения |
| transfers | Встречные переводы между двумя счетами |
| duplicates | Десять отправок каждого списания |
| retry | Подтверждение отсутствующих резервов, три повтора по логам воркеров |

Параметры передаются через Make, например `make load-test scenario=throughput count=10000 rate=200`. По умолчанию используется `mixed`, 10 000 уникальных операций и массовая отправка без пауз (`rate=0`). Для `retry` по умолчанию 100 операций. Допустимы 1–100 000 операций, для `mixed` кратно 10, для `transfers` и `hot-account` от двух, для `retry` до 1000. С копиями допускается до 100 000 отправок. Подготовка и контрольные команды учитываются отдельно. `rate` ограничивает физические отправки в секунду (1–10 000). Число реплик задают `WORKER_REPLICAS` и `PUBLISHER_REPLICAS`, по три по умолчанию.

Пример на Docker Desktop (10 CPU, 16 ГиБ, 3 воркера и 3 издателя, `mixed`, без ограничения скорости). После 1000 подготовительных зачислений получены 11 000 ACK, 10 000 уникальных событий, 10 000 движений с учётом подготовки и 2000 закрытых резервов. Остаток 13 000, резерв 0.

```text
sent=11000 ACK=11000 copies=1000 operations=10000 events=10000 redeliveries=0 success=10000 errors=[]
seconds=21.304 ops/s=469.39 sends/s=23534.66 target_gap=0.00 tail=20.837 drain=21.455
p50=6623.658 p95=16203.774 p99=17123.393 max=17342.513 ms
```

Задержка измеряется от первой отправки до первого корректного результата, включая ожидание в очереди. В этом примере 95% операций завершились за 16,21 с или быстрее, 99% за 17,13 с или быстрее. Скорость операций рассчитывается по суммарному времени измеряемых фаз. Максимумы глубины очередей и возраста Outbox приблизительны.

### Где менять нагрузочный тест

- [Options.php](tests/Load/Options.php) проверяет параметры и лимит отправок.
- [Scenario.php](tests/Load/Scenario.php) задаёт порядок фаз, команды и ожидаемые остатки. Каждый `yield` означает одну отправку. В [Phase.php](tests/Load/Phase.php) отмечены фазы, которые входят в замер.
- [Coordinator.php](tests/Load/Coordinator.php) подписывается на события и запускает [Sender.php](tests/Load/Sender.php) в отдельном процессе. [Metrics.php](tests/Load/Metrics.php) сопоставляет время отправки и получения по `operationId`.
- [EventValidator.php](tests/Load/EventValidator.php) сверяет событие с командой. [Ledger.php](tests/Load/Ledger.php) проверяет операции, резервы, движения и остатки в PostgreSQL.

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
| Подписчики | [RabbitMqTopology](src/Gateway/Infrastructure/RabbitMq/RabbitMqTopology.php#L48) связывает `balance.audit` с обменником. [EventsCommand](src/Entrypoint/Command/EventsCommand.php#L28) показывает сообщения и возвращает их в очередь. [DemoEventProbe](src/Gateway/Infrastructure/RabbitMq/DemoEventProbe.php#L60) проверяет события через отдельную временную очередь. |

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

## Ручная проверка сценариев

После `make demo` примеры можно запускать сразу в `demo`. Для работы в `dev` выполните `make up`.

Команда `make examples` отправляет все [примеры](examples/scenarios.json) и печатает JSON. Для зависимых команд она ждёт результата предыдущей операции. Например, списание уходит в очередь после подтверждения зачисления. Чтобы проверить один сценарий, укажите его имя и дождитесь обработки последней команды.

```sh
make examples scenario=credit
make balances
make operations
make events
```

Для `credit` найдите счёт по `userId` и операцию по `operationId`. Ожидайте баланс `10050` (100,50 EUR), статус `succeeded` и событие `balance.applied`. Если в `balance.audit` уже много сообщений, новое событие может не попасть в первые 20.

В `make demo` и `make examples` каждый сценарий получает собственные ID на каждом запуске. Связанные сообщения внутри сценария используют общие ID. Суммы указаны в минимальных единицах валюты.

| Команда | Ожидаемый результат |
|---|---|
| `make examples scenario=credit` | На новом счёте доступно 10050, резерв равен нулю |
| `make examples scenario=debit` | После списания 50 из 100 остаётся 50 |
| `make examples scenario=transfer` | У отправителя остаётся 70, получатель получает 30 |
| `make examples scenario=reserve` | Из 100 зарезервировано 30, доступно 70 |
| `make examples scenario=confirm` | Резерв списан, остаток 70 |
| `make examples scenario=cancel` | Резерв снят, снова доступно 100 |
| `make examples scenario=duplicate` | Две доставки дают одно зачисление 25 и одно событие |
| `make examples scenario=business` | Два отказа с кодами `insufficient_funds` и `self_transfer` |
| `make examples scenario=retry` | Подтверждение приходит раньше резерва. После повтора остаток 70 |
| `make examples scenario=exhausted` | Три повтора, затем отказ `hold_not_found` |
| `make examples scenario=validation` | Семь новых записей в `failed` без повторов |
| `make examples scenario=boundary` | Два зачисления и две записи в `failed` из-за превышения лимитов |
| `make examples scenario=conflict` | Одно зачисление, затем `operation_conflict` в `failed` |

## Мониторинг и диагностика

- `make status` показывает состояние сервисов и очередей. `failed` — число сообщений в очереди ошибок, `rejected` — число операций, отклонённых по бизнес-правилам.
- `make balances` показывает общий, зарезервированный и доступный баланс.
- `make operations` показывает 20 последних операций по убыванию внутреннего `id`. Время регистрации хранится в `created_at`, а внешний `operation_id` защищает от повторного выполнения. При параллельной обработке порядок выдачи ID может отличаться от порядка фиксации транзакций.
- `make failed` показывает до 20 последних записей. `make events` читает до 20 событий и возвращает их в `balance.audit`.
- `make logs` показывает логи воркеров и издателей в реальном времени. Для просмотра ошибок используйте `make logs-errors`.
- В `dev` и `demo` Monolog пишет в `stderr` и в файлы на хосте в `var/log/`. В `test` он пишет только в `stderr`.
- В `test` Docker передаёт логи PHP-контейнеров драйверу `local` в режиме `non-blocking`. Если буфер контейнера (`4m`) заполнится, Docker отбросит новые записи, чтобы процесс мог продолжить работу.
- [RabbitMQ Management](http://localhost:15672) — локальный логин `balances`, пароль `balances_dev`. Выберите vhost `/` для `dev` или `/balances_demo` для `demo` и откройте **Queues**.

Данные сохраняются между запусками. Сравните `make status` до и после `make examples`. Один полный прогон без других отправителей и ручных повторов добавляет 10 сообщений в `failed` и 3 отказа в `rejected`.

**Лимит очереди событий.** В `balance.audit` могут ждать выдачи до 100 000 сообщений без срока годности. Лимит задаёт `BALANCE_AUDIT_MAX_LENGTH` в `.env`. После изменения выполните `make up` для разработки или `make demo` для демонстрации. При запуске RabbitMQ импортирует vhost, права и политику для `balance.audit` из `definitions.json`. Compose формирует этот файл из раздела `configs` в [compose.yaml](compose.yaml).

При переполнении `reject-publish` сохраняет старые сообщения и отклоняет новые. Издатель повторяет отправку из `messaging.outbox` в PostgreSQL с интервалом до минуты. Место освобождается, когда потребитель подтверждает обработку. `make events` возвращает сообщения в очередь. Без потребителя Outbox будет расти. Другие подписчики могут [получить повтор](tests/Integration/OutboxDeliveryTest.php#L63) с тем же `eventId`.

## Окружения и управление проектом

| Команда | Окружение | База PostgreSQL | Vhost RabbitMQ | Процессы по умолчанию |
|---|---|---|---|---|
| `make up` | `dev` | `balances` | `/` | 3 воркера и 3 издателя |
| `make demo` | `demo` | `balances_demo` | `/balances_demo` | 3 воркера и 3 издателя |
| `make test` | `test` | `balances_test` | `/balances_test` | Процессы запускает PHPUnit |

`make up` и `make demo` переключают один Compose-проект между двумя окружениями. У каждого своя база и свой vhost. `make dev-up` — псевдоним `make up`.

В `dev` и `demo` контейнеры используют код и `vendor/` с хоста. После правок кода перезапустите воркеры и издателей через `make restart`. Если изменились зависимости или конфигурация Symfony, повторите команду запуска окружения. Для тестов Compose собирает отдельный образ с кодом проекта и тестовыми зависимостями.

`make down` останавливает сервисы с сохранением данных. Список доступных команд показывает `make help`.

### Переменные окружения

В [`.env.dev`](.env.dev), [`.env.test`](.env.test) и [`.env.demo`](.env.demo) заданы одни и те же пять переменных приложения.

| Переменная | Назначение |
|---|---|
| `APP_ENV` | Локальный режим Symfony — `dev`, `test` или `demo` |
| `APP_DEBUG` | Отладка Symfony, по умолчанию выключена |
| `APP_SECRET` | Секрет приложения |
| `DATABASE_URL` | Адрес PostgreSQL с именем базы |
| `AMQP_URL` | Адрес RabbitMQ с именем vhost |

Корневой [`.env`](.env) задаёт настройки локальных PostgreSQL и RabbitMQ. Compose подставляет их в адреса подключений. Значения `APP_SECRET` в файлах локального стенда предназначены только для разработки и проверки. В образы файлы `.env*` не попадают.

Для `dev` и `demo` число воркеров и издателей задают `WORKER_REPLICAS` и `PUBLISHER_REPLICAS`. Для постоянной настройки добавьте их в `.env` и повторите команду запуска. Для одного запуска задайте значения в терминале.

```bash
WORKER_REPLICAS=5 PUBLISHER_REPLICAS=2 make demo
```

### Развёртывание через Helm с внешними PostgreSQL и RabbitMQ

Для воркера и издателя соберите один PHP-образ. Сборка не требует запущенных PostgreSQL и RabbitMQ.

```bash
docker build --target prod -t balances-php:prod .
```

1. Подготовьте базу PostgreSQL и vhost RabbitMQ. Для очереди `balance.audit` задайте политику с шаблоном `^balance[.]audit$`, `max-length=100000` и `overflow=reject-publish`.
2. Передайте всем процессам и заданию инициализации `APP_ENV=prod` и `APP_DEBUG=0` через ConfigMap, а `APP_SECRET`, `DATABASE_URL` и `AMQP_URL` через Secret. Укажите уникальный секрет и закодируйте спецсимволы в логинах, паролях и имени vhost по правилам URL.
3. В отдельном Job последовательно выполните `php bin/console doctrine:migrations:migrate -n` и `php bin/console balances:setup`.
4. После успешного завершения Job запустите два Deployment. Воркер выполняет `php bin/console messenger:consume commands`, издатель — `php bin/console messenger:consume outbox`.

Для `amqps://` PHP проверяет сертификат и имя сервера. Если RabbitMQ использует внутренний центр сертификации, смонтируйте его сертификат и задайте путь к нему в `SSL_CERT_FILE`.
