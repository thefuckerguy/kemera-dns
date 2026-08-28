# 05. Authorization / Access Control / IDOR

Дата аудита: 2026-08-26  
Проверенная версия: `0.3.42` (`VERSION:1`)  
Объект проверки: все 145 уникальных маршрутов, зарегистрированных в `public/index.php`, четыре повторные регистрации `/s/*` для отдельного subscription-host, а также установочная ветка `GET/POST /install`.

## Границы и методика

- README не использовался как доказательство реализации.
- Предыдущие файлы `audit/*` не читались.
- Проверены `public/index.php`, `Router`, `Auth`, все вызываемые HTTP-контроллеры, сервисы ownership, таблицы БД и применимый UI.
- Проверка была read-only относительно production-кода. Изменён только этот отчёт.
- Внешние серверы не проверялись. Локальный HTTP security-test не запускался: в текущем окружении нет `php`/`php8.2`, а готовый локальный экземпляр приложения не был поднят. Подтверждённые выводы ниже основаны на достижимом потоке выполнения в коде; для каждой находки приведена безопасная локальная проверка.
- Контрольные SHA-256 основных проверенных файлов:
  - `public/index.php`: `f6409f5fd2180ef5434bc4cb1576c1ea2e2b926c0ee7ee64be75a61559ba3826`
  - `src/Core/Auth.php`: `24d82207087d9fdd2760aa427035bc30d5273d03caf888fd9eeb4e4c0775a59f`
  - `src/Core/Router.php`: `f1022a0b215a63f4267c0e6e852823ca1d68f6b1c2b55e814c4090aa4b18e9e0`
  - `src/Http/WebController.php`: `f54c4a0e6a011b6962a0ee7b0ea1501eac1b9746d7a6585362a20b534c70b7f2`
  - `src/Http/AdminController.php`: `e96b35a7fbf9c63caced632c252b9d88ab0c5c244071f05e7366d1fc1e1c849d`
  - `src/Http/SubscriptionController.php`: `9a7d55b6a1d85124a38d6cb898004ce0b21b9e44a9c04461eeefaf1ba68908b4`

OWASP-категория в находках указана по OWASP Top 10 2021.

## Итог

Подтверждены две проблемы access control:

| ID | Severity | Кратко |
|---|---|---|
| AUTHZ-001 | High | RBAC и разделение admin/cabinet host обходятся percent-encoded путём, потому что guard и Router используют разные представления URL |
| AUTHZ-002 | High | `Auth::canAdmin()` работает fail-open: оператор без строк `admin_permissions` получает все разделы, кроме `staff` |

Не найдено подтверждённого пользовательского IDOR в штатных `/cabinet/*`, `/checkout/*` и `/support/*`: объектные запросы связаны с `Auth::requireUser()` и `user_id`. В `/s/*` используется отдельная capability-модель по секретному токену; числовой `deviceId` дополнительно ограничен найденной подпиской.

## Архитектура авторизации, подтверждённая кодом

### Пользователь

- Идентификатор сессии берётся из `$_SESSION['user_id']`; пользователь повторно загружается из `users` с условием `is_blocked=0`: `Auth::user()`, `src/Core/Auth.php:11-21`.
- `Auth::requireUser()` перенаправляет неаутентифицированного пользователя на `/login`: `src/Core/Auth.php:23-31`.
- Таблица владельцев: `users` (`database/schema.sql:63`); основные дочерние объекты содержат `user_id`: `orders` (`:256`), `subscriptions` (`:345`), `tickets` (`:467`), addon/renewal/catalog orders (`:731`, `:752`, `:788`, `:827`).

### Администратор и staff

- Сессия администратора — `$_SESSION['admin_id']`; активность перепроверяется по `admins.id` и `is_active=1`: `src/Core/Auth.php:40-59`.
- Роли БД: `owner` и `operator`; permissions хранятся как пары `(admin_id, section_key)` в `admin_permissions`: `database/schema.sql:3-21`.
- Девять секций определены в `AdminController::STAFF_SECTIONS`: `dashboard`, `users`, `payments`, `vpn`, `support`, `content`, `marketing`, `system`, `staff` (`src/Http/AdminController.php:47-57`).
- Section gate находится только во front controller и вычисляется по префиксу URL: `public/index.php:81-105`. Поиск по проекту не выявил вызовов `Auth::canAdmin()` внутри методов `AdminController`; методы обычно вызывают только `Auth::requireAdmin()`.
- `owner` получает все секции: `src/Core/Auth.php:67-69`.
- UI скрывает разделы по `Auth::canAdmin()`: `views/layouts/admin.php:73-135`. Это не самостоятельная защита; серверный gate находится в `public/index.php`.

### Ownership

- Пользовательские объекты должны иметь `user_id`, совпадающий с текущим `users.id`.
- Административные объекты не имеют row-level ownership по сотруднику. После разрешения секции сотрудник работает со всеми объектами этой секции; замена ID другого клиента/тикета/подписки в этом административном scope ожидаемо разрешена.
- `/s/{token}` — bearer capability: владельцем для этого интерфейса считается предъявитель `subscriptions.subscription_token`, а не пользовательская сессия.

## Подтверждённые уязвимости

### AUTHZ-001 — обход RBAC и host-разделения через percent-encoded admin path

- **Severity:** High
- **CWE:** CWE-863 — Incorrect Authorization
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:**
  - `public/index.php:22`, `:42-51`, `:69-105`
  - `src/Core/Router.php:27-54`
  - `src/Http/AdminController.php` — все методы, где есть только `Auth::requireAdmin()`
  - `deploy/nginx-vpn-cabinet.conf:4-7`
