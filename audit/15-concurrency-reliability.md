# Reliability / concurrency / DoS audit VPN Cabinet

Дата проверки: 2026-08-26  
Проверенная версия: `0.3.42` (`VERSION:1`)  
Путь пакета: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`  
Метод: статический анализ кода, маршрутов и SQLite-схемы; локальная проверка применения схемы  
Production-код не изменялся. Внешние серверы и API не проверялись.

## 1. Границы и правила интерпретации

README не использовался как доказательство реализации. Факты ниже подтверждены исходным кодом, маршрутами и таблицами БД. Предыдущие отчёты из `audit/` не использовались как входные данные.

Классификация:

- **Подтверждённая проблема** — опасное поведение непосредственно следует из достижимого пути кода и структуры БД. Там, где для эксплуатации нужны две сессии или задержка внешнего API, это явно указано в условиях.
- **Потенциальный риск** — в коде есть необходимая предпосылка, но результат зависит от неизвестной production-топологии, поведения провайдера или конфигурации.
- **Hardening** — дополнительная защита, отсутствие которой само по себе не доказывает уязвимость.
- **Отсутствие информации** — вывод нельзя подтвердить без production-конфигурации или локального runtime-теста.

`Severity` — оценка влияния на этот проект, не CVSS. Категории OWASP указаны по OWASP Top 10 2021 и, для ресурсных DoS, OWASP API Security Top 10 2023.

### Ограничения проверки

- PHP runtime отсутствует: локальная команда завершилась сообщением `zsh:1: command not found: php`. Поэтому PHP-тесты, два параллельных HTTP-запроса и fake-provider сценарии фактически не запускались.
- `sqlite3 3.51.0` доступен. Схема `database/schema.sqlite.sql` была применена только к новой временной БД `/private/tmp/vpn-cabinet-audit-15.sqlite`; `PRAGMA integrity_check` вернул `ok`.
- На отдельной `/private/tmp/vpn-cabinet-audit-lock.sqlite` первый writer удерживал `BEGIN IMMEDIATE` 7 секунд, второй использовал `busy_timeout=5000` и через 5 секунд завершился `database is locked (5)`; в таблице осталась только строка первого writer. Это подтверждает SQLite-механику ожидания/отказа, но не заменяет PHP/PDO concurrency test.
- Не проверялись реальные Telegram, Crypto Pay, YooKassa, 3X-UI и subscription-серверы.
- Неизвестны production-параметры PHP-FPM, Nginx, диска, памяти и способ запуска cron.

## 2. Краткий итог

Подтверждено 12 проблем: **4 High, 7 Medium, 1 Low; Critical не обнаружены**.

| ID | Severity | Кратко |
|---|---|---|
| REL-01 | High | Импорт не захватывается атомарно и держит глобальную SQLite write-lock на большой N+1-операции |
| PAY-01 | High | Два оплаченных продления/апгрейда устройств могут дать только одно увеличение |
| VPN-01 | High | Provisioning не имеет lease/claim; параллельные исполнители меняют один 3X-UI-доступ |
| UPD-01 | High | Updater не имеет эксклюзивного lock и не откатывает миграции вместе с файлами |
| BCAST-01 | Medium | Два worker-а могут отправить одну delivery дважды |
| TICKET-01 | Medium | Close/reply не атомарны: закрытый тикет может вновь открыться, уведомления дублируются |
| DOS-01 | Medium | Тикеты растут без квот, а история читается и кодируется без лимита |
| DOS-02 | Medium | Внешние HTTP-ответы целиком буферизуются без ограничения размера |
| CRON-01 | Medium | Один последовательный cron без бюджета времени допускает starvation последующих задач |
| ADMIN-01 | Medium | Одновременные админские правки теряют изменения и рассинхронизируют БД с 3X-UI |
| BACKUP-01 | Medium | Два бэкапа в одну секунду используют одинаковое имя файла |
| DOS-03 | Low | Публичный Crypto Pay webhook позволяет неограниченно наращивать неротируемый log |

Наиболее опасная общая комбинация: SQLite разрешает только одного writer-а, `busy_timeout` равен 5 секундам, а импорт выполняет десятки тысяч операций в одной `BEGIN IMMEDIATE`-транзакции. Это не классический циклический deadlock: второй writer ждёт до 5 секунд и затем получает `SQLITE_BUSY`; общего retry-механизма нет.

## 3. Подтверждённые защитные механизмы

| Контроль | Доказательство | Вывод |
|---|---|---|
| SQLite WAL и ожидание lock | `src/Core/Database.php:21-39`, `connection()` выполняет `PRAGMA journal_mode = WAL` и `PRAGMA busy_timeout = 5000` | Чтения обычно не блокируют writer; конкурентный writer ждёт не более 5 секунд |
| Явные write-транзакции | `src/Core/Database.php:61-89`, `transaction()` начинает `BEGIN IMMEDIATE`; `forUpdate()` для SQLite удаляет `FOR UPDATE` в `:96-99` | Внутри одной короткой транзакции read-modify-write сериализован; retry после `SQLITE_BUSY` отсутствует |
| Один cron на одном host | `bin/cron.php:22-47`; `src/Http/CronController.php:31-55` используют один `storage/cron.lock` и `flock(... LOCK_EX | LOCK_NB)` | CLI и HTTP cron взаимно исключены на одном локальном filesystem |
| Атомарный claim обычного job | `src/Queue/JobWorker.php:54-67`, `claim()` выбирает и переводит один `jobs` row в `processing` внутри `Database::transaction()` | Два worker-а обычно не получают один pending job одновременно |
| Дедупликация job и webhook event | `database/schema.sqlite.sql:561-584`: `jobs.dedupe_key UNIQUE`, `UNIQUE(provider,event_key)` для `webhook_events`; claim webhook — `src/Payment/PaymentService.php:418-440` | Один и тот же dedupe/event key не создаётся дважды |
| Регистрация устройств сериализована | `src/Vpn/SubscriptionService.php:453-503`; `UNIQUE(subscription_id,fingerprint_hash)` в `database/schema.sqlite.sql:420-430` | Два запроса на последнее место не превышают лимит устройств |
| Базовые лимиты пользовательского текста | Broadcast message до 3500 символов: `src/Domain/BroadcastService.php:42-78`; ticket message до 3500: `src/Domain/TicketService.php:24-33,80-95,125-142` | Один текст ограничен, но число записей и общий размер истории не ограничены |
| Привилегии опасных UI | Update owner-only и CSRF: `src/Http/AdminController.php:1753-1768`; backup/import owner-only и CSRF: `:1771-1966` | Эти операции не доступны обычному пользователю, но ошибки конкурентности остаются опасны для целостности |

## 4. Подтверждённые проблемы

### REL-01 — Неатомарный claim и длинная глобальная write-транзакция импорта

- **Severity:** High
- **CWE:** CWE-362 (Concurrent Execution using Shared Resource with Improper Synchronization), CWE-400 (Uncontrolled Resource Consumption)
- **OWASP:** A04:2021 Insecure Design; API4:2023 Unrestricted Resource Consumption
- **Затронутые файлы:** `src/Import/LegacyImportService.php:20-22,80-112,121-127,152-155,188-412,638-697,759-804,852-863`; `src/Core/Database.php:35-38,61-89`; `src/Http/AdminController.php:1906-1966`; `public/index.php:245-247`; `database/schema.sqlite.sql:866-883` (`legacy_imports`, `legacy_import_users`)
- **Маршрут/UI:** `POST /admin/backups/imports/{id}`; экран `views/admin/backups.php`.
- **Условия эксплуатации:** владелец дважды отправляет импорт одного `id` (двойной клик, повтор браузера, два оператора с owner-сессией), либо во время большого импорта любой другой запрос пытается писать в SQLite.
- **Последствия:** два вызова читают допустимый статус до его изменения; второй может повторить импорт либо через 5 секунд упасть с `SQLITE_BUSY`. Его `catch` без условного перехода способен записать `failed` поверх результата первого выполнения. Один импорт загружает до 50 000 пользователей, делает N+1 SELECT/INSERT/UPDATE и дополнительный проход начислений внутри одной `BEGIN IMMEDIATE`, поэтому блокирует все остальные записи: платежи, тикеты, jobs, устройства и админские изменения.
- **Доказательство из кода:** статус проверяется в `import()` до claim (`:121-127`), затем отдельно выставляется `importing` (`:188-189`). Только после этого начинается единая `Database::transaction()` (`:192-385`). `sourceUsers` читаются через `fetchAll()` (`:152-155`), а циклы пользователей и рефералов выполняют запросы для каждой строки (`:207-376`). Обработка ошибки без compare-and-set выставляет `failed` (`:409-412`). SQLite ждёт writer только 5000 мс (`Database.php:38`).
- **Безопасная проверка:** на новой локальной БД и фиктивной source-БД создать импорт с несколькими тысячами строк, синхронно запустить два вызова `import($id, ...)`, параллельно выполнить короткий `INSERT` в `tickets`; не обращаться к внешним provider-ам и отключить provisioning. Зафиксировать один из исходов: `SQLITE_BUSY`, повторный проход или ошибочный итоговый status.
- **Исправление:** короткой транзакцией выполнить `UPDATE legacy_imports SET status='importing', ... WHERE id=? AND status IN (...)`; продолжать только при `rowCount()=1`. Импорт сделать resumable и пакетным: cursor/checkpoint, небольшая транзакция на batch, уникальные natural keys и идемпотентный upsert. Ограничить и пагинировать partner accruals; не использовать `fetchAll()` для всей source-БД. Ошибку записывать условно только владельцем lease/attempt.
- **Regression test:** два параллельных запуска одного `id`: ровно один получает claim, второй получает `already_running`; короткий writer завершается до своего deadline; повтор после сбоя продолжает с checkpoint без повторного баланса, подписки и provisioning.

### PAY-01 — Потеря оплаченного продления или апгрейда устройств

- **Severity:** High
- **CWE:** CWE-362
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Payment/SubscriptionRenewalService.php:25-111,198-253`; `src/Payment/DeviceUpgradeService.php:30-60,97-118`; `database/schema.sqlite.sql:731-750,788-811` (`device_upgrade_orders`, `subscription_renewal_orders`)
- **Маршрут/UI:** `POST /cabinet/subscriptions/{subscriptionId}/renew/{provider}` и `POST /cabinet/subscriptions/{subscriptionId}/devices/{provider}` (`public/index.php:128-132`); кабинет пользователя.
- **Условия эксплуатации:** пользователь создаёт два платных заказа до изменения подписки, оба оплачиваются, затем два completion-потока выполняются одновременно или почти одновременно.
- **Последствия:** за два платежа пользователь может получить один период продления либо один пакет устройств; спорные платежи и ручное восстановление.
- **Доказательство из кода:** при апгрейде абсолютный `target_limit` вычисляется из текущего `device_limit` до оплаты (`DeviceUpgradeService.php:30-40`) и сохраняется в каждом новом заказе (`:57-60`). Два заказа получают одинаковую цель, а completion дважды устанавливает её (`:97-118`). У renewal нет уникальности «один открытый заказ на подписку»; completion допускает `pending` и `processing`, читает текущий expiry и записывает абсолютный `target_expires_at` (`SubscriptionRenewalService.php:198-234`), затем меняет подписку вне транзакции (`:240-252`). Два исполнителя могут прочитать одну исходную дату и сохранить одну цель.
- **Безопасная проверка:** локальный тест с fake gateway/3X-UI: создать два разных paid order для одной подписки, поставить barrier после чтения исходного limit/expiry, затем одновременно продолжить оба completion. Проверить, что сумма оплаченных дельт не совпала с итоговой дельтой.
- **Исправление:** применять именно дельту в одной транзакции над подпиской (`device_limit = device_limit + quantity`, `expires_at = max(expires_at, now) + duration`) и записывать рассчитанный результат в order после блокировки subscription row. Completion должен атомарно claim-ить только `pending`, иметь owner token и идемпотентный finalize. Альтернатива — один открытый order на тип операции и явное объединение покупок.
- **Regression test:** два paid order с barrier дают сумму обеих дельт; повтор completion каждого order не меняет результат; порядок завершения не влияет на итог.

