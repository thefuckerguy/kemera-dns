# 07. Database layer и целостность бизнес-операций

Дата аудита: 2026-08-26  
Пакет: VPN Cabinet `0.3.42` (`VERSION:1`)  
Проверенный checkout: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`

## 1. Результат

Подтверждены три уязвимости конкурентной бизнес-логики уровня **Medium**:

1. `DB-BL-01`: два оплаченных заказа устройств либо пересекающиеся обновления устройств/трафика могут потерять уже оплаченное изменение лимита.
2. `DB-BL-02`: два одновременных продления одной подписки могут дать один и тот же конечный срок, то есть две оплаты/активации дают одно продление.
3. `DB-BL-03`: повтор или конкурентное завершение заказа каталога может создать несколько обращений/процессов исполнения для одной оплаты.

Также подтверждены дефекты целостности, которые в этом отчёте **не названы уязвимостями без дополнительных условий эксплуатации**:

- upgrade-путь `0.3.12`–`0.3.14` создаёт четыре таблицы без внешних ключей, присутствующих в fresh-схемах;
- установка миграций не атомарна относительно файлов и БД, а откат восстанавливает только файлы;
- временная ошибка начисления реферальной комиссии может навсегда оставить оплаченный заказ без комиссии;
- fresh SQLite/MySQL и migrated/fresh MySQL имеют различия defaults и денежной точности;
- на уровне схем нет `CHECK`-ограничений для отрицательных сумм, длительностей и лимитов.

Подтверждённой SQL injection, double spending реферального баланса, повторного применения одного промокода одним пользователем, повторного начисления referral по одному заказу или создания двух локальных подписок по одному заказу не найдено. Это вывод статического анализа и локальной модели SQLite, а не доказательство поведения production.

## 2. Объём и методика

README не использовался как доказательство. Проверены:

- подключение и транзакции: `src/Core/Database.php:21-99`;
- обе fresh-схемы: `database/schema.sql`, `database/schema.sqlite.sql`;
- все 19 файлов `database/migrations/*.sql` от `0.2.2` до `0.3.40`;
- payment/webhook dispatch: `src/Payment/PaymentService.php:232-300,316-439`;
- обычная покупка и referral balance: `src/Payment/PaymentService.php:32-229`;
- выдача подписок: `src/Vpn/ProvisioningService.php:31-84,423-468`;
- продления, устройства, трафик, каталог: соответствующие сервисы `src/Payment/`;
- промокоды и referral: `src/Domain/PromoCodeService.php`, `src/Domain/ReferralService.php`;
- ручные изменения подписки и сброс трафика: `src/Vpn/SubscriptionAdminService.php`, `src/Vpn/TrafficResetService.php`;
- updater: `src/Update/UpdateService.php:124-211,238-289`;
- пользовательские маршруты: `public/index.php:107-145`, контроллер `src/Http/WebController.php:446-575` и UI `views/cabinet.php:70-125,179-189`;
- существующие проверки: `tests/run.php`, в частности миграции `504-524`, traffic idempotency `1033-1053`, promo `1102-1118`, renewal `1137-1157`.

Инвентарь прочитанных миграций: `0.2.2_vpn_inbounds`, `0.3.0_referrals`, `0.3.4_ticket_chat`, `0.3.5_node_flow`, `0.3.12_subscription_names`, `0.3.13_subscription_renewals`, `0.3.14_plan_periods`, `0.3.18_dns_branding`, `0.3.22_subscription_notices`, `0.3.23_referral_balance`, `0.3.25_broadcast_media`, `0.3.26_subscription_notes`, `0.3.27_backups_and_imports`, `0.3.32_broadcast_buttons_and_repeats`, `0.3.33_subscription_reminders`, `0.3.36_connection_activity`, `0.3.37_plan_addons_and_traffic_reset`, `0.3.39_bot_access_gate`, `0.3.40_free_plan_periods`.

Локально доступен только `sqlite3 3.51.0`. Команды `php` и `mysql` отсутствуют, поэтому `tests/run.php`, настоящий параллельный PHP/HTTP-тест и MySQL/MariaDB runtime-тест не выполнялись. Внешние серверы, платёжные провайдеры и 3X-UI не вызывались. Тестовые БД находились только в `/private/tmp/vpn-audit.T5SyGP/`.

## 3. Модель транзакций и инварианты

`Database::connection()` включает для SQLite `foreign_keys`, WAL и `busy_timeout=5000`; для MySQL отключает эмуляцию prepared statements (`src/Core/Database.php:26-57`). `Database::transaction()` использует `BEGIN IMMEDIATE` в SQLite и обычный `PDO::beginTransaction()` в MySQL (`src/Core/Database.php:61-89`). `Database::forUpdate()` добавляет `FOR UPDATE` только для MySQL, а в SQLite полагается на раннюю блокировку writer (`src/Core/Database.php:96-99`).

Проверяемые инварианты:

- одно подтверждённое событие оплаты изменяет экономическое состояние не более одного раза;
- каждая отдельная оплаченная позиция вносит своё изменение: две оплаты не схлопываются в одно действие;
- один `orders.id` создаёт не более одной локальной подписки;
- один `(provider, external_id)` соответствует не более одному payable-order соответствующего типа;
- один промокод используется пользователем не более одного раза, а `used_count` не превышает `max_uses`;
- одна комиссия на `orders.id`; списание/возврат баланса и ledger-row атомарны;
- лимиты, длительность и деньги не отрицательны и имеют одинаковую точность на обоих драйверах;
- связи user/order/plan/subscription не могут стать сиротами.

## 4. Подтверждённые уязвимости

### DB-BL-01 — lost update оплаченных лимитов устройств и трафика

- **Severity:** Medium
- **CWE:** CWE-362 — Concurrent Execution using Shared Resource with Improper Synchronization
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:**
  - `src/Payment/DeviceUpgradeService.php:24-60,97-133`;
  - `src/Payment/TrafficAddonService.php:122-171`;
  - `src/Vpn/SubscriptionAdminService.php:63-77`;
  - `database/schema.sql:731-776` и эквивалентные таблицы в `database/schema.sqlite.sql`.
- **Маршрут/API/UI:** POST `/cabinet/subscriptions/{subscriptionId}/devices/{provider}` и `/traffic/{provider}` (`public/index.php:129-132`, `src/Http/WebController.php:503-533`); формы доступны в `views/cabinet.php:88-100`.
- **Таблицы:** `subscriptions`, `device_upgrade_orders`, `traffic_addon_orders`.
- **Условия эксплуатации:** аутентифицированный владелец активной подписки создаёт два заказа устройств до завершения первого либо оплачивает устройство и трафик так, что completion-пути пересекаются. Нужны включённые платные дополнения и два успешных платежа/два локальных callback-вызова.
- **Последствия:** одна из оплаченных единиц устройств может не попасть в итоговый лимит. Кроме того, абсолютное обновление сразу двух полей может вернуть старое значение другого лимита: оплаченный device upgrade может стереть оплаченный traffic upgrade и наоборот.
- **Доказательство из кода:**
  1. `DeviceUpgradeService::create()` читает текущий `subscriptions.device_limit` без транзакции и сохраняет абсолютный `target_limit=current+quantity` (`:30-60`). Два checkout из состояния `5` сохраняют `6` и `6`.
  2. `DeviceUpgradeService::complete()` блокирует только строку своего заказа, не строку подписки, после commit передаёт сохранённый абсолютный target и отдельно прочитанный traffic в `updateLimits()` (`:97-118,128-133`).
  3. `SubscriptionAdminService::updateLimits()` без compare-and-swap перезаписывает **оба** поля `device_limit` и `traffic_gb` (`:63-70`).
  4. `TrafficAddonService::complete()` корректно блокирует подписку и увеличивает `traffic_gb` внутри транзакции, но сохраняет snapshot `device_limit`, а затем вне транзакции снова вызывает двухполевый `updateLimits()` (`:124-161`). Этот snapshot способен затереть завершившийся device upgrade.
  5. Схема допускает несколько заказов одной подписки; уникальность есть для external ID, но не для незавершённой операции/версии подписки (`database/schema.sql:731-776`).
- **Безопасная проверка:** только на локальной БД и fake gateways создать подписку `device_limit=5, traffic_gb=100`; создать до completion два заказа по одному устройству и завершить оба. Ожидаемый инвариант — `7`; SQL-модель фактического interleaving дала `device_snapshot|6|2`, то есть лимит `6` при двух paid orders. Второй тест с barrier должен одновременно завершить device и traffic order и проверить, что оба поля увеличились. Модель не заменяет параллельный PHP/MySQL-тест.
- **Исправление:** хранить дельту, а не только абсолютный target; в одной транзакции блокировать `subscriptions` и order в фиксированном порядке; выполнять `UPDATE subscriptions SET device_limit=device_limit+?` с верхней границей и проверкой `rowCount`; для трафика изменять только `traffic_gb`. Не использовать общий `updateLimits()` для независимых экономических действий. Remote sync запускать из durable outbox после commit, передавая уже прочитанное итоговое состояние.
- **Regression test:** два PHP-процесса с barrier завершают два device orders из лимита `5`; после join должно быть `7`, оба order — `paid`, remote fake получает итог `7`. Параллельный device+traffic тест должен сохранить оба изменения. Прогнать отдельно для SQLite и MySQL/MariaDB.

### DB-BL-02 — lost update при параллельном продлении подписки

- **Severity:** Medium
- **CWE:** CWE-362
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:**
  - `src/Payment/SubscriptionRenewalService.php:25-111,198-252`;
  - `src/Domain/PromoCodeService.php:103-199,257-273`;
  - `src/Vpn/SubscriptionAdminService.php:46-60`;
  - `database/schema.sql:670-697,788-811` и SQLite-эквиваленты.
- **Маршрут/API/UI:** POST `/cabinet/subscriptions/{subscriptionId}/renew/{provider}` и `/cabinet/promo-code` (`public/index.php:126,129`; `src/Http/WebController.php:446-482,548-562`); формы `views/cabinet.php:76-86,110-125`.
- **Таблицы:** `subscriptions`, `subscription_renewal_orders`, `promo_codes`, `promo_redemptions`, `orders`.
- **Условия эксплуатации:** для одной подписки существуют два оплаченных renewal orders, созданных до применения первого, либо одновременно применяются разные промокоды/платное продление. Для одного и того же promo code повтор блокирует PK, но разные коды не конфликтуют.
- **Последствия:** две оплаты или две израсходованные активации дают только один период; пользователь теряет оплаченный срок, а `promo_codes.used_count` и redemption остаются потреблёнными.
- **Доказательство из кода:**
  1. `SubscriptionRenewalService::complete()` блокирует renewal order и подписку, вычисляет `target_expires_at`, но внутри этой транзакции меняет только renewal order (`:200-235`).
  2. После commit `setExpiration()` без блокировки и conditional WHERE абсолютным значением обновляет `subscriptions.expires_at` (`SubscriptionAdminService.php:46-60`). Второй completion после снятия первого lock всё ещё может прочитать старый expiry, пока первый находится между commit и `setExpiration()`.
  3. `PromoCodeService::redeem()` также вычисляет target под lock, затем в транзакции потребляет promo (`orders`, `promo_redemptions`, `used_count`), но сам expiry меняет только после commit (`:112-181`).
  4. В `subscription_renewal_orders` нет ограничения «один незавершённый paid checkout на subscription» (`database/schema.sql:788-811`).
  5. `tests/run.php:1137-1153` проверяет лишь последовательный второй вызов уже paid-заказа; конкурентный случай отсутствует. Promo test `:1102-1118` также последовательный.
- **Безопасная проверка:** локально создать expiry `2026-09-01`, два 30-дневных pending order, обоим до записи подписки вычислить target и затем записать его. SQL-модель получила два target `2026-10-01` и итог `2026-10-01`; правильный итог двух действий — `2026-10-31`. Для PHP regression использовать barrier после вычисления target и fake remote client.
- **Исправление:** в одной транзакции блокировать subscription, атомарно прибавлять период к текущему expiry и одновременно фиксировать order/redemption как применённый. Лучше хранить `applied_at`/`economic_action_id` и использовать единый `SubscriptionExtensionService`. Remote sync — outbox после commit; сбой remote не должен отменять уже зафиксированный локальный срок.
- **Regression test:** два процесса завершают два разных 30-day orders одной подписки; итог равен двум периодам, оба заказа `paid`, каждое action ID применено один раз. Аналогичный тест: paid renewal + другой promo code и два разных promo codes. Прогнать на обоих драйверах.

### DB-BL-03 — повторное fulfilment-действие заказа каталога

- **Severity:** Medium
- **CWE:** CWE-841 — Improper Enforcement of Behavioral Workflow
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:**
  - `src/Payment/CatalogService.php:120-164`;
  - `src/Domain/TicketService.php:24-77`;
  - `database/schema.sql:827-846` и `database/schema.sqlite.sql:827-846`.
- **Маршрут/API/UI:** POST `/cabinet/catalog/{code}/{provider}` (`public/index.php:133`, `src/Http/WebController.php:564-575`); UI обещает автоматическое создание обращения после оплаты (`views/cabinet.php:179-181`).
- **Таблицы:** `catalog_orders`, `tickets`, `ticket_messages`.
- **Условия эксплуатации:** заказ оплачен; два completion-вызова пересекаются либо процесс/DB падает после commit в `TicketService::create()`, но до записи `catalog_orders.ticket_id`. Повторный webhook или retry снова входит из статуса `processing`.
- **Последствия:** одна оплата создаёт несколько обращений и потенциально несколько ручных процессов выдачи товара/услуги; возможны повторная отправка, лишние расходы и противоречивая история.
- **Доказательство из кода:**
  1. `CatalogService::complete()` принимает и `pending`, и `processing`, фиксирует `processing` и завершает транзакцию (`:131-151`).
  2. Затем вне неё вызывает `TicketService::create()` (`:155-161`), который в отдельной транзакции вставляет новый `tickets` и `ticket_messages` без source-order/idempotency key (`TicketService.php:24-52`).
  3. Только после этого отдельным UPDATE записывается `catalog_orders.ticket_id` и `paid` (`CatalogService.php:162-163`).
  4. FK `catalog_orders.ticket_id` существует, но уникальной обратной связи `tickets.catalog_order_id` нет (`database/schema.sql:827-846`). Поэтому crash-window и два владельца `processing` не предотвращены схемой.
- **Безопасная проверка:** на локальной SQLite-копии добавить тестовый failpoint сразу после возврата `TicketService::create()` и до UPDATE order (либо временный SQLite trigger, отклоняющий этот UPDATE), затем повторить `complete()`. До исправления ожидаются две строки `tickets` для одного public order. Второй тест — два процесса с barrier после `processing`; внешние Telegram-вызовы заменить локальным fake client.
- **Исправление:** добавить в `tickets` nullable `source_catalog_order_id` с UNIQUE/FK либо отдельную fulfilment/outbox-таблицу с UNIQUE `(kind, source_id)`. Создание/привязку локального fulfilment выполнять в одной транзакции через `INSERT ... ON CONFLICT/ON DUPLICATE KEY` и возвращать существующий ticket. Внешние уведомления отправлять идемпотентным worker.
- **Regression test:** тестовый failpoint после создания ticket и параллельные completion-вызовы должны оставить ровно один ticket/message-root, один `catalog_orders.ticket_id` и статус `paid` на SQLite и MySQL/MariaDB.

## 5. Подтверждённые дефекты целостности, не классифицированные как уязвимости

### DB-INT-01 — upgrade-схема не эквивалентна fresh-схеме

Миграции `0.3.12_subscription_names.sql:1-6`, `0.3.13_subscription_renewals.sql:1-20` и `0.3.14_plan_periods.sql:1-20` создают `subscription_names`, `subscription_renewal_orders`, `plan_periods`, `order_plan_periods` без единого FK. Fresh-схемы имеют соответствующие связи, например renewal FK в `database/schema.sql:808-810` и order-period FK в `:286-287`. Миграция period использует `DECIMAL(20,8)` для RUB (`0.3.14:6`), а fresh MySQL — `DECIMAL(12,2)` (`database/schema.sql:145-159`).

Локальная SQLite-модель upgrade-пути показала по `PRAGMA foreign_key_list`: `0` для всех четырёх таблиц. В неё успешно вставились `subscription_names(subscription_id=-1,user_id=-1)` и renewal с `user_id/subscription_id/plan_id=-1`, `duration_days=-30`, `amount=-1`; `PRAGMA foreign_key_check` не мог сообщить о нарушении, потому что constraints отсутствуют.

`tests/run.php:504-520` сначала загружает уже полную `schema.sqlite.sql`, а потом повторно выполняет `CREATE TABLE IF NOT EXISTS` миграций, поэтому не проверяет реальный old-to-new путь и не обнаруживает отсутствующие constraints.

Исправление: отдельная cumulative migration, которая выявляет сирот, затем добавляет FK в MySQL и безопасно пересоздаёт таблицы в SQLite с копированием/проверкой данных. Добавить schema-contract тесты для fresh и последовательного upgrade на обоих драйверах.

### DB-INT-02 — миграции updater не имеют целостного DB rollback

`UpdateService::installArchive()` сначала заменяет файлы (`src/Update/UpdateService.php:150-162`), затем по одному вызывает `PDO::exec()` для migration SQL без `Database::transaction()` и без таблицы истории миграций (`:163-171`). При исключении `restoreBackup()` восстанавливает только файлы из ZIP (`:173-211`); изменения БД не откатываются. Статус `rolled_back` поэтому не означает, что схема возвращена в исходное состояние. `prepareMigrationSql()` лишь вырезает уже существующие index/column (`:238-289`) и не согласует FK, типы/defaults либо частично выполненный многооператорный SQL.

Это подтверждённый дефект recovery/atomicity. Реальная обратимость MySQL DDL зависит от версии/оператора, поэтому поведение конкретной MariaDB не заявляется проверенным.

Исправление: журнал `schema_migrations` с checksum и состояниями; предварительная проверка всех migration; transaction там, где DDL драйвера это поддерживает; обязательный DB backup/restore или forward-only repair для неоткатываемого DDL; переключение файлов только после успешного schema phase либо versioned release directory.

### DB-INT-03 — реферальная комиссия может быть потеряна после временной ошибки

Основной order переводится в `paid` внутри транзакции (`PaymentService::markPaid()`, `src/Payment/PaymentService.php:388-403`). Затем `creditPaidOrder()` вызывается вне неё, а любой `Throwable` только логируется и подавляется (`:405-410`). Повторный webhook увидит `paid`, вернёт `changed=false` и больше не вызовет начисление. Само начисление хорошо защищено PK `referral_commissions.order_id` и UNIQUE `referral_balance_transactions.order_id` (`database/schema.sql:290-304,330-343`) и одной транзакцией (`src/Domain/ReferralService.php:102-135`), но durable retry отсутствует.

Исправление: транзакционный outbox/reconciliation job для каждого eligible paid order; состояние `pending/credited/skipped/error`; повторять идемпотентный `creditPaidOrder()` до терминального результата. Regression: первая попытка бросает временную PDO-ошибку, worker повторяет, итог — ровно одна комиссия и одна ledger-row.

### DB-INT-04 — разные defaults, точность денег и отсутствие DB CHECK

- `plans.is_active` по умолчанию `1` в MySQL (`database/schema.sql:99-130`) и `0` в SQLite (`database/schema.sqlite.sql:99-130`). Текущий admin save передаёт поле явно, поэтому это прежде всего portability/schema-contract defect.
- RUB period: fresh MySQL `DECIMAL(12,2)` (`database/schema.sql:145-159`), migration `0.3.14` — `DECIMAL(20,8)`, SQLite — `NUMERIC` (`database/schema.sqlite.sql:145-159`). `PlanPeriodService::price()` разрешает 8 знаков всем валютам (`src/Payment/PlanPeriodService.php:154-163`), тогда как YooKassa форматирует 2 (`src/Payment/YooKassaGateway.php:19-25`). Значение `0.005` может иметь разную нормализацию; локальный SQLite сохранил его как `REAL`.
- В обеих схемах и всех миграциях нет `CHECK (...)`. Fresh SQLite локально принял план с отрицательными `duration_days`, `price_rub`, `device_limit`, `traffic_gb`. Обычные web-методы часть значений нормализуют (`DeviceUpgradeService.php:29-42`, `TrafficAddonService.php:35-68`, `PromoCodeService.php:135-138`), поэтому прямой пользовательский exploit через проверенные маршруты не подтверждён.

Исправление: единый schema contract; деньги — integer minor units либо decimal strings, для RUB ровно 2 знака, для crypto заданная asset-scale; добавить `CHECK`/SQLite triggers на неотрицательные суммы, `duration_days>0`, диапазоны лимитов, `used_count<=max_uses`, допустимые статусы. До добавления constraints очистить существующие данные.

## 6. Потенциальные риски

### RISK-DB-01 — повтор внешнего traffic reset из `processing`

`TrafficAddonService::complete()` разрешает повторный вход из `processing` и вызывает `resetTraffic()` вне транзакции (`src/Payment/TrafficAddonService.php:124-170`; `SubscriptionAdminService.php:80-109`). Два webhook event key или retry после частичного remote success могут повторить внешний reset. Локальная семантика 3X-UI и практический экономический эффект двойного reset не проверены, поэтому это потенциальный риск, а не подтверждённая уязвимость.

### RISK-DB-02 — automatic traffic reset в multi-host deployment

`TrafficResetService::run()` читает due-state и затем без conditional claim обновляет `last_attempt_at`, после чего вызывает remote reset (`src/Vpn/TrafficResetService.php:19-65`). Оба штатных entrypoint используют один file lock (`bin/cron.php:22-36`, `src/Http/CronController.php:31-48`), что защищает один host. При нескольких web/cron-host с общей БД локальный `flock` не общий. Информация о topology отсутствует; нужен DB lease вида `UPDATE ... WHERE last_attempt_at<...` с проверкой `rowCount`.

### RISK-DB-03 — удалённая provisioning-идемпотентность

Локальная подписка создаётся под order lock (`ProvisioningService.php:31-44`) и защищена UNIQUE `subscriptions.source_order_id` (`database/schema.sql:345-366`); доступ также UNIQUE `(subscription_id,node_id)` (`:399-417`). Но remote 3X-UI вызовы идут после локальной транзакции (`ProvisioningService.php:49-81`). Идемпотентность create/update на конкретной версии 3X-UI и поведение при timeout после remote success не проверены.

### RISK-DB-04 — одна pending withdrawal в MySQL обеспечена только запросом

`ReferralService::requestWithdrawal()` делает `SELECT ... WHERE user_id=? AND status="pending" LIMIT 1 FOR UPDATE`, затем блокирует balance-row и списывает средства в одной транзакции (`src/Domain/ReferralService.php:288-327`). Баланс сериализует double spending, но в схеме нет уникальности «одна pending на пользователя» (`database/schema.sql:314-328`). Поведение gap lock зависит от MySQL/MariaDB isolation/index plan; без runtime concurrency-теста не подтверждается ни обход, ни полная защита.

### RISK-DB-05 — float в денежных расчётах

Сервисы часто преобразуют DECIMAL в PHP `float`, умножают и сравнивают с epsilon (`PaymentService.php:162-180,232-288`; `PlanPeriodService.php:154-163`; gateways выше). Для текущих малых сумм переполнение не продемонстрировано, но различная scale и binary float создают риск округления/отказа webhook при некорректно заданной администратором цене.

## 7. Hardening-рекомендации

1. Ввести единый `economic_actions`/outbox ledger с UNIQUE `(source_type, source_id, action_type)` и состояниями `prepared/applied/synced/error`.
2. Все изменения лимита и срока выполнять как DB delta/CAS внутри той же транзакции, где order становится applied; внешний sync отделить.
3. Уникализировать `idempotency_key` во всех order-таблицах либо удалить ложное поле, если оно не участвует в приёме client request. Сейчас уникальны external IDs, но не `idempotency_key` (`database/schema.sql:256-279,731-811,827-846`).
4. Добавить retry с jitter для SQLite `BUSY` и MySQL deadlock/serialization failures; `Database::transaction()` сейчас только rollback/rethrow (`src/Core/Database.php:61-89`). Не повторять callback, содержащий внешний side effect.
5. Зафиксировать порядок locks: economic order → subscription/profile → dependent rows, одинаковый во всех сервисах.
6. Добавить schema diff CI: fresh SQLite, sequential-upgrade SQLite, fresh MySQL, sequential-upgrade MySQL; сравнивать columns, defaults, indexes, FKs и CHECK.
7. Добавить reconciliation: paid order без subscription/fulfilment/referral, processing order старше SLA, promo redemption `processing/error`, orphan rows, `used_count != COUNT(redemptions)`.
8. Ограничить числа и в application, и в DB: верхние границы количества, duration, денежных сумм и суммарного лимита; запрещать NaN/INF до cast.

## 8. Положительные контроли и отрицательные результаты

- Пользовательские ID и значения в проверенных economic paths передаются через PDO placeholders. Динамическое имя таблицы при cancel выбирается закрытым `match` (`PaymentService.php:370-385`); динамические migration identifiers ограничены regex (`UpdateService.php:238-289`). Подтверждённой SQL injection в scoped paths нет.
- Webhook имеет UNIQUE `(provider,event_key)` (`database/schema.sql:576-584`), Crypto Pay HMAC и сверку asset/amount/payload (`PaymentService.php:232-267`), YooKassa re-fetch и сверку metadata/amount/status (`:269-300`). Это защищает обычный replay одного event key, но не делает downstream fulfilment автоматически идемпотентным.
- Один основной order → одна локальная subscription: lock order + `subscriptions.source_order_id UNIQUE` (`ProvisioningService.php:31-44`; `database/schema.sql:345-366`).
- Один promo code на пользователя: PK `(promo_code,user_id)` и lock promo row (`database/schema.sql:684-697`; `PromoCodeService.php:112-167,257-273`). Global `max_uses` сериализуется по promo-row на MySQL, а SQLite — через `BEGIN IMMEDIATE`.
- Referral credit: `referral_commissions.order_id` PK, ledger `order_id UNIQUE`, начисление и balance update в одной транзакции (`database/schema.sql:290-343`; `ReferralService.php:102-135`). Повторное начисление по одному order статически предотвращено.
- Referral balance purchase блокирует profile, проверяет остаток, вставляет order, списывает balance и пишет ledger в одной транзакции (`PaymentService.php:157-218`). Подтверждённого double spending не найдено.
- Ownership predicates присутствуют в checkout: устройства `WHERE s.id=? AND s.user_id=?` (`DeviceUpgradeService.php:30-36`), трафик (`TrafficAddonService.php:36-44`) и продление (`SubscriptionRenewalService.php:30-38`). Completion повторно связывает order с его сохранённым user/subscription. Обход чужих тарифных лимитов через проверенные WHERE не подтверждён.
- Driver-specific upserts явно разделены на SQLite `ON CONFLICT` и MySQL `ON DUPLICATE KEY` для settings, users, subscription names, payout account, catalog, inbound/activity (`src/Core/SettingsService.php:124-130`, `src/Domain/SubscriptionNameService.php:37-39`, `src/Domain/ReferralService.php:280-285`, `src/Payment/CatalogService.php:57-65`, `src/Vpn/InboundSyncService.php:71-97`, `src/Vpn/ConnectionActivityService.php:234-290`). В рассмотренных ветках семантического расхождения, кроме отдельно описанного schema drift, не найдено.

## 9. Безопасные локальные проверки

Результаты изолированных проверок, без production/provider доступа:

| Проверка | Результат | Интерпретация |
|---|---|---|
| Fresh `schema.sqlite.sql`, `PRAGMA integrity_check` | `ok` | Синтаксис и внутренняя структура fresh SQLite корректны |
| Fresh SQLite, orphan insert при `foreign_keys=ON` | `FOREIGN KEY constraint failed` | Fresh FK реально исполняются |
| Fresh SQLite, default `plans.is_active` | `0` | Отличается от MySQL default `1` |
| Fresh SQLite, отрицательный plan | запись принята | DB CHECK отсутствует |
| Upgrade model `0.3.12/13/14` | четыре FK-count равны `0`; orphan/negative rows приняты | Подтверждён drift upgrade/fresh |
| Два device target из `5` | paid orders `2`, итог `6` | Ожидался `7`; подтверждает lost-update модель |
| Два renewal по 30 дней из `2026-09-01` | два target и итог `2026-10-01` | Ожидался `2026-10-31`; подтверждает interleaving модель |

Это SQL-модели тех же read/compute/write последовательностей, а не успешный запуск PHP concurrency suite. До релиза нужны настоящие параллельные тесты на обоих драйверах.

## 10. Отсутствующая информация

- точная версия MySQL/MariaDB, isolation level, `sql_mode` и engine фактических таблиц;
- фактический production schema dump и последовательность применённых обновлений;
- один или несколько app/cron host работают с общей БД;
- доступность `pdo_sqlite`, `pdo_mysql`, PHP 8.2 и результаты `tests/run.php` в release-среде;
- гарантии идемпотентности Crypto Pay/ЮKassa при нескольких разных event IDs для одной оплаты;
- поведение используемой версии 3X-UI при повторе create/update/reset после timeout;
- имеются ли ручные reconciliation-процедуры для `processing`, paid-without-fulfilment и missing referral commission.

## 11. Приоритет исправлений

1. `DB-BL-02`: атомарное применение срока в transaction с order/redemption.
2. `DB-BL-01`: delta/CAS для независимых лимитов, запрет двухполевого stale update.
3. `DB-BL-03`: уникальная связь catalog order → fulfilment/ticket.
4. `DB-INT-01` и `DB-INT-02`: cumulative schema repair и безопасный updater.
5. Durable referral/outbox reconciliation, DB constraints и cross-driver concurrency tests.

## 12. Передать следующему этапу

- Проверить только на локальном fake 3X-UI сценарии timeout-after-success, повтор create client, update limits и traffic reset; установить, поддерживает ли upstream устойчивый idempotency key.
- На авторизованной копии production schema (не на production) сравнить fresh и фактические FK/index/default/type; отдельно найти orphan rows до repair migration.
- В этапе payment/provider audit проверить, могут ли разные валидные webhook event IDs одной оплаты одновременно дойти до downstream completion. Здесь подтверждены только последствия в локальной бизнес-логике.