- **Условия эксплуатации:** атакующий имеет действительные credentials любого активного `operator`, включая оператора с единственной малопривилегированной секцией. На single-host достаточно использовать encoded-префикс. При трёх доменах можно войти на cabinet-host через encoded `/admin/login`, получить admin-сессию на этом host и обращаться к encoded admin-маршрутам там же.
- **Последствия:** обход `Auth::canAdmin()` для не-owner администратора; чтение пользователей, платежей, тикетов и VPN-ключей, а также выполнение разрешённых контроллером mutating-операций других секций. Явные проверки `role === owner` внутри методов staff/settings/backups/update остаются эффективными.
- **Доказательство из кода:**
  1. Front controller получает `$path` через `parse_url()` без decode: `public/index.php:22`.
  2. Host guard и административный RBAC сравнивают именно это raw-представление через `str_starts_with($path, '/admin')`: `public/index.php:69-105`.
  3. Router повторно получает URL и выполняет `rawurldecode()` до сопоставления: `src/Core/Router.php:33-45`.
  4. Поэтому `/%61dmin/users/1` не считается admin path в guard, но Router превращает его в `/admin/users/1` и вызывает `AdminController::user()`.
  5. `AdminController::user()` проверяет только наличие активной admin-сессии (`src/Http/AdminController.php:1072-1079`), но не permission `users`.
  6. На cabinet-host raw `/%61dmin/...` также не блокируется условием `str_starts_with($path, '/admin')` (`public/index.php:76-79`), тогда как Router всё равно dispatch-ит admin handler.
- **Безопасный способ проверки:** только на локальном disposable экземпляре и копии БД: создать активного оператора только с `dashboard`; открыть cabinet-host `/%61dmin/login`, войти; убедиться, что canonical `GET /admin/users/1` возвращает 403, а `GET /%61dmin/users/1?tab=keys` до исправления возвращает страницу. Для POST использовать неразрушающий тестовый handler либо транзакцию с rollback; проверить также `/admin%2Fusers/1` и encoded символ в имени секции.
- **Исправление:**
  1. Один раз канонизировать path до любых host/auth checks и передать в Router уже каноническое значение; не выполнять decode на разных слоях независимо.
  2. Валидировать percent-encoding и отклонять неоднозначные path (`%2f`, `%5c`, NUL, повторное кодирование, неожиданные backslash/dot segments).
  3. Перенести permission metadata на сами маршруты/middleware вместо определения секции строковыми префиксами.
  4. Для defense in depth проверять конкретное permission в mutating/read-sensitive методе контроллера или общем `requireAdminPermission()`.
- **Regression test:** data provider для canonical и encoded-вариантов каждого admin prefix. Оператор без секции всегда получает 403; cabinet-host никогда не dispatch-ит admin handler; admin-host никогда не dispatch-ит cabinet handler. Тест должен покрыть `/%61dmin`, `/admin%2Fusers`, `/admin/%75sers`, mixed-case hex и double-encoding и проверять, что один URL одинаково интерпретируется host guard, RBAC и Router.

### AUTHZ-002 — fail-open для оператора без `admin_permissions`

- **Severity:** High
- **CWE:** CWE-862 — Missing Authorization
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:**
  - `src/Core/Auth.php:61-77`
  - `database/schema.sql:15-21`
  - `database/schema.sqlite.sql:15-21`
  - `database/migrations/0.3.4_ticket_chat.sql:15-20`
  - `src/Http/AdminController.php:2593-2651`
- **Условия эксплуатации:** существует активная запись `admins.role='operator'`, для которой нет ни одной строки в `admin_permissions`. Это возможно после добавления таблицы migration к существующим операторам, ручного удаления/повреждения строк или неатомарного внешнего импорта. Текущий UI не даёт штатно сохранить нового оператора без permissions (`AdminController::saveStaff()`, `:2615-2617`), но это не исправляет существующее/аномальное состояние.
- **Последствия:** оператор получает `dashboard`, `users`, `payments`, `vpn`, `support`, `content`, `marketing`, `system`; запрещён только `staff`. Через эти секции доступны пользовательские данные, платежи, VPN-узлы, ключи, тикеты и множество mutating-операций. Явные owner-only checks остаются эффективными.
- **Доказательство из кода:** `Auth::canAdmin()` считает количество строк; при нуле возвращает `$section !== 'staff'` (`src/Core/Auth.php:70-74`). Это явный allow-by-default. Схема не гарантирует хотя бы одну permission-строку для operator, а migration только создаёт пустую таблицу.
- **Ответ на специальный вопрос задачи:** поведение администратора без записей `admin_permissions` **небезопасно**. Отсутствие grant должно означать отсутствие доступа либо отдельное явно мигрированное legacy-состояние, но не автоматический доступ ко всем секциям.
- **Отсутствие информации:** runtime/production БД не проверялась; наличие реальных операторов с нулём строк не установлено.
- **Безопасный способ проверки:** в локальной SQLite-копии создать `operator`, не добавлять permissions и вызвать `Auth::canAdmin()` для всех девяти ключей. До исправления ожидается `true` для восьми секций и `false` только для `staff`. Не использовать production БД.
- **Исправление:** для `operator` возвращать `true` только при существовании точной строки `(admin_id, section_key)`. Для legacy-операторов выполнить отдельную осознанную migration, которая либо добавит согласованный набор grants, либо отключит аккаунт до настройки владельцем. Добавить диагностику/alert для активного operator с нулём permissions.
- **Regression test:** owner разрешён во всех секциях; operator с нулём строк запрещён во всех; operator с одной строкой разрешён только в ней; неизвестный `section_key` запрещён; удаление последней permission-строки не расширяет права.