### VPN-01 — Provisioning одного доступа выполняется несколькими исполнителями

- **Severity:** High
- **CWE:** CWE-362
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Vpn/ProvisioningService.php:31-84,204-243,300-398,529-566`; `src/Vpn/ThreeXUiClient.php:27-94,741-772`; `src/Payment/PaymentService.php:388-415`; `database/schema.sqlite.sql:345-366,399-418` (`subscriptions`, `vpn_accesses`)
- **Маршрут/API/UI:** payment webhooks `POST /webhooks/cryptopay`, `POST /webhooks/yookassa`; job `provision_order`; админский `POST /admin/subscriptions/{id}/retry`; 3X-UI API.
- **Условия эксплуатации:** webhook retry, ручной retry или второй worker входит в provisioning до завершения первого; 3X-UI отвечает медленно. Отдельный вариант: две подписки одновременно выбирают один `client_email`.
- **Последствия:** повторный create/update клиента в 3X-UI, взаимное перетирание удалённого состояния, ошибочный локальный status после успешного удалённого действия, двойное уведомление о готовности. Коллизия email может связать разные подписки с одной удалённой сущностью.
- **Доказательство из кода:** создание одной локальной subscription защищено транзакцией и `source_order_id UNIQUE` (`ProvisioningService.php:37-44`), но после неё status меняется на `provisioning`, а внешняя работа выполняется без lease (`:55-72`). `provisionTarget()` читает/создаёт access (`:215-243`), затем вызывает 3X-UI (`:300-308`) и только после ответа сохраняет remote fields/status (`:355-393`). Второй процесс может увидеть тот же `pending` access и выполнить тот же вызов. `uniqueClientEmail()` проверяет уникальность SELECT-ом (`:529-537`), тогда как схема имеет только неуникальный `idx_access_client_email` и `UNIQUE(subscription_id,node_id)` (`schema:399-418`). 3X-UI операции адресуют клиента по email (`ThreeXUiClient.php:27-65`). `PaymentService::markPaid()` вызывает provisioning даже когда переход order в paid не произошёл (`:388-415`).
- **Безопасная проверка:** локальный fake 3X-UI с barrier и счётчиком: одновременно запустить два `provisionOrder(orderId)` или `provisionTarget` для одной записи; убедиться, что fake получил два вызова и итоговый status зависит от порядка ответов. Второй тест одновременно резервирует одинаковый preferred email для двух subscriptions.
- **Исправление:** атомарный lease для subscription/access (`pending|error -> provisioning`, `lease_token`, `lease_until`, `attempt`); внешнюю операцию и finalize выполнять только владельцу lease. Добавить уникальный нормализованный ключ `(node_id, client_email)` и резервировать его внутри БД до API-вызова. Не вызывать provisioning, если `markPaid` не изменил status, кроме отдельного идемпотентного recovery-flow. В 3X-UI использовать стабильный уникальный client UUID как remote idempotency key.
- **Regression test:** два исполнителя — один внешний вызов, один notify; поздний ответ старого lease не может менять status; две подписки не получают один email; retry после искусственного crash завершает, а не создаёт вторую сущность.

### UPD-01 — Updater не сериализован и не обеспечивает атомарность файлов с БД

- **Severity:** High
- **CWE:** CWE-362, CWE-755 (Improper Handling of Exceptional Conditions)
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Update/UpdateService.php:20-77,81-121,124-212`; `public/index.php:54-58,236-247`; `src/Http/AdminController.php:1753-1768`; `database/schema.sqlite.sql:647-660` (`app_updates`)
- **Маршрут/UI:** `POST /admin/updates`; `views/admin/updates.php`.
- **Условия эксплуатации:** два owner-запроса устанавливают update одновременно; либо миграция падает после частичного выполнения SQL.
- **Последствия:** версии файлов смешиваются, rollback одного запуска перезаписывает файлы другого, миграции выполняются дважды или остаются применёнными при восстановленных старых файлах; приложение может не стартовать.
- **Доказательство из кода:** оба запроса проверяют текущую версию до создания записи (`UpdateService.php:43-77`), но таблица не имеет уникального active-operation constraint. `installArchive()` создаёт maintenance-файл через разовый `file_put_contents(... LOCK_EX)` (`:148`), а не удерживаемый mutex. Файлы заменяются по одному (`:150-162`), затем SQL исполняется отдельно через `PDO::exec` (`:163-171`). `catch` восстанавливает только файлы (`:173-179`); schema rollback отсутствует. Maintenance в front controller блокирует только не-admin запросы (`public/index.php:54-58`), поэтому второй admin update не остановлен.
- **Безопасная проверка:** только на disposable-копии: два update ZIP с разными marker-файлами и fake migration barrier; запустить одновременно и сравнить файлы, `app_updates` и schema. Отдельно заставить второй SQL migration завершиться ошибкой и проверить, что первый SQL остался, хотя файлы восстановлены.
- **Исправление:** эксклюзивный OS-lock с удерживаемым file descriptor плюс атомарный DB claim «одна активная установка». Блокировать также admin mutations. Применять update через staged release directory и атомарное переключение release. Миграции должны быть транзакционными, repeat-safe и иметь явный down/forward recovery; до установки проверять совместимость SQLite DDL с transaction. Никогда не считать file rollback полным rollback БД.
- **Regression test:** два installer-а — второй получает deterministic `update_in_progress`; ошибка миграции оставляет прежние файлы и прежнюю schema; crash на каждом шаге восстанавливается документированной локальной процедурой.

