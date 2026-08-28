# Security audit Telegram-интеграции VPN Cabinet

Дата: 2026-08-26  
Проверенный checkout: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`  
Метод: статический code review и безопасные локальные проверки исходников. Внешние серверы и production не проверялись. Production-код не изменялся.

## 1. Резюме

Подтверждено 5 проблем безопасности:

| ID | Severity | Кратко |
|---|---|---|
| TG-01 | Medium | Любой участник настроенного support forum, которому разрешено писать в теме, считается оператором без проверки роли |
| TG-02 | High | Ticket topic привязан только по `message_thread_id`, без `chat_id`; после смены форума возможна маршрутизация ответа в чужой тикет |
| TG-03 | Low | Telegram updates не имеют replay/idempotency-защиты по `update_id`/`callback_query.id` |
| TG-04 | Medium | Для входящих сообщений, callback и создания тикетов нет общего application-level rate limit |
| TG-05 | Low | Действия из Telegram-форума не имеют надёжной привязки к сотруднику и не попадают в `audit_log` |

Критических проблем не подтверждено. Подмена ticket/subscription ID внутри callback не дала пути к чужому объекту: пользователь определяется по Telegram `from.id`, а мутации повторно ограничены `user_id` в запросах/сервисах. Webhook fail-closed проверяет secret header; CAPTCHA привязана к внутреннему пользователю и случайному challenge; обязательная подписка сверяется через Telegram Bot API, а не по данным update.

Runtime-ограничение: локальный PHP отсутствует (`zsh:1: command not found: php`), поэтому `tests/run.php`, HTTP-конкурентность и реальные Telegram retry/failure сценарии не запускались. Статически подтверждённые дефекты ниже основаны на однозначных ветках кода и структуре БД; зависящие от конкурентного тайминга сценарии оставлены в разделе потенциальных рисков.

## 2. Границы и карта поверхности

README не использовался как доказательство реализации. Предыдущие отчёты из `/audit/` не читались.

### 2.1. Точки входа и UI

| Поверхность | Реализация | Маршрут / UI | Данные |
|---|---|---|---|
| Telegram webhook | `WebhookController::telegram()` — `src/Http/WebhookController.php:22-38`; dispatch в `BotService::handle()` — `src/Telegram/BotService.php:56-84` | `POST /webhooks/telegram` — `public/index.php:142` | Telegram update |
| Telegram login link | `UserService::createLoginLink()`/`consumeLoginToken()` — `src/Domain/UserService.php:161-182`; `WebController::telegramLogin()` — `src/Http/WebController.php:84-92` | `GET /auth/tg/{token}` — `public/index.php:119` | `login_tokens` |
| Привязка Telegram к email-профилю | `UserService::createTelegramLink()`/`consumeTelegramLink()` — `src/Domain/UserService.php:85-159` | deep link `/start link_{token}` — `src/Telegram/BotService.php:133-143`; UI кабинета формирует link | `telegram_link_tokens`, `users` |
| Ticket bridge | `BotService::handlePrivateMessage()`/`handleForumMessage()` — `src/Telegram/BotService.php:126-281,488-515`; `TicketService` — `src/Domain/TicketService.php:24-238` | `/support*` — `public/index.php:135-139`; `/admin/tickets*` — `public/index.php:179-183`; UI `views/support/*`, `views/admin/tickets/*` | `tickets`, `ticket_messages`, `ticket_message_replies`, `ticket_read_state` |
| CAPTCHA / подписка | `BotAccessGate::ensure()`/`answerCaptcha()` — `src/Telegram/BotAccessGate.php:37-135` | callback `gate:captcha:*`, `gate:check` — `src/Telegram/BotService.php:295-315`; UI `views/admin/bot-settings.php:34-40` | `bot_access_checks` |
| Bot state | `UserService::setState()`/`stateData()` — `src/Domain/UserService.php:60-69`; обработка — `src/Telegram/BotService.php:181-278` | private messages/callback | `users.bot_state`, `users.bot_state_data` — `database/schema.sql:63-81` |
| Broadcasts | `BroadcastService::createAndQueue()`/`processBatch()` — `src/Domain/BroadcastService.php:23-198` | `GET/POST /admin/broadcasts` — `public/index.php:216-217`; UI `views/admin/broadcasts.php` | `broadcasts`, `broadcast_deliveries`, `jobs` |
| Forum configuration | `BotService::rememberSupportForum()` — `src/Telegram/BotService.php:86-124`; `AdminController::saveBotSettings()`/`confirmSupportForum()` — `src/Http/AdminController.php:2019-2068,2407-2443` | `/admin/bot-settings*` — `public/index.php:233-235`; UI `views/admin/bot-settings.php:21-42` | `system_settings` |

### 2.2. Trust boundaries

1. Internet → `/webhooks/telegram`: доверие появляется только после сравнения secret header.
2. Telegram update → `users.telegram_id`: `from.id` считается идентичностью пользователя после webhook authentication.
3. Private chat → кабинет/платежи/tickets: callback и `bot_state` выбирают действие, но объекты должны повторно проверяться по `user_id`.
4. Telegram support forum → операторские действия: текущая реализация доверяет самому факту публикации в настроенном forum/topic; это источник TG-01 и TG-05.
5. Cabinet admins → bot settings/broadcasts: HTTP session, section authorization и CSRF.
6. Приложение → Telegram Bot API: bot token находится в URL API-вызова; ответы/ошибки обрабатывает `TelegramApi::call()`.

## 3. Позитивные контроли

### Webhook secret и spoofed updates

- `WebhookController::telegram()` читает `X-Telegram-Bot-Api-Secret-Token`, требует непустой expected secret и сравнивает через `hash_equals`; иначе 403: `src/Http/WebhookController.php:24-28`.
- `TelegramApi::setWebhook()` передаёт `secret_token` и ограничивает `allowed_updates`: `src/Telegram/TelegramApi.php:222-229`.
- Admin save создаёт `Id::token(32)`, если сохранённого secret нет, и только владелец может менять bot settings: `src/Http/AdminController.php:2019-2028,2052-2059`; CSPRNG в `src/Core/Id.php:23-25`.
- Пустой secret не приводит к fail-open. Отдельный CLI дополнительно требует минимум 16 символов: `bin/set-telegram-webhook.php:13-19`.

Вывод: произвольный внешний запрос без secret не может подменить Telegram user ID/callback. Фактическая энтропия и конфиденциальность текущего production secret не проверялись.

### Telegram user ID и callback authorization

- `UserService::upsertTelegram()` требует положительный `from.id` и использует уникальный `users.telegram_id`: `src/Domain/UserService.php:19-46`; схема — `database/schema.sql:63-81`.
- Callback всегда заново получает текущего пользователя из `callback.from`: `src/Telegram/BotService.php:283-289`. Контекст редактирования сообщения принимается только для private chat этого же Telegram ID: `src/Telegram/BotService.php:678-686`.
- Чужой ticket нельзя открыть/закрыть callback-ом: обязательна проверка `ticket.user_id === user.id`: `src/Telegram/BotService.php:439-469`.
- В состоянии ответа ticket дополнительно проверяется owner и статус: `src/Telegram/BotService.php:265-278`.
- Продление, device upgrade и traffic addon получают subscription только с `s.user_id=?`: `src/Payment/SubscriptionRenewalService.php:30-38`; `src/Payment/DeviceUpgradeService.php:30-36`; `src/Payment/TrafficAddonService.php:36-44`.
- Просмотр/удаление устройств также ограничены владельцем: `src/Telegram/BotService.php:1028-1068`.
- Подмена plan/period callback не меняет цену из клиента: active plan и period повторно читаются из БД в `PaymentService::createOrder()` и `PlanPeriodService::resolve()`: `src/Payment/PaymentService.php:32-52`; `src/Payment/PlanPeriodService.php:31-47`.
- Promo extension проверяет и пользователя, и тариф выбранной subscription: `src/Domain/PromoCodeService.php:103-139`; уникальность активации обеспечивается PK `(promo_code,user_id)` — `database/schema.sql:684-697`.
- Прямых admin actions в callback dispatch нет: список ветвей находится в `src/Telegram/BotService.php:320-480`. Исключение — operator actions через support forum, описанные в TG-01.

### CAPTCHA и обязательная подписка

- Challenge создаётся через `random_int`/`random_bytes`, живёт 10 минут, token и HMAC включают внутренний `user_id`: `src/Telegram/BotAccessGate.php:289-335`.
- Старый/чужой token отклоняется через `hash_equals`; после успеха challenge очищается: `src/Telegram/BotAccessGate.php:94-121`.
- Есть 5 попыток и 5-минутная блокировка: `src/Telegram/BotAccessGate.php:20-23,123-134`.
- Состав gate хешируется; изменение конфигурации сбрасывает ранее пройденные проверки: `src/Telegram/BotAccessGate.php:208-245`.
- Статус канала не берётся из callback/update: вызывается `getChatMember`, принимаются только `creator`, `administrator`, `member` или active `restricted`: `src/Telegram/BotAccessGate.php:350-363`; API wrapper — `src/Telegram/TelegramApi.php:237-240`.
- Ошибка Bot API приводит к deny, а не к fail-open: `src/Telegram/BotAccessGate.php:57-75`.
- Join URL ограничен HTTPS-доменами Telegram, channel ID/username валидируется, максимум 5 каналов: `src/Telegram/BotAccessGate.php:143-187`.
- Успешная membership-проверка кэшируется 300 секунд: `src/Telegram/BotAccessGate.php:23,380-395`.

### Telegram login links и секреты

- Cabinet login token: 32 random bytes, в БД только SHA-256, срок 10 минут, `FOR UPDATE`, `used_at`: `src/Domain/UserService.php:161-182`; таблица `login_tokens` — `database/schema.sql:540-549`.
- Telegram linking token: 24 random bytes, в БД только hash, 15 минут, single-use, блокировки и проверка, что Telegram не занят другим профилем: `src/Domain/UserService.php:85-159`; таблица — `database/schema.sql:551-559`.
- Bot token и webhook secret отмечены как secret settings и хранятся через AES-256-GCM: `src/Core/SettingsService.php:40-43,111-135`; `src/Core/Crypto.php:11-60`.
- Admin UI не возвращает token в value, а показывает password field «оставьте пустым»: `views/admin/bot-settings.php:30-32`.
- Update packaging исключает `.env`/`storage`; пример Nginx использует document root `public` и запрещает `.env`/`.log`: `src/Update/UpdateService.php:18`; `deploy/nginx-vpn-cabinet.conf:1-14`.

### HTML, links, media и broadcasts

- Telegram output использует `parse_mode=HTML`: `src/Telegram/TelegramApi.php:60-78,94-104`.
- Ticket text из кабинета/пользователя экранируется перед отправкой в forum/Telegram: `src/Domain/TicketService.php:68-73,111-121,165-171,184-190`; helper — `src/Domain/TicketService.php:458-461`.
- FAQ, instructions, plan/user data проходят `BotService::e()`: например `src/Telegram/BotService.php:1202-1205,1259-1269`; helper — `src/Telegram/BotService.php:1292-1295`.
- Broadcast title/message HTML-экранируются: `src/Domain/BroadcastService.php:140-147,408-417`.
- Broadcast upload проверяет `is_uploaded_file`, MIME allowlist JPG/PNG/WEBP/MP4, размеры 10/50 МБ, случайное имя: `src/Domain/BroadcastService.php:364-405`; public media route имеет строгий filename regex и `nosniff` установлен глобально: `src/Http/WebController.php:339-357`; `public/index.php:17-20`.
- Broadcast creation требует admin session + CSRF; router относит `/admin/broadcasts` к permission section `content`: `src/Http/AdminController.php:1490-1551`; `public/index.php:81-104,216-217`.
- Delivery имеет unique `(broadcast_id,user_id)`: `database/schema.sql:630-645`.

## 4. Подтверждённые уязвимости

### TG-01 — У сообщений и команд support forum нет проверки роли отправителя

- **Severity:** Medium
- **CWE:** CWE-862 — Missing Authorization
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:** `src/Telegram/BotService.php:80-83,488-515`; `src/Domain/TicketService.php:125-177,200-238`; `database/schema.sql:3-21,467-525`.
- **Условия эксплуатации:** атакующий или лишний участник состоит в настроенной Telegram supergroup и имеет право писать в ticket topic. Знать webhook secret или bot token не требуется: update легитимно поступит от Telegram.
- **Последствия:** участник может отправить пользователю текст, ссылку или media от имени поддержки; выполнить `/tpl код`; закрыть ticket через `/close`; изменить ticket status; провести социальную инженерию/фишинг. Действие не ограничено admin account или разрешением `support`.
- **Доказательство из кода:** `BotService::handle()` проверяет только совпадение `chat.id` с `telegram.support_forum_id` и наличие `message_thread_id` (`80-83`). `handleForumMessage()` исключает лишь bot-сообщения/topic-created, затем без проверки `message.from.id`, `getChatMember`, allowlist или связи с `admins` выполняет `/close` (`499-501`), `/tpl` (`503-512`) или `TicketService::addOperatorMessage()` (`514`). Последний вставляет `sender_type="operator"` и копирует исходное forum message пользователю (`src/Domain/TicketService.php:139-176`). В `admins` нет Telegram ID (`database/schema.sql:3-13`).
- **Безопасный способ проверки:** на локальной SQLite БД и fake `TelegramApi` создать ticket с `forum_topic_id`, установить test `support_forum_id`, вызвать `BotService::handle()` с supergroup message от произвольного non-bot `from.id`. Проверить появление `ticket_messages.sender_type="operator"`, смену статуса и вызов `copyMessage`; для `/close` — статус `closed`. Не обращаться к Telegram API.
- **Исправление:** завести явное сопоставление `admin_id ↔ telegram_user_id` либо отдельный allowlist сотрудников; перед любым forum action проверять active admin и section permission `support`. Дополнительно проверять membership role (`administrator`/`creator`) через Bot API, но не использовать её как единственный контроль, если обычные group admins не все являются сотрудниками поддержки. Fail closed при невозможности проверки.
- **Regression test:** обычный forum member не может reply/`/tpl`/`/close`; отключённый сотрудник и сотрудник без `support` получают отказ; разрешённый сотрудник создаёт operator message с `admin_id` и может закрыть ticket.

### TG-02 — Forum topic ID не scoped по chat ID

- **Severity:** High
- **CWE:** CWE-639 — Authorization Bypass Through User-Controlled Key
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:** `src/Telegram/BotService.php:80-83,488-515`; `src/Domain/TicketService.php:57-77,247-251`; `database/schema.sql:467-500`; `src/Http/AdminController.php:2019-2068,2407-2443`.
- **Условия эксплуатации:** владелец меняет Telegram support forum (в UI это разрешено); в новой supergroup появляется `message_thread_id`, совпадающий с topic ID старого ticket. Telegram thread identifier имеет область уникальности внутри chat ([официальная документация TDLib](https://core.telegram.org/tdlib/docs/classtd_1_1td__api_1_1message_thread_info.html)), но код рассматривает его как глобальный. Схема допускает дубликаты.
- **Последствия:** ответ/файл из новой темы может уйти пользователю старого или другого ticket; `/close` может закрыть не тот ticket; сообщение сохранится в неверном диалоге кабинета. Это даёт cross-user disclosure и нарушение целостности support history.
- **Доказательство из кода:** при создании ticket сохраняется только `tickets.forum_topic_id` (`src/Domain/TicketService.php:57-73`). `BotService` отдельно проверяет, что update пришёл из текущего configured forum (`80-83`), но затем передаёт в поиск только `$topicId` (`493-495`). `TicketService::findByTopic()` выполняет `WHERE forum_topic_id=?` без `chat_id` (`247-251`). В таблице `tickets` есть только неуникальный index `idx_tickets_forum_topic`, колонки forum chat ID нет (`database/schema.sql:467-483`). Bot settings позволяют owner вручную изменить forum ID или подтвердить новый (`src/Http/AdminController.php:2021-2041,2407-2438`).
- **Безопасный способ проверки:** в локальной БД создать два ticket с одинаковым `forum_topic_id`, но смоделировать старый и новый forum; установить новый `Config::set('telegram.support_forum_id', ...)`; вызвать fake forum message. Текущий код выберет одну из строк только по topic ID и может доставить сообщение неправильному user.
- **Исправление:** добавить `forum_chat_id` в `tickets`; хранить `(forum_chat_id, forum_topic_id)` при `createForumTopic`; искать ticket по обоим значениям; ввести unique constraint на пару для ненулевых значений (с учётом SQLite/MySQL); при смене forum не переиспользовать старые mappings. Для существующих записей выполнить безопасную миграцию/явно пометить legacy forum ID.
- **Regression test:** два ticket с одинаковым thread ID в разных forum chats маршрутизируются строго по composite key; update из неизвестного chat не меняет ticket; смена support forum не оживляет legacy mapping.

### TG-03 — Нет replay/idempotency-защиты для Telegram updates

- **Severity:** Low
- **CWE:** CWE-294 — Authentication Bypass by Capture-replay
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:** `src/Http/WebhookController.php:22-38`; `src/Telegram/BotService.php:56-84,283-486,488-515`; `src/Domain/TicketService.php:80-177`; `database/schema.sql:485-500,576-584`.
- **Условия эксплуатации:** один и тот же валидный update повторно доставлен после неоднозначного сетевого/процессного сбоя либо воспроизведён субъектом, получившим доступ к валидному webhook request. Secret проверяется, но freshness/idempotency — нет.
- **Последствия:** duplicate user/operator messages, повторная отправка ответа клиенту, повторное создание payment/order/login-link операций и лишние Telegram/API/DB side effects. Некоторые downstream операции имеют собственную идемпотентность (free plan, promo, completion платежа), но ticket message insert её не имеет.
- **Доказательство из кода:** controller читает `update_id` только для error log и всегда напрямую вызывает `BotService::handle()` (`src/Http/WebhookController.php:29-38`). В `BotService` нет проверки `update_id` или `callback_query.id`. `TicketService::addUserMessage()`/`addOperatorMessage()` всегда вставляют новую строку (`src/Domain/TicketService.php:94-104,139-151`). `ticket_messages.telegram_message_id/forum_message_id` не unique (`database/schema.sql:485-500`). Общая таблица `webhook_events` существует, но Telegram path её не использует (`database/schema.sql:576-584`). Поиск по коду показывает `update_id` в Telegram path только в error log.
- **Безопасный способ проверки:** локально дважды передать один и тот же update array с одинаковыми `update_id`, `message_id` и fake API в `BotService::handle()`; проверить две строки/два outbound вызова. Для HTTP regression использовать два одинаковых POST с test secret против локального экземпляра.
- **Исправление:** в начале webhook transactionally регистрировать `provider=telegram`, `event_key=update_id` в unique store; duplicate сразу отвечать 200 без side effects. Для callback дополнительно допустима unique фиксация `callback_query.id`; для message bridge полезны unique composite keys по transport chat/message. Не помечать событие окончательно processed до безопасной точки; предусмотреть статус failed/retry.
- **Regression test:** одинаковый update обрабатывается один раз; разные update ID проходят; crash/retry после принятия не дублирует ticket/operator message; duplicate получает успешный idempotent response.

### TG-04 — Нет общего throttling входящих Telegram-действий

- **Severity:** Medium
- **CWE:** CWE-770 — Allocation of Resources Without Limits or Throttling
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:** `src/Telegram/BotService.php:126-486`; `src/Domain/TicketService.php:24-77,80-123`; `src/Domain/UserService.php:19-46`; `src/Domain/BroadcastService.php:117-198`; `deploy/nginx-vpn-cabinet.conf:1-14`.
- **Условия эксплуатации:** любой unblocked Telegram user, прошедший gate (если он включён), быстро отправляет private messages/callback. По умолчанию CAPTCHA и subscription gate выключены в `config/app.php:35-37`; даже после прохождения gate per-user request budget отсутствует.
- **Последствия:** неограниченные DB writes в `users`, tickets/messages; массовое создание forum topics; outbound Telegram/provider запросы и payment rows через повторные callback; исчерпание PHP workers/DB/storage, Telegram flood limit и деградация поддержки. Invalid-secret flood также не ограничен на уровне предоставленного Nginx-конфига.
- **Доказательство из кода:** каждый private message/callback вызывает `upsertTelegram()` с INSERT/UPDATE (`src/Domain/UserService.php:19-45`; `src/Telegram/BotService.php:126-145,283-289`). `BotService` dispatch не имеет token bucket/cooldown/counter (`src/Telegram/BotService.php:126-486`). `TicketService::create()` ограничивает только длину, но не частоту/число открытых tickets (`24-38`), после чего может создать forum topic (`57-73`). Rate limit внутри `BotAccessGate` относится только к неверным CAPTCHA answers. Пример Nginx содержит body limit/try_files/deny rules, но не `limit_req` (`deploy/nginx-vpn-cabinet.conf:1-14`).
- **Безопасный способ проверки:** локальный fake API + test DB: один user последовательно создаёт N tickets/отправляет N callback за короткое виртуальное окно; текущий код не возвращает application-level deny/429 и сохраняет все side effects. Отдельно нагрузку на реальный Telegram не генерировать.
- **Исправление:** добавить DB/Redis-backed quotas как минимум per Telegram ID и action: общие updates, callback, ticket creation, ticket messages, login/password links, payment creation; отдельный IP limit для webhook endpoint на reverse proxy. Ограничить число открытых tickets и topic creation. Возвращать понятный callback answer, логировать агрегированный rate-limit event без payload.
- **Regression test:** запросы в пределах окна проходят; превышение не создаёт DB/API side effect; разные пользователи имеют отдельные buckets; окно восстанавливается; параллельные запросы не обходят атомарный counter.

### TG-05 — Forum actions не имеют application audit actor

- **Severity:** Low
- **CWE:** CWE-778 — Insufficient Logging
- **OWASP:** A09:2021 — Security Logging and Monitoring Failures
- **Затронутые файлы:** `src/Telegram/BotService.php:488-515`; `src/Domain/TicketService.php:125-177,200-238`; `database/schema.sql:485-500,586-599`.
- **Условия эксплуатации:** любой ответ, `/tpl` или `/close` выполняется через Telegram support forum.
- **Последствия:** по БД приложения нельзя установить Telegram actor; расследование злоупотребления/ошибочной команды зависит от сохранности истории Telegram. Это особенно существенно вместе с TG-01.
- **Доказательство из кода:** `handleForumMessage()` не извлекает/сохраняет `message.from.id` как сотрудника и вызывает `addOperatorMessage($ticket, ..., null, $message)` (`src/Telegram/BotService.php:503-515`). В `ticket_messages` сохраняются `admin_id`, `forum_message_id`, но нет Telegram actor ID (`database/schema.sql:485-500`); переданный `admin_id` остаётся `NULL` (`src/Domain/TicketService.php:143-147`). `/close` вызывает `close($ticket)` без admin ID (`src/Telegram/BotService.php:499-501`). В отличие от web-admin close, здесь нет записи через `AdminController::audit()`; таблица `audit_log` существует (`database/schema.sql:586-599`).
- **Безопасный способ проверки:** локально обработать forum reply/`/close`, затем проверить `ticket_messages.admin_id IS NULL` и отсутствие соответствующей строки `audit_log`.
- **Исправление:** как часть TG-01 сопоставить Telegram actor с active admin, сохранять `admin_id`, исходный Telegram user ID/username snapshot и audit event (`ticket.reply.telegram`, `ticket.close.telegram`, `ticket.template.telegram`) с ticket ID/forum chat/topic/message IDs. Не логировать body, token или полный callback payload.
- **Regression test:** каждое разрешённое forum action имеет active `admin_id` и audit row; отказ неизвестному actor тоже агрегированно логируется; message body/media/token не попадают в security log.

## 5. Потенциальные риски (не подтверждены как эксплуатируемые в текущей среде)

### RISK-01 — Race при CAPTCHA callback

`BotAccessGate::answerCaptcha()` читает challenge и затем отдельным UPDATE отмечает success/failed без transaction, `FOR UPDATE` или atomic compare-and-set: `src/Telegram/BotAccessGate.php:94-134`. При параллельной отправке четырёх вариантов один запрос знает правильный индекс по определению; все могут прочитать один ещё действующий token. Фактическая обходимость зависит от конкурентной доставки Telegram/web server/DB и не проверена без PHP runtime. Нужен локальный parallel regression test; исправление — атомарно consume challenge по `(user_id, token, captcha_passed_at IS NULL)` под lock.

### RISK-02 — Bearer login links в URL

Cabinet login token корректно random/hashed/single-use/10-minute, но передаётся в path GET `GET /auth/tg/{token}` (`src/Domain/UserService.php:161-182`, `public/index.php:119`). Компрометация URL через production access/error/APM/browser history даст вход в течение окна. Текущая конфигурация proxy/log redaction неизвестна. Глобальная `Referrer-Policy: strict-origin-when-cross-origin` (`public/index.php:17-20`) снижает cross-origin leakage, но не заменяет `no-store`/redaction. Рекомендация: `Referrer-Policy: no-referrer`, `Cache-Control: no-store` на magic-link route, редактирование token в access/APM logs, инвалидировать прежние unused tokens пользователя при выдаче нового.

### RISK-03 — Legacy/ручной webhook secret может быть слабым

Admin UI генерирует сильный secret и CLI требует 16 символов, но `WebhookController` принимает любой непустой expected value (`src/Http/WebhookController.php:24-28`), а admin save сохраняет любое ранее существующее непустое значение без проверки длины (`src/Http/AdminController.php:2023-2028`). Фактический secret не читался и не должен выводиться в аудит. Нужно enforce minimum/format и rotation независимо от способа конфигурации.

### RISK-04 — Forum candidate можно перезаписывать командой `/forumid`

Любой non-bot sender в forum, где присутствует бот, может вызвать `/forumid`, после чего `rememberSupportForum()` записывает detected settings (`src/Telegram/BotService.php:75-78,100-124`). Активный `support_forum_id` меняет только owner, а confirm повторно вызывает `getChat` (`src/Http/AdminController.php:2407-2438`), поэтому прямой authorization bypass не подтверждён. Следует принимать discovery только из `my_chat_member` о самом боте либо требовать group admin/owner для `/forumid` и показывать Telegram actor в UI.

### RISK-05 — `bot_state` не имеет TTL/nonce

`users.bot_state` и JSON data не содержат created/expires/version (`database/schema.sql:63-81`; `src/Domain/UserService.php:60-69`). Большинство callback заново проверяют ownership/price, а `/start`, `/menu`, `/cancel` очищают state, поэтому cross-user action не подтверждён. Долгоживущее/stale state может вызвать неожиданную операцию после позднего сообщения. Добавить state expiry и одноразовый action nonce, особенно для payment/email/promo flows.

### RISK-06 — Telegram API failures подтверждаются 200 и могут терять updates

`WebhookController::telegram()` ловит любую ошибку BotService, логирует её и всё равно отвечает `{"ok":true}` (`src/Http/WebhookController.php:33-38`). Это предотвращает retry storm, но без собственной durable queue/idempotency означает потерю update при transient DB/API error. Broadcast retry считает retryable только ошибку с `429`/`retry after`, не сохраняет `parameters.retry_after` и планирует следующую job через фиксированные 2 секунды (`src/Domain/BroadcastService.php:160-197`; `src/Telegram/TelegramApi.php:36-41`). Это операционный/availability риск, не подтверждённая уязвимость. Рекомендуется durable inbox по TG-03, явные retry classes и уважение `retry_after`.

### RISK-07 — Membership cache оставляет доступ до 5 минут после выхода

После успешного `getChatMember` gate доверяет `subscription_passed_at` 300 секунд (`src/Telegram/BotAccessGate.php:23,53-55,380-395`). Это не forged state: запись создаёт сервер после Bot API. Если политика требует немедленного отзыва, TTL нужно уменьшить или проверять перед high-value actions.

## 6. Hardening-рекомендации

1. **Redact callback data.** `BotService` пишет полный `$data` при callback failure (`src/Telegram/BotService.php:482-484`), включая promo code из `promo:code:*` (`src/Domain/BroadcastService.php:304-310`). Логировать только action type, hash/last digits entity ID и actor ID; не promo/CAPTCHA token.
2. **Валидировать Telegram HTML templates.** `BotTextService::save()` ограничивает длину, но не Telegram HTML grammar (`src/Domain/BotTextService.php:187-215`). Это owner/content-admin input, не user injection, однако malformed tags ломают delivery, а `<a>` позволяет намеренно создавать маскированные ссылки. Добавить preview/test send, allowlist Telegram tags/attributes и явное предупреждение о ссылках.
3. **Усилить URL policy.** Broadcast допускает `http` и `https` (`src/Domain/BroadcastService.php:245-251`), BotMenu проверяет лишь `FILTER_VALIDATE_URL` без scheme allowlist (`src/Domain/BotMenuService.php:76-105`). Для пользовательских сообщений предпочтительно требовать HTTPS и показывать hostname в UI; при необходимости разрешить только `https`/`tg` по явной политике.
4. **Media policy для support.** User media пересылается/копируется средствами Telegram без local MIME/AV (`src/Domain/TicketService.php:389-397`); forum media копируется пользователю (`src/Domain/TicketService.php:154-163`). После исправления TG-01 это допустимая trust-модель, но для чувствительной поддержки стоит ограничить разрешённые media types и предупреждать о document/executable links.
5. **Управление bot token/secret.** Поддержать rotation с повторным `setWebhook`, проверять HTTPS cabinet URL, не выводить API URL с token в exception/APM, ограничить permissions/retention `storage/logs`. Код не включает token в свои log contexts; production collector и web-server logs не проверены.
6. **Webhook edge controls.** Ограничить request body размером, `limit_req` для invalid/valid traffic, timeouts и отдельный access-log format с redaction. Не использовать IP allowlist как единственную authentication меру — secret header остаётся обязательным.
7. **Broadcast failure controls.** Claim/lock delivery rows перед отправкой, уважать Telegram `retry_after`, ввести exponential backoff/jitter, отдельный глобальный outbound rate limiter и безопасную cancel/pause процедуру. Текущий unique delivery защищает только от двух строк, но не доказывает отсутствие конкурентной двойной отправки.
8. **Свести action authorization в один слой.** Callback regex — только parser; каждый high-value action должен продолжать делать server-side owner/status/price check, как уже реализовано для tickets/subscriptions. Добавить единый policy helper и негативные tests для каждого callback family.

## 7. Ответы на обязательные сценарии

| Сценарий | Результат | Доказательство |
|---|---|---|
| Пользователь воздействует на чужой ticket через `ticket:{id}` / `ticket:close:{id}` | **Не подтверждено** | owner check `ticket.user_id === user.id`: `src/Telegram/BotService.php:439-469` |
| Пользователь отвечает в чужой ticket через свой `bot_state` | **Не подтверждено** | state ticket повторно проверяется по `user_id`: `src/Telegram/BotService.php:265-278` |
| Callback другого пользователя пересылается/копируется | **Не даёт его полномочий** | действие выполняется от `callback.from.id`; editing context ограничен своим private chat: `src/Telegram/BotService.php:283-289,678-686` |
| Изменить subscription ID в renew/upgrade/traffic/device callback | **Не подтверждено** | downstream SQL содержит `s.user_id=?`: `SubscriptionRenewalService.php:30-38`, `DeviceUpgradeService.php:30-36`, `TrafficAddonService.php:36-44`; delete device — `BotService.php:1060-1068` |
| Изменить plan/period ID/цену в callback | **Цена не доверяется callback** | active plan/period читаются из БД: `PaymentService.php:32-52`; `PlanPeriodService.php:31-47` |
| Выполнить admin action private callback-ом | **Не подтверждено** | private callback dispatch не содержит admin branches: `src/Telegram/BotService.php:320-480` |
| Выполнить operator action из support forum | **Подтверждено: TG-01** | нет sender authorization: `src/Telegram/BotService.php:488-515` |
| Forged channel membership через callback/update | **Не подтверждено** | membership берётся через `getChatMember`: `src/Telegram/BotAccessGate.php:350-363` |
| HTML/Markdown injection user ticket text | **Не подтверждено для текстового пути** | HTML escaping перед `sendMessage`: `src/Domain/TicketService.php:68-73,111-121,165-171` |
| Malicious link/media от участника forum к клиенту | **Подтверждено как последствие TG-01** | исходное forum message копируется пользователю: `src/Domain/TicketService.php:154-163` |
| Broadcast без admin session/CSRF | **Не подтверждено** | router admin gate + CSRF: `public/index.php:81-104,216-217`; `src/Http/AdminController.php:1490-1494` |
| Утечка bot token из проверенного application log path | **Не подтверждено** | собственные log contexts не содержат token; settings encrypted. Production proxy/APM/permissions не проверены |

## 8. Проверки и test gaps

### Выполнено

- Полностью прочитаны `src/Telegram/BotService.php`, `BotAccessGate.php`, `TelegramApi.php`, `TicketService.php`, `BroadcastService.php` и связанные controller/service/schema/UI paths.
- Поиск использования `update_id`, `callback_query_id`, forum mapping, rate limit и token settings по `src`, `database`, `deploy`, `tests`.
- Проверены негативные owner predicates для всех callback, содержащих ticket/subscription/device IDs.
- Проверено, что `audit/11-telegram-security.md` до начала работы отсутствовал; другие `/audit/` файлы не открывались.

### Не выполнено

- `php tests/run.php`: PHP отсутствует (`zsh:1: command not found: php`).
- Локальный HTTP webhook test, parallel CAPTCHA/replay test, DB concurrency test.
- Реальный Telegram API, production webhook configuration, group membership/permissions, reverse proxy rate limits, log collector/retention/ACL.
- Внешние серверы намеренно не проверялись.

Существующие тесты подтверждают обычный gate flow и membership refresh (`tests/run.php:1569-1651`) и owner happy-path ticket close callback (`tests/run.php:1731-1774`), но не покрывают foreign-user callbacks, forum sender authorization, forum switch/topic collision, replay, throttling, concurrent CAPTCHA или forum audit actor.

## 9. Отсутствие информации

1. Фактическая длина/rotation age webhook secret и bot token; секреты намеренно не читались и не выводились.
2. Кто имеет membership/post/topic permissions в production support forum и является ли группа строго staff-only.
3. Менялся ли support forum ранее и какие legacy topic IDs существуют.
4. Настройки Telegram webhook (`max_connections`, delivery history), production Nginx/WAF rate limits и body limits.
5. Права/retention/экспорт `storage/logs/app.log`, PHP error log и reverse-proxy/APM logs.
6. Фактическое поведение MySQL/SQLite при конкурентных callback/update без runtime test.

## 10. Передать следующему этапу

- **Потенциальный риск вне Telegram-этапа:** `Auth::canAdmin()` разрешает operator без строк в `admin_permissions` во всех разделах, кроме `staff` (`src/Core/Auth.php:61-77`). Это влияет в том числе на `content`/broadcasts, но требует отдельного authorization/RBAC-аудита и не классифицируется здесь как подтверждённая Telegram-уязвимость.
- **Потенциальный риск вне Telegram-этапа:** проверить durable job claiming/concurrency в `JobWorker` для исключения двойной broadcast delivery. В текущем этапе просмотрен только Telegram-facing `BroadcastService`.

## 11. Приоритет исправлений

1. P0: TG-02 — composite `(forum_chat_id, forum_topic_id)` и безопасная migration legacy mappings.
2. P0: TG-01 + TG-05 — явная staff authorization и actor audit для forum replies/`/tpl`/`/close`.
3. P1: TG-03 — durable Telegram inbox/deduplication.
4. P1: TG-04 — atomic per-user/per-action throttling и edge rate limits.
5. P2: локальные concurrent regression tests для CAPTCHA, Telegram retry и broadcast failures; hardening links/log redaction/login tokens.