## Потенциальные риски (не названы подтверждёнными уязвимостями)

### RISK-001 — секция `users` пересекает границы `vpn`, `payments` и `marketing`

- **Классификация:** потенциальный риск; возможный impact — High, если staff-policy предполагает изоляцию существующих секций.
- **Связанная категория при подтверждении политики:** CWE-863 / OWASP A01:2021.
- **Затронутые файлы:**
  - `public/index.php:83-103`, `:191-212`
  - `src/Http/AdminController.php:794-996`, `:1072-1411`
  - `views/admin/user.php:8`, `:28-52`, `:76-123`, `:125-169`, `:172-207`
  - таблицы `orders`, `subscriptions`, `vpn_accesses`, `referral_profiles`, `referral_balance_transactions`
- **Условия реализации риска:** active operator имеет permission `users`, но не имеет одной или нескольких секций `vpn`, `payments`, `marketing`, и использует canonical `/admin/users/*` endpoints/UI.
- **Возможные последствия:**
  - раскрытие raw VPN credentials всех подписок выбранного клиента через `GET /admin/users/{id}?tab=keys`;
  - просмотр его платежей без permission `payments` через `?tab=payments`;
  - просмотр и изменение реферальных условий/баланса без permission `marketing`;
  - бесплатное создание обычной/демо-подписки и массовые `change_plan`, `device_limit`, `extend` без permission `vpn`.
- **Доказательство из кода:**
  1. Любой path с `/admin/users` назначается только секции `users`: `public/index.php:85`; конкретная операция не учитывается.
  2. Отдельные `/admin/subscriptions/*` правильно отнесены к `vpn`, `/admin/orders` — к `payments`, `/admin/promotions` — к `marketing`: `public/index.php:86-90`.
  3. `AdminController::user()` без дополнительных permission checks загружает subscriptions (`:1080-1090`), orders (`:1091-1093`), devices/accesses (`:1094-1099`), все stored VPN links (`:1106-1115`) и referral data (`:1116-1130`).
  4. UI предлагает tabs `payments`, `keys`, `referrals` всем, кто смог открыть user page: `views/admin/user.php:8`, `:28`; raw key передаётся в `data-admin-copy-text` (`:142-160`).
  5. `POST /admin/users/{id}/subscriptions` вызывает `ProvisioningService::createManualSubscription()` без оплаты (`src/Http/AdminController.php:1152-1176`); `/demo` делает то же для demo (`:1193-1212`).
  6. `POST /admin/users/bulk` допускает `device_limit`, `change_plan`, `extend` и ставит admin subscription jobs (`:885-995`).
  7. `POST /admin/users/{id}/referral-balance` вызывает `ReferralService::adjustBalance()` (`:1254-1282`), хотя marketing — отдельная permission-секция.
- **Почему не повышено до подтверждённой уязвимости:** код явно моделирует разные grants и маршрутизирует аналогичные ресурсы по `vpn`, `payments`, `marketing`, но формальная staff-policy не предоставлена. Возможно, `users` намеренно означает полный клиентский профиль со всеми ключами, платежами и денежными корректировками. Код подтверждает фактическое пересечение scope, но не доказывает нарушение утверждённой политики.
- **Безопасный способ проверки:** локально создать operator только с `users`; создать тестового пользователя, subscription/order/referral balance. Проверить 403 для `?tab=keys`, `?tab=payments`, `?tab=referrals`, manual/demo subscription и bulk subscription actions. До исправления страницы/операции доступны. Не использовать настоящие ключи или платежи.
- **Исправление:**
  1. Проверять permission по операции, а не только по URL-разделу.
  2. В `AdminController::user()` загружать и передавать payments только при `payments`, VPN subscriptions/devices/accesses/keys — только при `vpn`, referral data — только при `marketing`.
  3. Защитить методы `createUserSubscription`, `createUserDemo`, `syncUserConnections` и subscription-варианты `bulkUsers` permission `vpn`; `saveUserReferral` и `adjustUserReferralBalance` — `marketing` (для денежных корректировок целесообразен owner/отдельный financial grant); payment tab — `payments`.
  4. UI скрывать, но не считать это заменой server-side checks.
- **Regression test:** матрица operator permissions. `users`-only видит только профиль/теги/блокировку в согласованном объёме и не получает raw links/payment/referral data; `vpn` открывает VPN tabs/actions; `payments` — payment tab; `marketing` — referral tab/actions. Прямой POST без нужного permission всегда 403 даже при валидном CSRF.

### RISK-002 — subscription bearer token одновременно даёт чтение и управление устройствами

- `GET /s/{token}` и `/view` находят подписку только по `subscription_token`: `SubscriptionService::find()`, `src/Vpn/SubscriptionService.php:23-35`.
- `POST /s/{token}/devices/{deviceId}/delete` не требует `Auth::requireUser()`; предъявитель token после CSRF-проверки может удалить device. Контроллер: `src/Http/SubscriptionController.php:157-169`.
- Чужой `deviceId` из другой подписки удалить нельзя: `SubscriptionService::removeDevice()` выполняет `DELETE ... WHERE id=? AND subscription_id=?` (`src/Vpn/SubscriptionService.php:313-319`).
- Token генерируется `Id::token(16)` — 128 бит CSPRNG (`src/Core/Id.php:23-26`, `src/Vpn/ProvisioningService.php:435-442`), поэтому перебор/простая подмена token практически не являются реалистичным IDOR-вектором.
- Риск состоит в overbroad capability/confused deputy: sub-URL передаётся VPN-клиенту, а его утечка даёт не только payload, но и HTML-view с устройствами/ключами и destructive device management. Без явно зафиксированной политики нельзя доказать, что предъявитель token не считается владельцем, поэтому это отмечено как потенциальный риск.
- Hardening: перенести удаление устройств в `/cabinet/subscriptions/{id}/devices/{id}/delete` с `Auth::requireUser()` и `subscriptions.user_id`; либо выдать отдельный короткоживущий management token, не совпадающий с subscription token.