### BCAST-01 — Delivery рассылки читается без атомарного claim

- **Severity:** Medium
- **CWE:** CWE-362
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Domain/BroadcastService.php:80-108,117-198,320-361`; `src/Queue/JobWorker.php:25-51,69-98`; `database/schema.sqlite.sql:601-645` (`broadcasts`, `broadcast_deliveries`, `jobs`)
- **Маршрут/UI:** `POST /admin/broadcasts`; `views/admin/broadcasts.php`; job `broadcast_batch`.
- **Условия эксплуатации:** два worker-а обрабатывают один broadcast, например после stale-job recovery, multi-host запуска или прямого параллельного вызова.
- **Последствия:** пользователь получает одно сообщение дважды; статистика attempts/status становится зависимой от порядка завершения; повторяющаяся рассылка может планироваться неоднозначно.
- **Доказательство из кода:** `processBatch()` выбирает до 100 `pending` deliveries (`BroadcastService.php:140-145`), но не переводит их в `processing` до внешнего send. Отправка происходит в `:148-172`, а `sent` записывается только после успешного API-вызова (`:162-164`). Поэтому оба процесса выбирают один row и оба отправляют. `UNIQUE(broadcast_id,user_id)` (`schema:641`) не предотвращает повторный side effect.
- **Безопасная проверка:** fake Telegram API с barrier после SELECT и перед UPDATE; запустить два `processBatch(broadcastId, 25)` и проверить, что один delivery отправлен дважды.
- **Исправление:** короткой транзакцией claim-ить batch в `processing` с уникальным lease token, затем выбирать только строки этого token. Finalize разрешать владельцу lease; retry после `lease_until` с idempotency/outbox strategy. Для Telegram, где нет общего idempotency key, дубликат после crash между send и finalize полностью исключить нельзя — UI и метрики должны отражать at-least-once semantics.
- **Regression test:** два worker-а делят deliveries без пересечения; stale lease возвращается только после TTL; обычный retry не отправляет строку со статусом `sent`.

### TICKET-01 — Состояние тикета изменяется по устаревшему снимку

- **Severity:** Medium
- **CWE:** CWE-362
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Domain/TicketService.php:80-122,125-237`; `src/Http/WebController.php:615-660`; `src/Http/AdminController.php:649-715`; `database/schema.sqlite.sql:467-500` (`tickets`, `ticket_messages`)
- **Маршрут/UI:** `POST /support/{id}`, `POST /admin/tickets/{id}/reply`, `POST /admin/tickets/{id}/close`; пользовательский support и admin tickets UI.
- **Условия эксплуатации:** пользователь отвечает одновременно с закрытием оператором; либо два оператора одновременно закрывают/отвечают.
- **Последствия:** reply после close меняет status обратно на `waiting_support`/`waiting_user`; создаются две system-message о закрытии и два Telegram-уведомления; аудит переписки перестаёт соответствовать фактическому порядку действий.
- **Доказательство из кода:** user/operator reply сначала читает status (`TicketService.php:80-95,125-142`), затем отдельным INSERT создаёт message и отдельным UPDATE меняет ticket, без одной транзакции или условного status (`:96-122,143-197`). `close()` так же читает status, затем отдельно UPDATE и INSERT (`:200-237`). Внешние уведомления выполняются синхронно после этих действий.
- **Безопасная проверка:** на локальной БД поставить barrier после чтения status: поток A — `close`, поток B — `userReply`; завершить A, затем B и проверить финальный status и message order. Повторить двумя close.
- **Исправление:** одна короткая транзакция на проверку status, INSERT message и conditional UPDATE с `version`/optimistic lock. Определить state machine: reply к `closed` либо запрещён, либо является явной операцией reopen. Уведомления вынести в transactional outbox с event key.
- **Regression test:** close+reply имеет один документированный исход; два close создают одну system-message/notification; конфликт version возвращает 409 и не меняет данные.