### RISK-003 — право секции не разделяет read/write/destructive операции

- Кроме нескольких owner-only методов, permission секции одновременно даёт просмотр, создание, изменение и удаление всех объектов раздела.
- Примеры: `users` даёт `deleteUser`; `vpn` даёт rotate/delete subscription и изменение node credentials; `support` даёт чтение и закрытие всех тикетов; `marketing` даёт обработку денежных withdrawal requests.
- Это не объявлено уязвимостью без утверждённой staff-policy: текущий код может намеренно использовать coarse-grained RBAC. Hardening — отдельные grants `*.read`, `*.write`, `*.delete`, `finance.adjust`, `keys.read`, `subscriptions.provision` и проверка внутри методов.

### RISK-004 — system-оператор видит cron capability URL

- `GET /admin/settings` доступен operator с `system` и передаёт в UI полный URL с `system.cron_secret`: `src/Http/AdminController.php:1986-2000`, `views/admin/settings.php:97-99`.
- Cron endpoint разрешает запуск обслуживания по этому secret: `src/Http/CronController.php:24-48`.
- Это может быть ожидаемым scope секции `system`, поэтому классификация — потенциальный риск. Если cron trigger считается owner-only capability, показывать его только owner, хранить/логировать как secret и поддержать rotation.

## Hardening-рекомендации

1. Ввести единый canonical request path и route-level middleware с явным permission для каждого handler.
2. Перенести ключевые проверки permission внутрь чувствительных controller/service methods (defense in depth), чтобы прямой вызов handler не полагался только на front controller.
3. Сделать RBAC deny-by-default; валидировать `section_key` по allowlist и регулярно проверять инвариант operator → хотя бы один осознанный grant.
4. Разделить permission на read/write/destructive/financial/key-access.
5. Для user-owned сервисов сохранить текущий паттерн `WHERE id=? AND user_id=?`; не принимать `user_id` из формы как источник ownership.
6. Не использовать subscription payload token как management credential.
7. Добавить автоматическую матрицу access-control tests по всем 145 маршрутам, ролям `guest/user/operator/owner`, permissions и canonical/encoded path variants.

## Проверка owner-only операций

Явные owner-only проверки находятся внутри методов, поэтому не зависят только от section middleware:

- staff list/save: `AdminController::staff()` и `saveStaff()`, `src/Http/AdminController.php:2572-2600`;
- referral settings: `saveReferralSettings()`, `:1587-1590`;
- update install: `uploadUpdate()`, `:1753-1760`;
- все backup/import handlers: `:1771-1966` через `requireOwner()`;
- bot integration save/confirm forum: `:2019-2022`, `:2407-2414`;
- settings save, expired cleanup, rate refresh/apply: `:2242-2249`, `:2349-2392`;
- общий helper: `requireOwner()`, `:2758-2765`.

Подтверждённого вызова этих явно owner-only действий обычным operator не найдено. Однако `GET /admin/updates`, `GET /admin/settings` и `GET /admin/bot-settings` разрешены соответствующему section-оператору; UI скрывает owner-only submit buttons, а методы повторно проверяют роль.

## Mass assignment

Подтверждённого mass assignment не найдено:

- user/admin методы формируют явные наборы полей;
- `saveStaff()` пересекает permissions с `STAFF_SECTIONS`: `src/Http/AdminController.php:2604-2607`;
- хотя `CatalogService::saveProduct()`, `SupportFaqService::save*()` и `BotMenuService::save()` получают массив `$_POST`, каждый сервис извлекает только allowlisted поля (`src/Payment/CatalogService.php:31-66`, `src/Domain/SupportFaqService.php:48-75`, `src/Domain/BotMenuService.php:76-115`);
- `SettingsService::saveMany()` отклоняет неизвестный setting key: `src/Core/SettingsService.php:111-134`.

## Полная матрица маршрутов

Обозначения:

- **Guest** — аутентификация не нужна; дополнительные token/signature conditions указаны отдельно.
- **User-own** — `Auth::requireUser()` и объект связан с текущим `users.id`.
- **Capability** — доступ определяется непредсказуемым bearer token, а не user session.
- **Admin(section)** — canonical URL требует active admin и `Auth::canAdmin(section)` во front controller. Из-за AUTHZ-001/002 фактическая защита слабее заявленной.
- **Owner(inner)** — контроллер дополнительно требует `role=owner`.
- Для всех административных `{id}` после корректного section grant разрешён любой существующий объект: row-level ownership сотрудника отсутствует. Подмена ID — выбор другого объекта в глобальном admin scope, а не пользовательский IDOR.
- Все GET routes также принимают HEAD через `Router::dispatch()` (`src/Core/Router.php:29-33`) с той же авторизацией.

### Установочная ветка

| Endpoint | Кто может | Ownership / ID / результат |
|---|---|---|
| `GET /install` | Guest, только пока нет `.env` или `system.installed=false` | Объекта нет; `InstallerController::show()`, `public/index.php:23-32`, `src/Http/InstallerController.php:17-25` |
| `POST /install` | Guest + CSRF, только до установки | Создаёт owner и локальную БД; повторная установка блокируется `installed()`, `InstallerController::install():27-64` |

### Public, user, checkout, support, subscription и service endpoints

Регистрация: `public/index.php:108-151`. Handlers: `WebController` (`src/Http/WebController.php`), `SubscriptionController` (`src/Http/SubscriptionController.php`), `WebhookController` (`src/Http/WebhookController.php`) и `CronController` (`src/Http/CronController.php`). Ownership-сервисы указаны в соответствующих строках.

| Endpoint | Кто может | Владелец и проверка | Подмена ID/token / результат |
|---|---|---|---|
| `GET /` | Guest/User | Нет объектного ID; active plans | Не применимо |
| `GET /login` | Guest | Нет объекта | Logged-in user перенаправляется в cabinet |
| `POST /login/email` | Guest + CSRF | Email credentials | Не объектный ID |
| `GET /password/forgot` | Guest | Нет объекта | Не применимо |
| `POST /password/forgot` | Guest + CSRF | Аккаунт определяется внутри `EmailAuthService` | Вне IDOR scope; uniform response в controller |
| `GET /password/reset` | Guest | Session hint `_password_reset_email` | Не предоставляет доступ к user object |
| `POST /password/reset` | Guest + CSRF + reset code | Email/code pair | Не числовой ID |
| `GET /register` | Guest | Нет объекта | Не применимо |
| `POST /register` | Guest + CSRF | Создаваемый email account | Не применимо |
| `GET /register/verify` | Guest + registration session | Email берётся из session | Email из URL/POST не выбирает владельца |
| `POST /register/verify` | Guest + CSRF + registration session/code | Email из `$_SESSION['_verify_email']`, `WebController:206-228` | Подмена POST email отсутствует |
| `GET /auth/tg/{token}` | Guest + одноразовый token | `login_tokens.token_hash` → `user_id`; hash, expiry, `used_at`, transaction (`UserService:161-182`) | Подмена требует другой 256-bit token; IDOR не найден |
| `POST /logout` | Session + CSRF | Текущая session | Чужой ID отсутствует |
| `GET /news/media/{filename}` | Guest | Capability-like непредсказуемое имя файла; строгий regex | Нет user ownership; public media by design |
| `GET /cabinet` | User-own | Все subscriptions/orders/addon/renewal/catalog rows фильтруются `user_id` (`WebController:238-336`) | Чужой ID не принимается |
| `POST /cabinet/profile/email/request` | User-own + CSRF | Текущий `user.id` передаётся в `beginEmailChange()` | Чужой ID отсутствует |
| `POST /cabinet/profile/email/verify` | User-own + CSRF | Текущий `user.id` + email из session | Чужой ID отсутствует |
| `POST /cabinet/profile/password` | User-own + CSRF + current password | Текущий `user.id` | Чужой ID отсутствует |
| `POST /cabinet/promo-code` | User-own + CSRF | Promo preview/redeem получает текущего user | `extend:{subscriptionId}` проверяет `s.id + s.user_id + plan_id` (`PromoCodeService:127-134`); cross-user ID отклонён |
| `POST /cabinet/subscriptions/{subscriptionId}/name` | User-own + CSRF | `SubscriptionNameService::save()` проверяет `subscriptions.id + user_id` (`:23-27`) | Чужой ID отклонён |
| `POST /checkout/{planId}/{provider}` | User + CSRF | Новый order получает текущий `user_id`; plan — public active catalog object | Подмена plan выбирает только active plan, не чужой объект |
| `POST /cabinet/subscriptions/{subscriptionId}/renew/{provider}` | User-own + CSRF | `SubscriptionRenewalService::create()` проверяет `s.id + s.user_id` (`:30-38`) | Чужой subscription ID отклонён |
| `POST /cabinet/subscriptions/{subscriptionId}/devices/{provider}` | User-own + CSRF | `DeviceUpgradeService::create()` проверяет `s.id + s.user_id` (`:30-36`) | Чужой subscription ID отклонён |
| `POST /cabinet/subscriptions/{subscriptionId}/traffic/{provider}` | User-own + CSRF | `TrafficAddonService::create()` проверяет `s.id + s.user_id` (`:36-44`) | Чужой subscription ID отклонён |
| `POST /cabinet/subscriptions/{subscriptionId}/traffic-reset/{provider}` | User-own + CSRF | Та же ownership-проверка `TrafficAddonService` | Чужой subscription ID отклонён |
| `POST /cabinet/catalog/{code}/{provider}` | User + CSRF | Новый catalog order получает текущий `user_id`; product active by code | Code выбирает public active product, не чужой order |
| `GET /payment/success` | User-own | `orders.public_id + orders.user_id` (`WebController:577-587`) | Чужой `order` возвращает `null`, данные не раскрывает |
| `GET /support` | User-own | `tickets WHERE user_id=?` (`WebController:590-613`) | Чужой ID отсутствует |
| `POST /support` | User-own + CSRF | `TicketService::create()` записывает current `user.id` (`TicketService:24-52`) | Чужой ID отсутствует |
| `GET /support/{id}/messages` | User-own | `ownedTicket(id,user_id)` (`WebController:663-675`, `:698-703`) | Чужой ticket ID отклонён |
| `GET /support/{id}` | User-own | Та же `ownedTicket()` | Чужой ticket ID отклонён |
| `POST /support/{id}` | User-own + CSRF | Та же `ownedTicket()`; reply target дополнительно проверен по `ticket_id` (`TicketService:348-355`) | Чужой ticket/reply ID отклонён/сбрасывается |
| `GET /instructions` | User | Общий active content | Нет user-owned ID |
| `GET /instructions/{slug}` | User | Общий active content by slug | Slug выбирает только active instruction |
| `POST /webhooks/telegram` | Telegram sender + header secret | `X-Telegram-Bot-Api-Secret-Token`, `WebhookController:22-38` | User/object authority определяется подписанным provider event |
| `POST /webhooks/cryptopay` | Provider + HMAC | Raw-body HMAC (`CryptoPayGateway:49-57`), затем external order, amount/currency/payload (`PaymentService:232-266`) | Произвольный order ID без valid HMAC не принимается |
| `POST /webhooks/yookassa` | Provider-like caller; сервер re-check через API | `getPayment(externalId)` + metadata/amount/currency (`PaymentService:269-299`) | Тело запроса само по себе не даёт authority на order |
| `GET /internal/cron/{secret}` | Capability | `system.cron_secret`, `hash_equals` (`CronController:24-29`) | Подмена требует знание secret; объекта пользователя нет |
| `GET /s/{token}/view` | Capability | `subscriptions.subscription_token` | Другой token открывает другой объект только при знании его 128-bit token; см. RISK-002 |
| `POST /s/{token}/devices/{deviceId}/delete` | Capability + CSRF | Token выбирает subscription; delete ограничен `device.id + subscription_id` | ID устройства другой subscription не удаляется; token bearer может удалить устройство своей capability |
| `GET /s/{token}` | Capability | Token выбирает subscription и payload | Другой token нужен для другого пользователя; перебор непрактичен |
| `GET /health` | Guest | Объекта нет | Возвращает `ok` |