### DOS-01 — Неограниченный рост и выдача истории тикетов

- **Severity:** Medium
- **CWE:** CWE-400
- **OWASP:** API4:2023 Unrestricted Resource Consumption
- **Затронутые файлы:** `src/Domain/TicketService.php:24-33,80-104,254-265`; `src/Http/WebController.php:590-675`; `src/Http/AdminController.php:636-706`; `src/Core/Web.php:93-98`; `database/schema.sqlite.sql:467-500`
- **Маршрут/UI:** `POST /support`, `POST /support/{id}`, `GET /support`, `GET /support/{id}`, `GET /support/{id}/messages`, admin equivalents.
- **Условия эксплуатации:** любой авторизованный пользователь многократно создаёт тикеты/сообщения; затем пользователь или оператор открывает большую историю либо polling endpoint.
- **Последствия:** неограниченный рост SQLite и audit/UI нагрузки; `fetchAll()`/JSON целой истории расходует память и создаёт большой HTTP response; каждый reply также может удерживать PHP-FPM worker до Telegram timeout.
- **Доказательство из кода:** отдельное сообщение ограничено 3500 символами, но нет quota/rate/общего лимита (`TicketService.php:24-33,80-104`). `messages()` выполняет `SELECT ... WHERE ticket_id=? AND id>? ORDER BY id` без `LIMIT` (`:254-265`). Пользовательский список в `WebController.php:590-610` также без `LIMIT`; ticket и messages endpoints передают всю выборку (`:628-675`), а `Web::json()` кодирует payload целиком (`Web.php:93-98`). Таблица/индекс есть, retention отсутствует.
- **Безопасная проверка:** локально сгенерировать 10k сообщений допустимого размера, измерить peak memory, время и размер `GET .../messages`; использовать только локальную сессию и не отправлять Telegram.
- **Исправление:** quota на пользователя/тикет/сутки, rate limit и максимальный общий размер; cursor pagination с жёстким `LIMIT`; архивирование/retention; response size budget. Telegram уведомления — через bounded outbox/job, не в request lifecycle.
- **Regression test:** запрос без cursor возвращает не больше заданного page size; превышение quota даёт 429/422; нагрузочный локальный тест сохраняет memory/response/latency ниже бюджета.

### DOS-02 — Внешний HTTP response целиком буферизуется

- **Severity:** Medium
- **CWE:** CWE-400
- **OWASP:** API4:2023 Unrestricted Resource Consumption
- **Затронутые файлы:** `src/Core/HttpClient.php:15-23,35-91`; `src/Telegram/TelegramApi.php:22-41,136-149`; `src/Vpn/ThreeXUiClient.php:677-689,741-772,883-885`; `src/Vpn/SubscriptionService.php:153-221`
- **API:** Telegram Bot API, 3X-UI API, public subscription URL и payment gateways через общий `HttpClient`.
- **Условия эксплуатации:** скомпрометированный/ошибочно настроенный node или provider endpoint возвращает очень большое либо бесконечно медленное до timeout тело; DNS/TLS endpoint находится в доверенной конфигурации проекта.
- **Последствия:** `curl_exec` удерживает весь decompressed response в PHP memory, затем JSON decode создаёт второе представление; несколько одновременных запросов исчерпывают memory/FPM workers. Subscription payload дополнительно может быть скопирован/base64-кодирован и выдан большим HTTP response.
- **Доказательство из кода:** `CURLOPT_RETURNTRANSFER=true`, автоматическое декодирование encoding и `$body = curl_exec($curl)` (`HttpClient.php:43-50,73`); лимит bytes/header отсутствует, далее выполняется полный `json_decode` (`:82-89`). Connect/total timeout есть (`:45-46`), но timeout не ограничивает объём. Telegram document допускает 180 секунд (`TelegramApi.php:136-149`).
- **Безопасная проверка:** локальный fake HTTP server возвращает chunked body больше заданного бюджета и gzip bomb малого коэффициента; вызвать `HttpClient` с малым timeout, замерить peak memory. Никаких внешних адресов.
- **Исправление:** streaming write callback с byte budget до декомпрессии, limit headers и content type; abort при превышении; отдельные малые бюджеты для JSON/config и streaming для файлов. Ограничить JSON depth/items и итоговый subscription response.
- **Regression test:** fake response `limit+1` прерывается с контролируемой ошибкой без роста memory пропорционально body; обычные provider responses проходят.