Четыре последних маршрута регистрируются дважды в исходнике: для отдельного subscription-host (`public/index.php:60-66`) и в общей таблице для same-host/local режима (`:147-151`). При отдельном subscription-host Router содержит только эти четыре routes и завершает dispatch до регистрации admin/cabinet routes.

### Admin authentication, dashboard и profile

Регистрация всех административных endpoints: `public/index.php:154-256`; handlers находятся в `AdminController` (`src/Http/AdminController.php`). Section mapping и общий gate: `public/index.php:81-105`.

| Endpoint | Gate | Объект / ID / результат |
|---|---|---|
| `GET /admin/login` | Guest; active admin перенаправляется | Нет объекта |
| `POST /admin/login` | Guest + CSRF + credentials | `admins.username`, `is_active=1`, password; создаёт admin session |
| `POST /admin/logout` | CSRF | Текущая session; route исключён из front guard, но чужого объекта нет |
| `GET /admin` | Admin(`dashboard`) | Global aggregate; если dashboard запрещён, redirect в первую разрешённую секцию |
| `GET /admin/profile` | Любой active admin; явное исключение из section check | Только текущая `admin_id` |
| `POST /admin/profile` | Любой active admin + CSRF + current password | UPDATE по текущему `admin.id`; чужой ID не принимается (`AdminController:2077-2098`) |

### Admin section `vpn`

Canonical gate для всех строк: active admin + `vpn`; `owner` также разрешён. Object IDs выбирают любой объект в глобальном VPN admin scope.

| Endpoint | Метод / объект | Подмена ID / ownership |
|---|---|---|
| `GET /admin/plans` | `plans()`; все `plans` | ID отсутствует |
| `GET /admin/plans/new` | `planForm(null)` | Новый объект |
| `POST /admin/plans/new` | `savePlan(null)` + CSRF | Явный набор полей; новый plan |
| `GET /admin/plans/{id}` | `planForm(id)`; `plans.id` | Любой plan в admin scope; missing → error |
| `POST /admin/plans/{id}` | `savePlan(id)` + CSRF | Любой plan в admin scope |
| `POST /admin/plans/{id}/move` | `movePlan(id)` + CSRF | Любой plan в admin scope |
| `GET /admin/servers` | `servers()`; nodes/inbounds | Глобальный список |
| `POST /admin/servers/sync` | `syncAllServers()` + CSRF | Все active nodes |
| `GET /admin/nodes` | `nodes()` | Все `vpn_nodes` |
| `GET /admin/nodes/new` | `nodeForm(null)` | Новый node |
| `POST /admin/nodes/new` | `saveNode(null)` + CSRF | Явные node fields; новый node |
| `GET /admin/nodes/{id}` | `nodeForm(id)` | Любой node в admin scope |
| `POST /admin/nodes/{id}` | `saveNode(id)` + CSRF | Любой node; credentials обновляются только внутри разрешённой секции |
| `POST /admin/nodes/{id}/test` | `testNode(id)` + CSRF | Любой node |
| `POST /admin/nodes/{id}/sync-inbounds` | `syncNodeInbounds(id)` + CSRF | Любой node |
| `POST /admin/nodes/{id}/inbound-names` | `saveInboundNames(id)` + CSRF | UPDATE ограничен `node_id + inbound_id` (`AdminController:606-629`) |
| `GET /admin/subscription-notices` | `subscriptionNotices()` | Глобальные settings/notices |
| `POST /admin/subscription-notices` | `saveSubscriptionNotices()` + CSRF | Явный settings allowlist |
| `POST /admin/subscription-notices/reminders` | `saveSubscriptionReminders()` + CSRF | Явный settings allowlist |
| `POST /admin/subscription-notices/custom` | `saveCustomSubscriptionNotice()` + CSRF | `id` берётся из POST; любой notice в admin scope |
| `POST /admin/subscription-notices/custom/{id}/delete` | `deleteCustomSubscriptionNotice(id)` + CSRF | Любой notice in scope |
| `POST /admin/subscriptions/{id}/devices/reset` | `resetSubscriptionDevices(id)` + CSRF | Любая subscription; device delete ограничен route subscription ID |
| `POST /admin/subscriptions/{id}/rotate` | `rotateSubscription(id)` + CSRF | Любая subscription; старые token/keys отзываются |
| `POST /admin/subscriptions/{id}/check` | `checkSubscription(id)` + CSRF | Любая subscription; диагностический вызов |
| `POST /admin/subscriptions/{id}/retry` | `retrySubscription(id)` + CSRF | Любая subscription; provisioning retry |
| `POST /admin/subscriptions/{id}/days` | `adjustSubscriptionDays(id)` + CSRF | Route ID определяет объект; POST `user_id` влияет только на redirect |
| `POST /admin/subscriptions/{id}/expires-at` | `setSubscriptionExpiration(id)` + CSRF | Route ID определяет объект; POST `user_id` не является ownership check |
| `POST /admin/subscriptions/{id}/limits` | `updateSubscriptionLimits(id)` + CSRF | Любая subscription |
| `POST /admin/subscriptions/{id}/delete` | `deleteSubscription(id)` + CSRF | Любая subscription; фактический user_id возвращает service |

### Admin section `support`

Canonical gate: active admin + `support`. Тикеты принадлежат пользователям, но support staff намеренно видит все; ownership по admin отсутствует.

| Endpoint | Метод / объект | Подмена ID / результат |
|---|---|---|
| `GET /admin/tickets` | `tickets()` | Все tickets, limit 300 |
| `GET /admin/tickets/{id}/messages` | `ticketMessages(id)` | Любой ticket in support scope |
| `GET /admin/tickets/{id}` | `ticket(id)` | Любой ticket; user загружается по `ticket.user_id` |
| `POST /admin/tickets/{id}/reply` | `replyTicket(id)` + CSRF | Любой ticket; reply target scoped to same ticket in `TicketService` |
| `POST /admin/tickets/{id}/close` | `closeTicket(id)` + CSRF | Любой ticket |
| `GET /admin/templates` | `templates()` | Все reply templates |
| `POST /admin/templates` | `saveTemplate()` + CSRF | ID из POST; любой template in scope |
| `GET /admin/support-faq` | `supportFaq()` | Все FAQ categories/items |
| `POST /admin/support-faq/categories` | `saveFaqCategory()` + CSRF | Code-keyed upsert, allowlisted fields |
| `POST /admin/support-faq/items` | `saveFaqItem()` + CSRF | Code-keyed upsert, allowlisted fields |

### Admin section `content`

Canonical gate: active admin + `content`.

| Endpoint | Метод / объект | Подмена ID / результат |
|---|---|---|
| `GET /admin/instructions` | `instructions()` | Все instructions |
| `POST /admin/instructions` | `saveInstruction()` + CSRF | ID из POST; любой instruction in scope |
| `GET /admin/broadcasts` | `broadcasts()` | Все broadcasts |
| `POST /admin/broadcasts` | `createBroadcast()` + CSRF | Новый broadcast; target selection validated by service/controller |
| `GET /admin/bot-menu` | `botMenu()` | Все menu buttons/texts |
| `POST /admin/bot-menu` | `saveBotMenuButton()` + CSRF | ID из POST; allowlisted button fields |
| `POST /admin/bot-menu/texts` | `saveBotTexts()` + CSRF | Definition allowlist в `BotTextService` |
| `POST /admin/bot-menu/{id}/delete` | `deleteBotMenuButton(id)` + CSRF | Любой button in content scope |
| `GET /admin/bot-settings` | `botSettings()` | Content operator видит non-secret state; token input не заполнен; owner-only write buttons hidden |
| `POST /admin/bot-settings` | **Owner(inner)** + CSRF | `saveBotSettings()` повторно проверяет owner |
| `POST /admin/bot-settings/confirm-forum` | **Owner(inner)** + CSRF | `confirmSupportForum()` повторно проверяет owner |

### Admin section `users`

Canonical gate: active admin + `users`. Все user IDs являются глобальным admin scope. Строки, пересекающие другие permission domains, отмечены в RISK-001.

| Endpoint | Метод / объект | Подмена ID / результат |
|---|---|---|
| `GET /admin/users` | `users()` | Все users; `selected` также выбирает любой user |
| `POST /admin/users/bulk` | `bulkUsers()` + CSRF | Любые POST `user_ids`; block/unblock и **vpn actions** (`device_limit/change_plan/extend`) — RISK-001 |
| `GET /admin/users/new` | `userCreateForm()` | Новый user |
| `POST /admin/users/new` | `createUser()` + CSRF | Явные user fields; новый user |
| `GET /admin/users/{id}` | `user(id)` | Любой user; агрегирует **payments/vpn keys/referrals** — RISK-001 |
| `POST /admin/users/{id}/tag` | `saveUserTag(id)` + CSRF | Любой user |
| `POST /admin/users/{id}/block` | `toggleUserBlock(id)` + CSRF | Любой user |
| `POST /admin/users/{id}/delete` | `deleteUser(id)` + CSRF | Любой user; destructive, owner не требуется (coarse RBAC risk) |
| `POST /admin/users/{id}/profile` | `saveUserProfile(id)` + CSRF | Любой user; email/tag allowlist |
| `POST /admin/users/{id}/referral` | `saveUserReferral(id)` + CSRF | Любой user; **marketing-domain write** — RISK-001 |
| `POST /admin/users/{id}/referral-balance` | `adjustUserReferralBalance(id)` + CSRF | Любой user; **financial/marketing write** — RISK-001 |
| `POST /admin/users/{id}/subscriptions` | `createUserSubscription(id)` + CSRF | Любой user; **VPN provisioning without vpn permission** — RISK-001 |
| `POST /admin/users/{id}/connections/sync` | `syncUserConnections(id)` + CSRF | Любой user; **VPN node action** — RISK-001 |
| `POST /admin/users/{id}/demo` | `createUserDemo(id)` + CSRF | Любой user; **free VPN provisioning** — RISK-001 |