### CRON-01 — Последовательный cron не имеет wall-clock бюджета

- **Severity:** Medium
- **CWE:** CWE-400
- **OWASP:** API4:2023 Unrestricted Resource Consumption
- **Затронутые файлы:** `bin/cron.php:22-47`; `src/Http/CronController.php:24-55`; `src/Queue/JobWorker.php:25-51`; `src/Domain/SubscriptionReminderService.php:37-40,117-183`; `src/Vpn/ConnectionActivityService.php:25-99`; `src/Vpn/ThreeXUiClient.php:285-317,402-415`
- **Маршрут/cron:** системный `bin/cron.php`; `GET /internal/cron/{secret}`.
- **Условия эксплуатации:** много активных accesses/reminders, медленный Telegram/3X-UI либо зависшая до timeout внешняя операция.
- **Последствия:** один запуск держит `cron.lock` дольше минуты; все следующие минутные запуски сразу выходят как busy. Так как задачи идут строго последовательно, ранняя медленная задача задерживает traffic reset, expiry, backup, token cleanup и payment maintenance; uncaught exception прекращает весь оставшийся цикл.
- **Доказательство из кода:** cron под одним lock последовательно выполняет JobWorker, reminders, expiry, cleanup, Sber, nodes, activity, reset, backup и cleanup (`CronController.php:31-48`; CLI `bin/cron.php:22-40`). `JobWorker` ограничен 30 jobs, но reminder обходит четыре окна до 200 записей каждое (`SubscriptionReminderService.php:37-40,117-145`) и выполняет внешние send. `ConnectionActivityService::syncActive()` выбирает все active accesses без LIMIT (`:25-44`); legacy fallback может сделать отдельный внешний IP-запрос на email (`ThreeXUiClient.php:402-415`). Общего deadline нет. `catch` завершает цикл (`CronController.php:49-51`).
- **Безопасная проверка:** fake Telegram/3X-UI задерживает каждый ответ; локально запустить cron, затем второй через минуту. Проверить, что второй получает busy, а поздние задачи первого ещё не начались. Отдельно бросить exception в ранней fake-задаче и проверить отсутствие поздних вызовов.
- **Исправление:** отдельные очереди/locks по типам работ; общий deadline чуть меньше минуты; pagination/cursor для activity; ограниченная concurrency на node; circuit breaker и per-provider budget; каждая cron-задача изолированно ловит ошибку. Хранить `last_started/finished/error/lag` и алертить starvation.
- **Regression test:** при slow provider cron завершается до deadline, поздние задачи получают fair scheduling; exception одной задачи не отменяет остальные; backlog уменьшается предсказуемо.

### ADMIN-01 — Админские изменения теряются и завершаются во внешней системе не по порядку

- **Severity:** Medium
- **CWE:** CWE-362
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Vpn/SubscriptionAdminService.php:27-71,80-109,112-208,288-325`; `public/index.php:205-212`; `database/schema.sqlite.sql:345-366,399-418`
- **Маршрут/UI:** admin subscription actions: `days`, `expires-at`, `limits`, `rotate`, `delete`, `devices/reset`; карточка пользователя/подписки.
- **Условия эксплуатации:** два оператора одновременно редактируют одну подписку либо admin edit пересекается с paid renewal/provisioning; один 3X-UI-вызов отвечает медленнее другого.
- **Последствия:** lost update в БД; локально остаётся более новое значение, а 3X-UI получает более старое последним; клиент видит лимит/expiry, не совпадающий с кабинетом. Параллельные rotate/delete/change-plan усиливают риск частично удалённого доступа.
- **Доказательство из кода:** `adjustDays()` делает read-calculate-write без version/row lock (`SubscriptionAdminService.php:27-43`). `setExpiration()` и `updateLimits()` сначала безусловно меняют БД, затем синхронно вызывают remote sync (`:46-71`). Два процесса сериализуют короткие UPDATE, но удалённые ответы завершаются независимо; последний remote call не обязан соответствовать последнему DB write. Более сложные change/rotate выполняют remote revoke и локальные шаги раздельно (`:112-208`).
- **Безопасная проверка:** fake 3X-UI задерживает первый вызов. Одновременно выполнить два `adjustDays(+N)` и два разных `updateLimits`; завершить remote ответы в обратном порядке, затем сравнить subscription row и fake remote state.
- **Исправление:** optimistic version/ETag для UI и транзакционный atomic increment для days. Все remote sync — через per-subscription ordered queue с monotonic `desired_version`; worker применяет только актуальную версию, устаревший ответ не может финализировать новую. Для rotate/delete — state machine/lease и compensating recovery.
- **Regression test:** два increment дают сумму; stale form получает 409; reverse-order remote responses оставляют удалённое состояние равным максимальной `desired_version`.

### BACKUP-01 — Коллизия имён параллельных бэкапов

- **Severity:** Medium
- **CWE:** CWE-362
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Backup/BackupService.php:49-139,171-239,282-304,369-390`; `src/Http/AdminController.php:1841-1903`; `public/index.php:238-244`; `database/schema.sqlite.sql:848-864` (`backup_records`)
- **Маршрут/UI:** `POST /admin/backups/full`, `POST /admin/backups/settings/download`, `POST /admin/backups/{id}/send`; scheduled backup; `views/admin/backups.php`.
- **Условия эксплуатации:** два owner-запроса или manual+scheduled backup стартуют в одну секунду.
- **Последствия:** оба процесса открывают один archive path в `ZipArchive::OVERWRITE`; один архив может перезаписать/повредить другой, а две DB records укажут на одно имя/содержимое. Send/download может получить не тот snapshot.
- **Доказательство из кода:** `createFull()` строит имя только из типа и `date('Ymd-His')` (`BackupService.php:49-61`); `createSettings()` использует тот же секундный шаблон (`:98-109`). Эксклюзивного backup lock/уникального суффикса нет. `runScheduled()` сначала отдельно проверяет due (`:171-199`). Retention выполняется только после создания (`:222-239`) и не предотвращает коллизию.
- **Безопасная проверка:** локально поставить barrier после вычисления имени и одновременно вызвать два create с фиксированным clock; сравнить пути, hashes, Zip integrity и `backup_records`.
- **Исправление:** включить UUID/record id и random suffix в имя, открывать final path с exclusive-create semantics; per-backup staging directory и atomic rename; отдельный scheduler claim. Проверять hash/size перед регистрацией и отправкой.
- **Regression test:** два backup в одну секунду имеют разные пути и валидные hashes; manual+scheduled не конфликтуют; DB record всегда соответствует своему файлу.

### DOS-03 — Публичный webhook наращивает общий log без rotation

- **Severity:** Low
- **CWE:** CWE-400
- **OWASP:** API4:2023 Unrestricted Resource Consumption
- **Затронутые файлы:** `src/Http/WebhookController.php:41-50`; `src/Core/Logger.php:24-34`; `bootstrap.php:33-55`; `public/index.php:142-145`
- **Маршрут:** публичный `POST /webhooks/cryptopay`.
- **Условия эксплуатации:** внешний клиент многократно отправляет невалидный Crypto Pay payload/signature; доступ к webhook URL не требует сессии, что нормально для webhook.
- **Последствия:** каждая ошибка дописывается в `storage/logs/app.log`; rotation/size cap в приложении отсутствуют. При длительном потоке заполняется диск, после чего страдают SQLite WAL, backup и всё приложение.
- **Доказательство из кода:** Crypto Pay handler читает body, вызывает verify и на каждом исключении пишет `Logger::error` (`WebhookController.php:41-50`). `Logger::write()` неизменно использует `file_put_contents(... FILE_APPEND | LOCK_EX)` (`Logger.php:24-34`); retention/rotation и sampling отсутствуют.
- **Безопасная проверка:** только локально отправить ограниченное число невалидных requests и подтвердить линейный рост файла; тест вести в временный log path и установить жёсткий предел запросов.
- **Исправление:** edge rate limit/body limit; агрегировать одинаковые signature failures, structured logging в syslog/journald; logrotate с size/retention/compression и disk alert. Не логировать raw body/секреты.
- **Regression test:** burst сверх лимита получает 429; одинаковые ошибки не создают запись на каждый запрос; rotation удерживает общий объём в заданном бюджете.

## 5. Потенциальные риски — не подтверждённые уязвимости

### RISK-01 — `flock` не доказывает single-cron в multi-host topology

`bin/cron.php:22-26` и `CronController.php:31-35` защищают один локальный файл. Если production имеет несколько host/container или storage с нестандартной семантикой locks, два cron могут работать одновременно. Топология неизвестна. Нужен distributed/DB lease с fencing token либо подтверждение single-host deployment.

### RISK-02 — Stale job recovery может повторить незавершённый внешний side effect

`JobWorker.php:25-46` возвращает `processing` job в `pending` через 10 минут, heartbeat отсутствует. Broadcast batch из 25 Telegram-вызовов с timeout до 25 секунд теоретически дольше TTL; backup send допускает 180 секунд. На одном host cron lock снижает вероятность, но multi-worker или ручной worker может забрать job повторно. Нужны lease token, heartbeat и TTL по типу job.

### RISK-03 — Crash window payment webhook / processing order

`PaymentService.php:232-299,418-440` надёжно дедуплицирует один event key, но при exception claim удаляется. Renewal/addon completion допускает status `processing`. Если внешний 3X-UI side effect уже произошёл, а локальный finalize упал, retry способен выполнить его повторно. Реальный ущерб зависит от идемпотентности конкретных 3X-UI методов и того, повторяет ли провайдер один invoice с новым Crypto `update_id`; это не проверялось.

### RISK-04 — Payment timeout создаёт неоднозначный заказ

`PaymentService.php:54-93` создаёт локальный order и вызывает provider вне транзакции; при timeout ставит `failed`. Crypto Pay create не передаёт provider idempotency key (`src/Payment/CryptoPayGateway.php:17-46`), YooKassa передаёт (`YooKassaGateway.php:72-79`). Провайдер мог создать invoice до timeout, а повтор пользователя создаёт новый локальный order. Двойное списание из кода не доказано, но возможны лишние payable invoices. Нужны reconciliation и стабильный idempotency key на клиентскую попытку.

### RISK-05 — Traffic reset claim не атомарен

`src/Vpn/TrafficResetService.php:21-88` ограничивает выборку 200 и хранит `last_attempt_at`, но due-check и запись attempt разделены. Два прямых/multi-host запуска могут оба пройти check и вызвать reset. На single-host штатный cron lock это почти исключает. Нужен conditional claim/lease в `traffic_reset_state`.

### RISK-06 — Memory/disk amplification бэкапа

`BackupService.php:369-390` читает plaintext до 128 MiB целиком, затем создаёт ciphertext и итоговый blob; peak memory существенно больше 128 MiB. Полный backup рекурсивно добавляет news files (`:294-304`) без aggregate quota, а временные snapshot/inner/payload/final одновременно занимают диск. Это может падать при типовом `memory_limit`, но production limit и фактический media volume неизвестны. Требуется streaming AEAD/chunked format, preflight свободного места и aggregate budget.

### RISK-07 — Owner update ZIP может исчерпать память

`UpdateService.php:81-121` читает каждый manifest file через `ZipArchive::getFromName()` целиком. Ограничен размер upload ZIP, но не число файлов, uncompressed total и размер отдельного распакованного файла. Условие требует owner-доступ или ошибочный доверенный пакет, поэтому это hard operational risk, не публичная подтверждённая уязвимость.

### RISK-08 — Application-level body limit для webhook не установлен