### Admin section `payments`

Canonical gate: active admin + `payments`.

| Endpoint | Метод / объект | Подмена ID / результат |
|---|---|---|
| `GET /admin/orders` | `orders()` | Все order/renewal rows; нет route ID |
| `GET /admin/jobs` | `jobs()` | Все jobs |
| `POST /admin/jobs/{id}/retry` | `retryJob(id)` + CSRF | Любой failed job in payments scope |

### Admin section `marketing`

Canonical gate: active admin + `marketing`.

| Endpoint | Метод / объект | Подмена ID / результат |
|---|---|---|
| `GET /admin/promotions` | `promotions()` | Все campaigns/withdrawals/settings |
| `POST /admin/promotions` | `createPromotion()` + CSRF | Campaign для найденного user по Telegram ID |
| `POST /admin/promotions/settings` | **Owner(inner)** + CSRF | `saveReferralSettings()` |
| `POST /admin/promotions/{id}/toggle` | `togglePromotion(id)` + CSRF | Любая campaign in scope |
| `POST /admin/referral-withdrawals/{id}/{action}` | `processReferralWithdrawal(id,action)` + CSRF | Любая pending withdrawal; action allowlist в service/controller; owner не требуется |
| `GET /admin/promo-codes` | `promoCodes()` | Все promo codes/redemptions |
| `POST /admin/promo-codes` | `createPromoCodes()` + CSRF | Новый batch; fields validated |
| `POST /admin/promo-codes/{code}/toggle` | `togglePromoCode(code)` + CSRF | Любой promo code in scope |
| `POST /admin/promo-codes/{code}/delete` | `deletePromoCode(code)` + CSRF | Любой promo code in scope |
| `GET /admin/catalog` | `catalog()` | Все products/catalog orders |
| `POST /admin/catalog` | `saveCatalogProduct()` + CSRF | Code-keyed upsert; allowlisted fields |

### Admin section `system`

Canonical gate: active admin + `system`. Исключение: backup/import handlers дополнительно owner-only. Settings mutators также owner-only; read pages доступны system operator.

| Endpoint | Метод / объект | Подмена ID / результат |
|---|---|---|
| `GET /admin/updates` | `updates()` | System operator видит версию/UI; install form только owner |
| `POST /admin/updates` | **Owner(inner)** + CSRF | `uploadUpdate()` |
| `GET /admin/backups` | **Owner(inner)** | `backups()`; records/import previews |
| `POST /admin/backups/settings` | **Owner(inner)** + CSRF | Backup settings |
| `POST /admin/backups/full` | **Owner(inner)** + CSRF | Новый full backup |
| `POST /admin/backups/test-telegram` | **Owner(inner)** + CSRF | Test settings backup/send |
| `POST /admin/backups/settings/download` | **Owner(inner)** + CSRF | Новый settings backup + stream |
| `GET /admin/backups/{id}/download` | **Owner(inner)** | Любой backup record ID in owner scope |
| `POST /admin/backups/{id}/send` | **Owner(inner)** + CSRF | Любой backup record ID in owner scope |
| `POST /admin/backups/imports/analyze` | **Owner(inner)** + CSRF | Новые uploaded import records |
| `POST /admin/backups/imports/{id}/recheck` | **Owner(inner)** + CSRF | Любой import ID in owner scope |
| `POST /admin/backups/imports/{id}` | **Owner(inner)** + CSRF | Любой import ID in owner scope |
| `GET /admin/settings` | Admin(`system`) | Decrypted settings загружаются server-side; secret inputs не заполняются, но cron URL раскрывается — RISK-004 |
| `POST /admin/settings` | **Owner(inner)** + CSRF | `saveSettings()` explicit allowlist |
| `POST /admin/settings/cleanup-expired` | **Owner(inner)** + CSRF | Global expired subscription cleanup |
| `POST /admin/settings/refresh-sber-rate` | **Owner(inner)** + CSRF | Global rate refresh/reprice |
| `POST /admin/settings/apply-sber-rate` | **Owner(inner)** + CSRF | Global manual rate/reprice |

### Admin section `staff`

| Endpoint | Gate | Объект / ID / результат |
|---|---|---|
| `GET /admin/staff` | Admin(`staff`) + **Owner(inner)** | Все admins и permissions; operator блокируется в controller |
| `POST /admin/staff` | Admin(`staff`) + **Owner(inner)** + CSRF | ID берётся из POST; owner может изменить любой admin; permission values пересекаются с allowlist; защита последнего owner есть (`AdminController:2618-2630`) |

## Отсутствие информации

- Не проверена production/runtime БД, поэтому неизвестно, есть ли сейчас operators без `admin_permissions`.
- Не предоставлена формальная staff-policy, определяющая, должен ли `users` включать keys/payments/referral balance, а `marketing` — принятие withdrawal. Поэтому RISK-001 оставлен потенциальным риском, несмотря на подтверждённое техническое пересечение секций.
- Не установлено, считается ли любой предъявитель subscription token законным владельцем device-management функций; поэтому RISK-002 не повышен до подтверждённой уязвимости.
- Не выполнялась live-проверка особенностей конкретной версии Nginx/Apache/PHP-FPM. В поставляемой конфигурации Nginx запрос передаётся в `index.php` через `try_files` (`deploy/nginx-vpn-cabinet.conf:4-7`), а несовпадение raw/decode представлений уже существует на уровне приложения.

## Передать следующему этапу

Новых проблем, не относящихся к authorization/access control и требующих отдельного параллельного аудита, не зафиксировано.