`WebhookController.php:22-66` использует `file_get_contents('php://input')` и `json_decode` всего тела. Пример Nginx устанавливает общий `client_max_body_size 52m` (`deploy/nginx-vpn-cabinet.conf:4-6`), но неизвестно, применяется ли он в production и нет отдельного малого лимита webhook. Для Telegram/Crypto/YooKassa нужен application + edge budget порядка фактического протокола, а не общий upload limit.

### RISK-09 — Накопительный рост operational tables и media

В коде не найден retention для `jobs`, `webhook_events`, `audit_log`, ticket history и завершённых `broadcast_deliveries`; media рассылок ограничивается на один upload, но общего storage budget/GC нет. Это доказанное отсутствие in-app cleanup, однако скорость и достижимость disk exhaustion зависят от production-нагрузки и внешнего logrotate/quota. Нужны TTL по юридическим требованиям, архивирование, VACUUM/checkpoint policy и мониторинг.

## 6. Что произойдёт, если два одинаковых запроса придут одновременно?

| Критичная операция | Ответ для двух одинаковых запросов |
|---|---|
| Обычная короткая SQLite write-транзакция | Первый получает `BEGIN IMMEDIATE`; второй ждёт до `busy_timeout=5000`, затем выполняется на новом состоянии либо получает `SQLITE_BUSY`. Автоматического retry с jitter нет (`Database.php:35-38,61-89`). |
| Cron CLI + cron HTTP на одном host | Один удерживает `storage/cron.lock`, второй немедленно завершится как busy/exit (`bin/cron.php:22-47`, `CronController.php:31-55`). На разных host — неизвестно. |
| Claim одного pending job | `claim()` сериализован, поэтому job заберёт один worker (`JobWorker.php:54-67`). Но processing старше 10 минут может быть возвращён и исполнен повторно (`:28-29`). |
| Создание одной рассылки | Два POST создадут две разные broadcasts и два набора deliveries: request idempotency key отсутствует. |
| Выполнение одного broadcast batch | Оба worker-а выберут одни pending rows и отправят их дважды, потому что claim delivery отсутствует (`BroadcastService.php:140-172`). |
| Создание full/settings backup | В одну секунду оба используют одинаковый filename/path и могут перезаписать архив; DB records не гарантируют соответствие файлу (`BackupService.php:49-139`). |
| Установка update | Оба проходят version check и могут перемешать замену файлов/migrations/rollback; maintenance-файл mutex-ом не является (`UpdateService.php:43-77,124-184`). |
| Запуск одного legacy import | Оба могут пройти status-check. Дальше один держит SQLite writer; второй ждёт/падает либо повторяет импорт, а его error status может перезаписать успех первого (`LegacyImportService.php:121-412`). |
| Создание обычного платёжного checkout | Два запроса создадут два order и два invoice: idempotency UUID генерируется сервером заново на каждый запрос (`PaymentService.php:32-96`). Это не доказывает два списания, но пользователь получает две попытки оплаты. |
| Бесплатная покупка | Транзакционная проверка уже оплаченного free order сериализует запросы; второй не должен выдать вторую бесплатную подписку (`PaymentService.php:99-155`). |
| Покупка с referral balance | Два запроса сериализуются на SQLite; при достаточном балансе на обе покупки оба спишутся и создадут два заказа. Request idempotency отсутствует (`PaymentService.php:157-229`). |
| Один и тот же webhook event | `UNIQUE(provider,event_key)` позволяет claim только одному; второй получает duplicate path (`PaymentService.php:232-299,418-440`). Новый event key для того же invoice или retry после release — отдельный риск. |
| Provisioning одного order/subscription | Локальная subscription одна благодаря `source_order_id UNIQUE`, но оба исполнителя могут вызвать 3X-UI для одного access и конкурировать status/notify (`ProvisioningService.php:31-84,215-398`). |
| Два paid renewal order | Оба могут рассчитать одну абсолютную дату из одного старого expiry; пользователь оплатит два, получит один период (`SubscriptionRenewalService.php:198-253`). |
| Два device-upgrade checkout | Оба сохранят один `current_limit + quantity`; после двух оплат итог может увеличиться только один раз (`DeviceUpgradeService.php:30-60,97-118`). |
| Два traffic-addon order | Локальный target traffic вычисляется в write-транзакции, поэтому разные orders должны накопить обе дельты (`TrafficAddonService.php:122-150`). Но удалённые `updateLimits/resetTraffic` могут завершиться не по порядку (`:155-171`). |
| Два automatic traffic reset | В штатном single-host cron второй cron не войдёт. Два прямых/multi-host вызова могут оба пройти неатомарный due-check и дважды вызвать remote reset (`TrafficResetService.php:21-88`). |
| Два register-device с одинаковым HWID | Первый создаст row, второй после ожидания увидит существующий и обновит last_seen; дубликата не будет (`SubscriptionService.php:453-503`, schema `:420-430`). |
| Два разных устройства на последнее место | Из-за `BEGIN IMMEDIATE` первый займёт слот, второй пересчитает count и получит превышение лимита; `device_limit` не будет превышен. |
| Два create-ticket | Будут созданы два разных tickets: request idempotency/quota отсутствуют (`TicketService.php:24-76`). |
| Два одинаковых reply | Будут две message и два notify; idempotency key отсутствует (`TicketService.php:80-197`). |
| Два close одного ticket | Оба могут прочитать open status, создать две system-message и два уведомления (`TicketService.php:200-237`). |
| Close и reply одновременно | Reply на устаревшем status может после close вернуть тикет в waiting-state (`TicketService.php:80-237`). |
| Два `adjust days` | Оба могут вычислить результат из одной исходной даты, одна дельта потеряется (`SubscriptionAdminService.php:27-43`). |
| Два set limits/expiry | Последний DB UPDATE определит локальное значение, но более медленный первый remote sync может последним установить старое значение в 3X-UI (`SubscriptionAdminService.php:46-71,288-325`). |
| Два reminder одного типа/даты | Composite key и транзакционный claim не дадут одновременно создать один reminder (`SubscriptionReminderService.php:149-183`); зависший `processing` старше TTL может быть повторён. |

## 7. Проверка запрошенных классов дефектов

| Класс | Результат |
|---|---|
| Race conditions | Подтверждены: import, renewal/device upgrade, provisioning, broadcast, update, tickets, admin edit, backup |
| Deadlocks | Классический циклический deadlock в проверенных SQLite-путях не подтверждён; практический отказ — ожидание writer до 5 секунд и `SQLITE_BUSY` |
| Long transactions | Подтверждена большая import-транзакция; остальные ключевые DB transactions в основном короткие, external calls обычно вынесены наружу |
| Duplicate jobs/side effects | Job row claim защищён; side effects broadcast/provisioning/reminder after stale recovery имеют at-least-once окна |
| Retry storms | Job retry ограничен пятью попытками и exponential delay (`JobWorker.php:40-46`); broadcast retry 429 ограничен тремя, но с фиксированной короткой паузой (`BroadcastService.php:165-170`). Полноценный storm не доказан; общий provider circuit breaker отсутствует |
| Unbounded loops | Бесконечный цикл не найден. Есть циклы, ограниченные всей таблицей/ответом: import, active accesses, backup media |
| Unbounded DB queries | Подтверждены ticket messages/list, active accesses, import accruals; часть admin-списков имеет LIMIT (tickets 300, jobs 300, broadcasts 200, users 500) |
| N+1 | Подтверждён в import; возможен per-email legacy activity fallback в `ThreeXUiClient.php:402-415` |
| Memory exhaustion | Подтверждён отсутствующий HTTP body budget; потенциальны import `fetchAll`, backup encryption copies и webhook whole-body parsing |
| Disk exhaustion | Публично достижим линейный log growth; operational tables/media не имеют найденного общего retention; backups имеют retention только после успешного создания |
| Huge HTTP response | Подтверждена unbounded ticket history; subscription payload зависит от объёма доверенного upstream/stored links |
| Huge Telegram update | Application body cap не найден; production edge cap неизвестен — потенциальный риск, не подтверждённая эксплуатация |
| Huge ticket | Одно сообщение ≤3500 символов, но количество сообщений/тикетов и суммарный объём не ограничены |
| Huge broadcast | Текст ≤3500, media ≤10 файлов/50 MiB aggregate; число deliveries равно всей аудитории, rows создаются одним `INSERT ... SELECT` |
| External API timeout | Timeout задан: общий default 20 секунд, Telegram обычно 25 и document 180; проблемы — синхронное удержание worker, отсутствие size budget, circuit breaker и единой end-to-end deadline |

## 8. Hardening-рекомендации

Это рекомендации, а не отдельные подтверждённые уязвимости:

1. Явно задать и документировать `PRAGMA synchronous=NORMAL` или `FULL` согласно RPO, `wal_autocheckpoint`, `journal_size_limit`; мониторить размер WAL и время checkpoint. Сам факт отсутствия явного значения не доказывает потерю данных — SQLite использует своё текущее/default значение.
2. Добавить bounded retry `SQLITE_BUSY` с jitter только для коротких идемпотентных транзакций. Не маскировать retry-ем длинный import.
3. Ввести client/request idempotency key на checkout, ticket create/reply, broadcast create, backup и update; хранить scope+actor+payload hash+result.
4. Использовать transactional outbox для Telegram/3X-UI событий и per-aggregate ordering для subscription/ticket/broadcast.
5. Ввести budgets: request body, external response, JSON items/depth, DB page size, tickets per day, messages per ticket, active rows per cron, media total, disk watermarks.
6. Разделить cron на независимые задачи с lease, cursor, deadline и метриками backlog/age/error; исключить одну длинную критическую секцию на все подсистемы.
7. Добавить operation-state/version columns и conditional updates для subscription, import, backup, update, traffic reset и delivery.
8. Планировать retention для jobs/webhooks/audit/tickets/broadcast deliveries с учётом юридических требований; запускать controlled checkpoint/VACUUM только в maintenance window.
9. Настроить logrotate/system logger, rate limits на edge и алерты по свободному диску, WAL, DB busy rate, queue lag, provider latency и PHP memory.
10. Все внешние клиенты снабдить connect/read/total budgets, response byte cap, retry policy только для безопасных/idempotent операций, jitter и circuit breaker.

## 9. Отсутствие информации

Для окончательной оценки production-риска нужны:

- single-host или multi-host deployment; тип filesystem и семантика `flock`;
- фактическая запись cron раз в минуту и возможность параллельного CLI/HTTP запуска;
- PHP `memory_limit`, `max_execution_time`, FPM worker count/queue/timeouts;
- Nginx `client_max_body_size`, per-location rate/body limits и upstream timeouts;
- размер SQLite/WAL, число users/subscriptions/accesses/ticket messages/deliveries/jobs и скорость их роста;
- свободное место, inode quota, backup directory/storage policy, внешний logrotate;
- SLA и idempotency semantics Crypto Pay, YooKassa, Telegram и конкретной версии 3X-UI;
- максимальный реальный размер subscription response и Telegram update;
- разрешено ли запускать несколько worker-ов отдельно от cron;
- наблюдаемая частота `database is locked`, cron lag, provider timeout и повторных webhook.

## 10. Передать следующему этапу

- Проверить локально с установленным PHP и fake provider-ами сценарии из regression tests: barriers обязательны, обычный последовательный unit-test гонку не воспроизведёт.
- Отдельному payment-аудиту передать timeout ambiguity и crash window после remote side effect (`RISK-03`, `RISK-04`); здесь не делать вывод о двойном списании без provider evidence.
- Операционному этапу передать production sizing/retention: DB/WAL/log/media/backups, FPM capacity, cron duration/backlog.
- Архитектурному этапу передать единый lease/outbox/idempotency design, чтобы не исправлять каждую гонку несовместимым локальным механизмом.

## 11. Приоритет исправлений

1. Атомарный paid-entitlement application для renewal/device upgrade и lease provisioning (`PAY-01`, `VPN-01`).
2. Перевести import на atomic claim + batches/checkpoints (`REL-01`).
3. Запретить параллельный update и обеспечить согласованный file/schema recovery (`UPD-01`).
4. Добавить delivery claim и ticket state/version transitions (`BCAST-01`, `TICKET-01`).
5. Пагинация/квоты/response limits и byte-capped HTTP client (`DOS-01`, `DOS-02`).
6. Разделить cron, упорядочить subscription mutations, уникализировать backup paths (`CRON-01`, `ADMIN-01`, `BACKUP-01`).
7. Edge/log/storage budgets и мониторинг (`DOS-03`, hardening).
