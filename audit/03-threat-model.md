# VPN Cabinet: threat model

Дата: 2026-08-25  
Объект: исходный код `vpn-cabinet-aaPanel-v0.3.42`  
Метод: STRIDE + OWASP ASVS 5.0.0  
Результат этапа: модель угроз и приоритет следующей проверки, без изменения production-кода.

## 0. Метод, область и правила интерпретации

- Прочитаны только разрешённые материалы `audit/01-architecture.md`, `audit/02-functionality.md` и необходимые исходники текущего пакета. Другие файлы из `audit/` не читались.
- `README.md` не использовался как доказательство реализации. Все описанные ниже поверхности, активы и контроли подтверждены исполняемым кодом, SQL-схемой, маршрутами или UI.
- Внешние 3X-UI, Telegram, Crypto Pay, ЮKassa, SMTP и production-серверы не опрашивались. Активные security-тесты не выполнялись.
- Это не глубокий code review каждой категории. Модель описывает возможные сценарии атаки и определяет, что проверять далее.
- Актуальный стабильный ориентир — [OWASP ASVS 5.0.0](https://owasp.org/www-project-application-security-verification-standard/). В модели используются области ASVS, а не утверждение о соответствии отдельным требованиям.

### 0.1. Классы выводов

- **Подтверждённая уязвимость** — технически доказанная проблема с достижимым сценарием эксплуатации. На этом этапе таких выводов нет.
- **Потенциальный риск** — правдоподобный сценарий, для которого найдена поверхность и актив, но эксплуатация или недостаточность контроля ещё не доказана.
- **Hardening-рекомендация** — усиление защиты сверх уже найденных контролей; сама по себе не означает уязвимость.
- **Отсутствие информации** — свойство production/deployment или внешней системы нельзя установить по локальному пакету.

Идентификаторы `TM-xx` ниже — идентификаторы сценариев threat model, а не vulnerability ID. Им не назначаются Severity, CWE или OWASP Top 10 category.

### 0.2. Шкала риска

`Risk = Likelihood × Impact`.

| Балл | Likelihood | Impact |
|---:|---|---|
| 1 | Требует исключительных условий и нескольких уже скомпрометированных границ | Незначительный локальный эффект без чувствительных данных и устойчивого нарушения |
| 2 | Сложно, нужен привилегированный доступ или редкая конфигурация | Ограниченный эффект для одной функции/записи, быстро обратимый |
| 3 | Реалистично при утечке capability, компрометации пользователя/оператора или ошибке конфигурации | Компрометация одного пользователя/подписки либо существенная операционная ошибка |
| 4 | Доступно через Internet-поверхность или распространённый сценарий злоупотребления | Массовое раскрытие/изменение данных, денежных записей или VPN-доступов |
| 5 | Тривиально при текущих предпосылках | Полный admin/system compromise, изменение кода/БД, всех секретов, платежей или VPN credentials |

Рабочие диапазоны: `1–5` — низкий приоритет, `6–9` — средний, `10–15` — высокий, `16–25` — максимальный. Это приоритет проверки, не CVSS и не Severity подтверждённой уязвимости.

## 1. Контекст системы

VPN Cabinet — PHP-монолит с одним front controller, тремя логическими hosts, server-rendered UI, PDO-хранилищем и внешними интеграциями.

```text
Internet browser / VPN client / provider webhook / Telegram
                         |
                         v
              Nginx + public/index.php
        cabinet host | admin host | subscription host
                         |
          controllers + domain services + cron/jobs
              |                         |
              v                         v
       SQLite/MySQL + storage      Telegram / SMTP /
       .env / logs / backups       Crypto Pay / ЮKassa /
                                  3X-UI / Сбер
```

Доказательство общей границы:

- Nginx направляет запросы в `public/index.php`, а document root должен быть `public` (`deploy/nginx-vpn-cabinet.conf:1-14`).
- Host allowlist и разделение cabinet/admin/subscription выполняются в `public/index.php:42-79`.
- Маршруты регистрируются в `public/index.php:108-256`; `Router::dispatch()` сопоставляет method/path и route parameters (`src/Core/Router.php:27-60`).
- PDO выбирает SQLite либо MySQL, а runtime settings загружаются из БД после `.env` (`bootstrap.php:25-31,65-72`; `src/Core/Database.php:21-58`; `src/Core/SettingsService.php:82-108`).

## 2. Активы

| ID | Актив | Фактическое хранение/обработка | Точки доступа и доказательство |
|---|---|---|---|
| A-01 | Учетные записи пользователей | `users`, `email_accounts`, `email_verification_codes`, `login_tokens`, `telegram_link_tokens`; password hashes и token hashes (`database/schema.sql:63-97,540-559,699-718`) | Email login/register/reset: `/login/email`, `/register*`, `/password/*` → `WebController` (`public/index.php:109-119`; `src/Http/WebController.php:84-228`). Telegram identity создаётся/обновляется `UserService::upsertTelegram()` из webhook update (`src/Domain/UserService.php:19-46`; `src/Telegram/BotService.php:126-158`). UI: `views/login.php`, `views/register.php`, `views/cabinet.php`. |
| A-02 | Admin и operator | `admins.password_hash`, role и active state; `admin_permissions` (`database/schema.sql:3-21`) | `/admin/login` → `AdminController::login()`; session `admin_id` проверяется `Auth::admin()` (`public/index.php:154-156`; `src/Http/AdminController.php:85-117`; `src/Core/Auth.php:40-59`). Управление staff: `/admin/staff` → `AdminController::saveStaff()` (`public/index.php:255-256`; controller `:2572-2645`). UI: `views/admin/login.php`, `views/admin/staff.php`. |
| A-03 | Subscription tokens | Plain opaque bearer `subscriptions.subscription_token`; deleted tokens в `subscription_tombstones` (`database/schema.sql:345-372`) | `/s/{token}` и `/s/{token}/view` выбирают объект через `SubscriptionService::find()` (`public/index.php:60-65,148-150`; `src/Vpn/SubscriptionService.php:23-45`). Токен создаётся `Id::token(16)` в `ProvisioningService::createSubscription()` и меняется `SubscriptionAdminService::rotateAccess()` (`src/Vpn/ProvisioningService.php:423-449`; `src/Vpn/SubscriptionAdminService.php:174-208`). UI: `views/subscription/show.php`. |
| A-04 | VPN credentials | `vpn_accesses.client_uuid`, `sub_id`, `remote_subscription_url`, `raw_links`, remote payload (`database/schema.sql:399-418`) | `ProvisioningService::provisionTarget()` формирует UUID/subId и 3X-UI client (`src/Vpn/ProvisioningService.php:215-325`). `SubscriptionService::clientPayload()` читает raw links/remote URL и отдаёт base64 subscription (`src/Vpn/SubscriptionService.php:153-221`). При включённом `show_keys` HTML-view получает `visibleLinks()` (`src/Http/SubscriptionController.php:103-124`; `src/Vpn/SubscriptionService.php:245-286`). |
| A-05 | 3X-UI credentials | `vpn_nodes.api_token_encrypted`, `username_encrypted`, `password_encrypted`; расшифровываются через `APP_KEY` (`database/schema.sql:163-179`) | Admin сохраняет URL/credentials в `AdminController::saveNode()` (`src/Http/AdminController.php:472-559`). `ThreeXUiClient::request()/ensureLogin()` использует Bearer либо login cookie/CSRF (`src/Vpn/ThreeXUiClient.php:741-813`). UI: `views/admin/nodes/form.php`; routes `/admin/nodes*` (`public/index.php:166-173`). |
| A-06 | Платежи | `orders`, `order_plan_periods`, add-on/renewal/catalog order tables, provider payloads и `webhook_events` (`database/schema.sql:256-288,576-584,731-846`) | Создание: `PaymentService::createOrder()` (`src/Payment/PaymentService.php:32-96`). Webhooks: `/webhooks/cryptopay`, `/webhooks/yookassa` → `WebhookController` → `PaymentService::accept*Webhook()` (`public/index.php:143-144`; `src/Http/WebhookController.php:41-66`; `src/Payment/PaymentService.php:232-300`). UI: checkout routes и `views/payment-success.php`. |
| A-07 | Telegram | Bot token/webhook secret из `.env` или encrypted runtime settings; Telegram IDs, messages и forum thread IDs в user/ticket/broadcast data | `TelegramApi::call()` отправляет HTTPS-запрос к Bot API (`src/Telegram/TelegramApi.php:16-41`). Входящий secret header проверяет `WebhookController::telegram()` (`src/Http/WebhookController.php:22-38`). `BotService::handle()` разделяет private/callback/forum updates (`src/Telegram/BotService.php:56-83,126-158,283-486`). |
| A-08 | Персональные данные | Имя, email, Telegram identity, телефон СБП, тексты тикетов, IP, device fingerprint/user-agent | Таблицы `users`, `email_accounts`, `referral_payout_accounts`, `tickets`, `ticket_messages`, `device_registrations`, `vpn_connection_ips` (`database/schema.sql:63-81,306-313,420-515,699-707`). Телефон обрабатывает `ReferralService::savePayoutPhone()` (`src/Domain/ReferralService.php:271-286`); IP/device сохраняет `SubscriptionService::registerDevice()` (`src/Vpn/SubscriptionService.php:453-503`). UI: cabinet, support, admin user/ticket views, subscription page. |
| A-09 | Referral balance | `referral_profiles.balance_rub`, commissions, withdrawals и ledger `referral_balance_transactions` (`database/schema.sql:233-242,290-343`) | Начисление/вывод: `ReferralService::creditPaidOrder()/requestWithdrawal()/processWithdrawal()` (`src/Domain/ReferralService.php:66-135,288-387`). Покупка с баланса: `PaymentService::createReferralBalanceOrder()` (`src/Payment/PaymentService.php:157-220`). Admin routes: balance adjustment и withdrawal processing (`public/index.php:201,222`; `src/Http/AdminController.php:1254-1282,1646-1668`). |
| A-10 | Backups | `storage/backups/system`, `backup_records`; full backup содержит DB, `.env` и news files внутри encrypted payload (`database/schema.sql:848-864`) | `BackupService::createFull()` применяет PBKDF2-HMAC-SHA256 + AES-256-GCM (`src/Backup/BackupService.php:49-95,369-390`); inner archive добавляет DB и `.env` (`:263-317`). Owner может создать, скачать или отправить backup через `/admin/backups*` (`public/index.php:238-247`; `src/Http/AdminController.php:1773-1956`). |
| A-11 | `APP_KEY` | `.env` → `config app.key`; единый ключ для reversible encryption runtime settings и 3X-UI credentials | `config/app.php:17`; `Crypto::key()` (`src/Core/Crypto.php:47-60`); AES-256-GCM encrypt/decrypt (`:11-45`). Web installer генерирует 32 random bytes и пишет `.env` с mode `0640` (`src/Http/InstallerController.php:68-112`). |
| A-12 | Webhook secrets | Telegram webhook secret, Crypto Pay API token/HMAC key material, ЮKassa secret key; cron path-secret | Конфигурация: `config/app.php:30-49,95-98`; encrypted runtime fields: `SettingsService::FIELDS` (`src/Core/SettingsService.php:40-75`). Проверки: `WebhookController::telegram()`, `CryptoPayGateway::verifyWebhook()`, server-to-server `YooKassaGateway::getPayment()`, `CronController::run()` (`src/Http/WebhookController.php:22-66`; `src/Payment/CryptoPayGateway.php:49-58`; `src/Payment/YooKassaGateway.php:86-105`; `src/Http/CronController.php:24-29`). |
| A-13 | Database | Полная business state: identities, admin/RBAC, subscriptions, VPN links, payments, referrals, tickets, jobs, audit, secrets, backups/import metadata | Схема: `database/schema.sql:3-918`; connection: `Database::connection()` (`src/Core/Database.php:21-58`). Full backup экспортирует всю SQLite DB либо все MySQL tables (`src/Backup/BackupService.php:282-357`). |
| A-14 | Код и update state | PHP/config/views/migrations, `VERSION`, `app_updates`, update backups | Owner upload `/admin/updates` → `AdminController::uploadUpdate()` → `UpdateService::installUpload()` (`public/index.php:236-237`; `src/Http/AdminController.php:1748-1768`; `src/Update/UpdateService.php:20-78`). Manifest files могут заменить код и выполнить SQL migrations (`src/Update/UpdateService.php:81-183`). |

## 3. Threat actors

| Actor | Возможности | Основные цели/активы |
|---|---|---|
| TA-01 Анонимный Internet-атакующий/бот | Доступ к public auth, installer gate, webhooks, subscription URL при знании token, health и public media | Account takeover, DoS, поиск утечек, spoofing webhook, получение VPN access |
| TA-02 Зарегистрированный пользователь | Имеет user session или Telegram account, может создавать orders/tickets, применять promo/referral, инициировать withdrawals и обращаться к своим object IDs | Чужие subscriptions/orders/tickets, бесплатные услуги, referral balance, PII |
| TA-03 Обладатель утёкшего subscription URL | Не обязан иметь account/session; token является bearer capability | Raw VPN credentials, HTML subscription metadata, device list, возможное удаление device при наличии CSRF session |
| TA-04 Компрометированная Telegram-учётная запись | Может взаимодействовать с ботом как соответствующий `from.id`; получает magic links, payment/subscription actions и support flow | User account, subscription, referral balance, персональные сообщения |
| TA-05 Подделыватель webhook/provider traffic | Может отправлять произвольные POST requests к webhook routes, но не должен знать secrets/provider credentials | Paid state, provisioning, Telegram commands, resource exhaustion |
| TA-06 Operator или его скомпрометированная session | Доступ зависит от `admin_permissions`; меняет tenant data в доступных sections | Users, VPN, payments, marketing, content; потенциальное продвижение к owner assets |
| TA-07 Owner или скомпрометированная owner session | Доступ ко всем admin и owner-only операциям, uploads, secrets, backups, staff | Полный control plane, code/DB execution, все credentials |
| TA-08 Скомпрометированный/злонамеренный 3X-UI node | Контролирует ответы remote API/subscription, видит provisioned client values и может быть configured destination | VPN credentials, traffic/activity/IP data, egress pivot, availability |
| TA-09 Скомпрометированный внешний provider | Telegram/payment/SMTP/rate source или DNS/TLS path может видеть/изменять доступные ему данные | Tokens, PII, payment state, messages, backups, pricing |
| TA-10 Hosting/OS/DB insider либо вредоносный локальный процесс | Читает `.env`, DB, PHP sessions, logs, storage/backups; может менять code/state | `APP_KEY`, все encrypted secrets, admin/password hashes, database, VPN keys |
| TA-11 Supply-chain actor | Подготавливает update ZIP, библиотеку или инструкцию для owner | Выполнение PHP/SQL через доверенный update path |
| TA-12 Случайная ошибка администратора/deployment | Неверный docroot, TLS/proxy, `verify_tls=false`, backup chat, permissions, stale installer state | Массовая утечка/недоступность без злого умысла |

## 4. Entry points

| ID | Entry point | Routes/API/CLI | Обработчик и UI |
|---|---|---|---|
| EP-01 | Public web и identity | `GET /`, `/login`, `/register*`, `/password/*`, `GET /auth/tg/{token}` | `WebController` (`public/index.php:108-121`; `src/Http/WebController.php:75-235`); views login/register/reset/verify/home |
| EP-02 | User cabinet/business actions | `/cabinet*`, `/checkout/*`, `/payment/success`, `/support*`, `/instructions*` | `WebController` (`public/index.php:122-141`); `Auth::requireUser()` + CSRF в mutating handlers; cabinet/support/payment UI |
| EP-03 | Subscription capability | `GET|HEAD /s/{token}`, `GET|HEAD /s/{token}/view`, `POST /s/{token}/devices/{deviceId}/delete` | `SubscriptionController::{show,view,deleteDevice}` (`public/index.php:60-65,148-150`; controller `:25-169`); subscription UI |
| EP-04 | Telegram webhook | `POST /webhooks/telegram`, `X-Telegram-Bot-Api-Secret-Token` | `WebhookController::telegram()` → `BotService::handle()` (`public/index.php:142`; `src/Http/WebhookController.php:22-38`) |
| EP-05 | Payment webhooks | `POST /webhooks/cryptopay`, `POST /webhooks/yookassa` | `WebhookController::{cryptoPay,yooKassa}` → `PaymentService::accept*Webhook()` (`public/index.php:143-144`; controller `:41-66`) |
| EP-06 | Internal web cron | `GET /internal/cron/{secret}` | `CronController::run()` запускает jobs, payments cleanup, provisioning, 3X sync, reminders, traffic reset и backups (`public/index.php:145`; `src/Http/CronController.php:24-55`) |
| EP-07 | Admin auth/UI | `GET|POST /admin/login`, все `/admin*` routes | Section gate в `public/index.php:81-105`; `AdminController`; `views/admin/*` |
| EP-08 | Privileged uploads | `POST /admin/updates`, `/admin/backups/imports/analyze`, recheck/import; broadcast media upload | `UpdateService`, `LegacyImportService`, `BroadcastService::storeMedia()` (`public/index.php:216-217,236-247`; `src/Update/UpdateService.php`; `src/Import/LegacyImportService.php`; `src/Domain/BroadcastService.php:365-405`) |
| EP-09 | Installer | `GET|POST /install` только при отсутствующей `.env` или `APP_INSTALLED=false` | Early gate `public/index.php:22-33`; `InstallerController::{show,install}` (`src/Http/InstallerController.php:17-65`) |
| EP-10 | Outbound configurable destinations | `vpn_nodes.base_url`, `subscription_url_template`, remote subscription URL, SMTP host, configured backup Telegram chat | `AdminController::saveNode()`; `ThreeXUiClient`; `SubscriptionService`; `MailService`; `BackupService::send()` |
| EP-11 | CLI/OS scheduler | `bin/cron.php`, `bin/install.php`, `bin/make-update.php`, `bin/decrypt-backup.php`, `bin/set-telegram-webhook.php` | Доверяют OS/filesystem access; `bin/cron.php` отдельно проверяет `PHP_SAPI === cli` (`bin/cron.php:5-8`) |
| EP-12 | Persistent state/files | PDO DB, `.env`, PHP session storage, cache, logs, backups/imports/updates/news | `Database`, `Env`, native `session_start`, `Logger`, file services; доступ определяется PHP-FPM/OS permissions |

## 5. Trust boundaries

| ID | Менее доверенная сторона → доверенная сторона | Данные/активы | Фактический gate/control |
|---|---|---|---|
| TB-01 | Internet browser → front controller | Host, URI, headers, cookies, body, uploads | Host allowlist и host-specific routing (`public/index.php:42-79`); route matching `Router::dispatch()` (`src/Core/Router.php:27-60`) |
| TB-02 | Session holder → user records | `user_id`, CSRF, object IDs, profile/order/ticket input | Host-only HttpOnly SameSite=Lax cookie; CSRF token; active user lookup (`src/Core/Web.php:9-45`; `src/Core/Auth.php:11-31`) |
| TB-03 | Admin session/operator → control plane | Users, money, VPN, content, system settings | Active admin lookup, section RBAC и owner-only controller gates (`public/index.php:81-105`; `src/Core/Auth.php:40-77`; `src/Http/AdminController.php:2758-2765`) |
| TB-04 | Bearer URL holder → VPN secret domain | Subscription token, raw links, devices, activity | Token lookup and subscription scope (`src/Vpn/SubscriptionService.php:23-45,153-221,289-319`) |
| TB-05 | Telegram infrastructure → bot domain | Secret header + arbitrary update JSON | `hash_equals` secret check before `BotService::handle()` (`src/Http/WebhookController.php:22-38`) |
| TB-06 | Payment provider traffic → paid/provisioned state | Raw JSON/signature, payment ID, amount, metadata | Crypto HMAC; ЮKassa authenticated re-fetch; event ledger and transactions (`src/Payment/CryptoPayGateway.php:49-58`; `src/Payment/PaymentService.php:232-300,388-439`) |
| TB-07 | App → external providers | Bot/payment/SMTP credentials, PII, order data, messages | `HttpClient` TLS flag/timeouts/no redirects (`src/Core/HttpClient.php:15-91`); provider-specific credentials |
| TB-08 | App ↔ 3X-UI | API credentials, client UUID/subId, limits, raw links, IP/activity | Encrypted node credentials; Bearer or login/CSRF; configurable TLS verification (`src/Http/AdminController.php:472-559`; `src/Vpn/ThreeXUiClient.php:741-813`) |
| TB-09 | App → DB/filesystem | All persistent data, secrets, cache, logs | PDO prepared statements/transactions in services; OS permissions; application-level path checks in file services |
| TB-10 | Owner upload → executable code/schema/data | Update ZIP/SQL, legacy SQLite/ZIP | Owner-only controller gates; update manifest/path/hash validation; import path/size/schema checks (`src/Http/AdminController.php:1748-1956`; `src/Update/UpdateService.php:81-236`; `src/Import/LegacyImportService.php:640-830`) |
| TB-11 | Scheduler/secret holder → system tasks | jobs, provisioning, backups, external calls | `CRON_SECRET` + `hash_equals`, nonblocking `flock`; CLI SAPI check (`src/Http/CronController.php:24-55`; `bin/cron.php:5-48`) |
| TB-12 | Reverse proxy → application security decisions | Host, HTTPS/XFP, IP/XFF | XFP/XFF trusted only when `TRUST_PROXY=true`; Host is compared with configured URLs (`src/Core/Web.php:19-21,101-109`; `public/index.php:42-52`) |

## 6. Privilege boundaries

| ID | Lower privilege → higher privilege/effect | Gate | Высокоценный эффект |
|---|---|---|---|
| PB-01 | Anonymous → authenticated user | Email/password, Telegram one-time login token; session ID regeneration (`src/Domain/EmailAuthService.php:130-140`; `src/Domain/UserService.php:161-184`; `src/Core/Auth.php:33-38`) | Cabinet, orders, tickets, referrals, own subscriptions |
| PB-02 | Subscription token holder → VPN data plane | Bearer token lookup, без account session (`src/Vpn/SubscriptionService.php:23-35`) | Base64 VPN config; optional raw keys; device/activity metadata |
| PB-03 | User/Telegram identity → paid/provisioned state | Payment provider confirmation, free-plan and referral-balance business rules (`src/Payment/PaymentService.php:32-220,232-300`) | New/extended subscription, traffic/device limits, 3X-UI client |
| PB-04 | Anonymous → admin session | Username/password, fixed failure delay, session regeneration (`src/Http/AdminController.php:93-109`; `src/Core/Auth.php:80-85`) | Доступ к разрешённым admin sections |
| PB-05 | Operator → section operations | `Auth::canAdmin()` and route-to-section map (`src/Core/Auth.php:61-77`; `public/index.php:81-105`) | Users, payments/jobs, VPN, support, content, marketing либо system согласно permissions |
| PB-06 | Operator → owner-only system control | Явные `role=owner` checks/`requireOwner()` | Staff, runtime secrets, bot settings, referral policy, updates, backups/imports (`src/Http/AdminController.php:1587-1606,1748-1956,2021-2068,2242-2414,2572-2645`) |
| PB-07 | App control plane → 3X-UI data plane | Node credentials and client API | Create/update/disable/delete VPN clients, keys, limits and traffic (`src/Vpn/ThreeXUiClient.php:27-200`; `src/Vpn/ProvisioningService.php:282-325`) |
| PB-08 | Trusted update archive → application code/DB | Owner upload + manifest/path/hash/version validation | Replace PHP/config/views and execute SQL migrations (`src/Update/UpdateService.php:20-183`) |
| PB-09 | Cron secret/OS scheduler → tenant-wide automation | Path secret or CLI access + lock | Jobs, expiry/revoke, inbound/activity sync, traffic reset, scheduled full backup (`src/Http/CronController.php:24-55`; `bin/cron.php:22-48`) |
| PB-10 | OS/DB reader → all encrypted application secrets | Access to `.env` `APP_KEY` plus DB ciphertext | Decrypt runtime secrets and 3X-UI credentials through `Crypto` model (`src/Core/Crypto.php:11-60`; `src/Core/SettingsService.php:97-135`) |

Особо важная граница для следующего этапа: operator permissions секционные, а не operation-level. Например, `adjustUserReferralBalance()` доступен через section `users`, а `processReferralWithdrawal()` — через `marketing` (`public/index.php:85,90,201,222`; `src/Http/AdminController.php:1254-1282,1646-1668`). Является ли это ожидаемой политикой, из кода определить нельзя.

## 7. High-value operations

| ID | Операция | Маршрут/метод | Активы/последствия |
|---|---|---|---|
| HV-01 | Вход admin и управление staff/RBAC | `/admin/login`, `/admin/staff`; `AdminController::{login,saveStaff}` | Admin takeover, выдача role/permissions |
| HV-02 | Изменение runtime secrets/settings | `/admin/settings`, `/admin/bot-settings`; `saveSettings()`, `saveBotSettings()` | Telegram/payment/SMTP/backup secrets, system behaviour |
| HV-03 | Создание/изменение 3X-UI node | `/admin/nodes*`; `saveNode()`, `testNode()`, sync | 3X credentials, egress destination, массовые VPN actions |
| HV-04 | Принятие оплаты | Payment webhooks; `PaymentService::accept*Webhook()/markPaid()` | Paid status, referral commission, provisioning |
| HV-05 | Бесплатная или balance purchase | Checkout/Telegram callback; `createFreeOrder()`, `createReferralBalanceOrder()` | Денежный ledger и выдача VPN без provider webhook |
| HV-06 | Referral balance/withdrawal | `/admin/users/{id}/referral-balance`, `/admin/referral-withdrawals/{id}/{action}` | Создание/списание/возврат денежных обязательств |
| HV-07 | Создание/rotate/delete подписки | `/admin/users/{id}/subscriptions`, `/admin/subscriptions/{id}/{rotate|delete|limits|days|expires-at}` | Выпуск/отзыв VPN credentials, сроки и лимиты |
| HV-08 | Full backup create/download/send | `/admin/backups/full`, `/{id}/download`, `/{id}/send` | Копия DB + `.env` + APP_KEY + personal/VPN/payment data |
| HV-09 | Self-update | `/admin/updates`; `UpdateService::installUpload()` | Выполнение доверенного PHP/SQL, изменение всего приложения |
| HV-10 | Legacy import | `/admin/backups/imports*`; `LegacyImportService::import()` | Массовое создание/merge users, subscriptions и referral balance |
| HV-11 | Web/CLI cron и job retry | `/internal/cron/{secret}`, `/admin/jobs/{id}/retry`, `bin/cron.php` | Повтор внешних side effects, provisioning, broadcast, backup |
| HV-12 | Broadcast/support forum | `/admin/broadcasts`, ticket/forum handlers | Массовые Telegram/web messages, персональные обращения |
| HV-13 | User deletion | `/admin/users/{id}/delete`; `SubscriptionAdminService::deleteUser()` | Отзыв remote access и удаление связанных данных |

## 8. STRIDE-анализ поверхностей атаки

Оценка учитывает найденные статические контроли, но остаётся предварительной до профильных local tests.

| ID | Поверхность и основной сценарий | STRIDE | Найденные контроли/доказательство | L | I | Risk | Класс | ASVS 5.0 focus |
|---|---|---|---|---:|---:|---:|---|---|
| TM-01 | **Public auth, registration, reset, magic login.** Credential stuffing, перебор admin/user passwords/codes, утечка одноразового login token, более слабый recovery path. Активы A-01/A-02. | S, E, D | Password API; verification code hash/expiry/5 attempts; hashed single-use Telegram tokens; CSRF; session regeneration (`EmailAuthService.php:24-83,130-211`; `UserService.php:161-184`; `Auth.php:33-38,80-85`). В `AdminController::login()` есть только фиксированная задержка ошибки (`:93-109`); persisted rate limit в просмотренных auth paths не найден. | 4 | 4 | 16 | Потенциальный риск | V6 Authentication; V7 Session Management; V13 Configuration |
| TM-02 | **Authenticated cabinet/object actions.** Подмена subscription/order/ticket IDs, CSRF, повтор business action или обход ownership в одном из многочисленных handlers. Активы A-01/A-03/A-06/A-08/A-09. | S, T, E, R | `Auth::requireUser()` и `Web::requireCsrf()`; примеры ownership: payment result `public_id AND user_id`, tickets `user_id`, Telegram device delete `subscription.id AND user_id` (`WebController.php:485-587,590-675`; `BotService.php:1028-1068`). Полная route-to-object матрица ещё не проверена. | 3 | 4 | 12 | Потенциальный риск | V2 Validation and Business Logic; V3 Web Frontend; V8 Authorization |
| TM-03 | **Admin login/session.** Brute force, session theft/fixation, stale session, отсутствие re-authentication перед sensitive operation. Активы A-02/A-11/A-12/A-14. | S, E | Active admin DB lookup на каждом request; password hash; session ID regeneration; HttpOnly/SameSite=Lax/conditional Secure cookie; current password нужен только для profile password change (`Auth.php:40-59,80-96`; `Web.php:9-25`; `AdminController.php:93-109,2077-2097`). Production session handler, idle/max lifetime, MFA и anti-automation не определены. | 4 | 5 | 20 | Потенциальный риск + отсутствие информации | V6 Authentication; V7 Session Management |
| TM-04 | **Admin RBAC/privilege separation.** Operator вызывает более сильную operation внутри разрешённой section или получает legacy fallback при нуле permission rows. Активы A-02/A-05/A-06/A-09/A-10/A-12/A-14. | E, T, R | Central path-to-section gate; owner-only checks; audit writes (`public/index.php:81-105`; `AdminController.php:2744-2765`). `Auth::canAdmin()` при нуле rows разрешает operator все sections кроме `staff` (`Auth.php:61-77`). Достижимость legacy state и ожидаемая operation-level policy не установлены. | 3 | 5 | 15 | Потенциальный риск | V8 Authorization; V15 Secure Coding and Architecture; V16 Logging |
| TM-05 | **Subscription bearer capability.** Утечка URL через сообщения, screenshots, browser history, proxy/access logs или compromised client даёт VPN config и metadata. Token holder не обязан иметь account. Активы A-03/A-04/A-08. | S, I, T, D | Высокоэнтропийный `Id::token(16)`; token-scoped DB queries; rotation сначала отзывает remote accesses; device delete scoped to subscription и требует CSRF (`Id.php:23-26`; `SubscriptionService.php:23-45,289-319`; `SubscriptionAdminService.php:174-208`; `SubscriptionController.php:157-169`). HTML-view может показывать devices/activity и, при `show_keys`, raw keys (`SubscriptionController.php:103-124`). | 4 | 5 | 20 | Потенциальный риск, частично inherent capability risk | V7 Session Management; V8 Authorization; V14 Data Protection |
| TM-06 | **Telegram webhook, callbacks, forum and magic links.** Spoofed update при утечке webhook secret/bot token, callback tampering, захват Telegram account, смешение support forum/user identity. Активы A-01/A-07/A-08/A-09. | S, T, I, R, D | Secret header + `hash_equals`; bot связывает private/callback actions с `from.id`; ticket/device callbacks повторно проверяют user ownership (`WebhookController.php:22-38`; `BotService.php:56-83,126-158,283-486,1028-1068`). Bot token используется только для HTTPS Bot API (`TelegramApi.php:22-41`). Полная authorization matrix всех callbacks/forum commands не проверена. | 3 | 5 | 15 | Потенциальный риск | V4 API and Web Service; V6 Authentication; V8 Authorization; V12 Secure Communication |
| TM-07 | **Payment webhooks.** Forged/replayed/out-of-order event, mismatch amount/currency/order metadata или duplicate completion приводит к бесплатной выдаче/неверному cancel. Активы A-06/A-04/A-09. | S, T, R, E | Crypto HMAC по raw body; amount/currency/payload checks. ЮKassa event перепроверяется authenticated `getPayment`, затем metadata/amount/status. Unique `webhook_events` claim и transactional paid transition (`CryptoPayGateway.php:49-58`; `PaymentService.php:232-300,388-439`). Нужны concurrency/failure tests по всем payable kinds. | 2 | 5 | 10 | Потенциальный риск при сильных найденных контролях | V2 Validation and Business Logic; V4 API and Web Service; V11 Cryptography; V15 Safe Concurrency |
| TM-08 | **Money/referral state and free flows.** Double spend, race, replay, неверная attribution/commission, злоупотребление admin adjustment/withdrawal. Активы A-06/A-09. | T, R, E | `FOR UPDATE`/transactions и ledger для balance purchase, commission и withdrawal (`PaymentService.php:99-220`; `ReferralService.php:66-135,288-387`). Admin mutations пишут audit (`AdminController.php:1254-1282,1646-1668`). Operation-level privilege policy и все race/error transitions ещё не проверены. | 3 | 5 | 15 | Потенциальный риск | V2 Validation and Business Logic; V8 Authorization; V15 Safe Concurrency; V16 Logging |
| TM-09 | **3X-UI node configuration and egress.** Operator/owner или compromised node задаёт hostile URL, private-network destination, отключает TLS, возвращает malicious/oversized data или получает credentials. Активы A-04/A-05/A-08/A-13. | S, T, I, D, E | Admin+CSRF; credentials AES-GCM encrypted; cURL redirects disabled/timeouts set; TLS flag applied (`AdminController.php:472-559`; `HttpClient.php:15-91`; `ThreeXUiClient.php:741-813`). `base_url` проверяется как generic URL, private ranges/schemes/DNS rebinding allowlist в просмотренном path не найдены; `verify_tls` может быть выключен. | 3 | 5 | 15 | Потенциальный риск | V2 Validation; V4 API; V11 Cryptography; V12 Secure Communication; V13 Configuration |
| TM-10 | **Secrets and `APP_KEY`.** Чтение `.env` + DB раскрывает все reversible secrets; потеря/замена APP_KEY делает secrets недоступными либо позволяет tampering при полном host compromise. Активы A-05/A-07/A-11/A-12/A-13. | I, T, E, D | AES-256-GCM с random IV/tag; APP_KEY required; installer генерирует 32 random bytes и chmod 0640; nginx example закрывает dotfiles (`Crypto.php:11-60`; `InstallerController.php:85-112`; `deploy/nginx-vpn-cabinet.conf:9-14`). Key и ciphertext co-located на одном host; rotation/HSM/KMS model не найден. | 3 | 5 | 15 | Потенциальный риск + hardening | V11 Cryptography; V13 Configuration; V14 Data Protection |
| TM-11 | **Database and persistent files.** SQL injection/dynamic SQL, excessive DB privilege, SQLite/storage exposure или privileged migration damages all state. Активы A-01–A-14. | T, I, D, E | Типовые paths используют PDO prepared statements/transactions (`Auth.php:18-20,47-49`; `SubscriptionService.php:25-35`; `PaymentService.php:57-67`). Update migrations намеренно исполняются через `PDO::exec()` после owner upload (`UpdateService.php:163-171`). Полная SQL construction inventory и production DB grants не проверены. | 2 | 5 | 10 | Потенциальный риск + отсутствие информации | V1 Encoding and Sanitization; V2 Validation; V8 Authorization; V13 Configuration; V14 Data Protection |
| TM-12 | **Full backup lifecycle/download/Telegram.** Backup theft, weak/reused password, wrong chat, excessive retention или failure to restore. Full backup contains DB and `.env`, следовательно APP_KEY и все decryptable assets. | I, T, R, D | Owner-only controller gates; PBKDF2 200k + AES-256-GCM; password not included in archive; realpath confinement; retention cleanup (`AdminController.php:1773-1956`; `BackupService.php:49-95,142-239,242-317,369-449`). Encryption password itself хранится encrypted под APP_KEY; production permissions/chat/restore proof отсутствуют. | 3 | 5 | 15 | Потенциальный риск + отсутствие информации | V5 File Handling; V11 Cryptography; V12 Communication; V14 Data Protection |
| TM-13 | **Self-update supply chain.** Owner загружает подменённый ZIP; hashes доказывают целостность относительно самого manifest, но не издателя. Trusted archive получает PHP/SQL execution. Partial migration/file failure создаёт inconsistent state. | S, T, E, D, R | Owner-only + CSRF; product/version/path/hash checks; blocked paths; file backup, maintenance lock and file rollback (`AdminController.php:1748-1768`; `UpdateService.php:20-236`). Отдельная signature/authenticity policy и rollback DB migrations в коде не найдены. | 3 | 5 | 15 | Потенциальный риск | V5 File Handling; V11 Cryptography; V15 Secure Architecture/Supply Chain; V16 Logging |
| TM-14 | **Legacy import and media/file upload.** Crafted ZIP/SQLite/media вызывает parser/resource abuse, path traversal, mass data tampering или unsafe content delivery. | T, I, D, E | Import owner-only; file/DB size limits; extension/path checks; streamed extraction только `vpn_bot.db`; SQLite integrity/schema/max-user checks (`LegacyImportService.php:640-830`). Broadcast media проверяет upload/MIME/size и random filename (`BroadcastService.php:365-405`). Fuzz/resource and content-safety tests не проводились. | 3 | 4 | 12 | Потенциальный риск | V5 File Handling; V2 Validation; V13 Configuration |
| TM-15 | **Cron and job queue.** Утёкший path-secret позволяет repeatedly запускать tenant-wide tasks; crafted/stale DB job повторяет external side effects; secret попадает в access logs/history. | S, T, R, D, E | 32-byte random cron secret from installer; `hash_equals`; wrong secret 404; `flock`; transactional claim, retry/backoff и known job types (`InstallerController.php:85-87`; `CronController.php:24-55`; `JobWorker.php:25-98`). HTTP route использует GET и secret в path; reverse-proxy log policy неизвестна. | 3 | 5 | 15 | Потенциальный риск + отсутствие информации | V4 API; V13 Configuration; V15 Safe Concurrency; V16 Logging |
| TM-16 | **HTML/DOM/Telegram output and admin content.** Stored/reflected XSS, unsafe URL scheme, Telegram HTML injection или malicious media/button link через tickets, FAQ, instructions, broadcasts, provider/node messages. | T, I, S, E | `Web::escape()`; representative views escape ticket/subscription/admin values; ticket JS использует `textContent`; Telegram helpers escape values in ticket/broadcast/bot paths (`Web.php:112-115`; `views/support/show.php`; `public/assets/tickets.js:38-79,114-130`; `TicketService.php:460`; `BroadcastService.php:417`; `BotService.php:1294`). Full sink/source review не выполнен; CSP header в `public/index.php:17-20` не задан. | 3 | 4 | 12 | Потенциальный риск; CSP — hardening | V1 Encoding and Sanitization; V3 Web Frontend; V4 API |
| TM-17 | **Installer/deployment/host/proxy.** Ошибочный docroot раскрывает storage/.env; stale `APP_INSTALLED` открывает installer; неверные TLS/XFP/XFF/Host settings ослабляют Secure cookie, logging и domain isolation. | S, I, T, E | Early installer gate; installed check требует `.env` + flag; atomic `.env` rename/chmod; host allowlist при distinct hosts; nginx denies dotfiles and env/sql/log/ini (`public/index.php:22-79`; `InstallerController.php:27-121,205-208`; `deploy/nginx-vpn-cabinet.conf:1-14`). Полная aaPanel/Nginx/PHP-FPM/TLS/ACL конфигурация отсутствует. | 3 | 5 | 15 | Потенциальный риск + отсутствие информации | V3 Web Frontend; V12 Communication; V13 Configuration; V14 Data Protection |
| TM-18 | **Logging, audit and repudiation.** Чувствительные provider/node exception details попадают в logs; важных действий нет в audit; attacker стирает/изменяет локальные logs; нет alerting. | R, I, T | `audit_log` helper фиксирует admin/action/entity/context/IP для части mutations (`AdminController.php:2744-2755`; `database/schema.sql:586-599`). `Logger` пишет raw message/context в local `storage/logs/app.log`; global handler пишет trace (`Logger.php:24-34`; `bootstrap.php:33-40`). Coverage, redaction, access, retention и monitoring не определены. | 3 | 4 | 12 | Потенциальный риск + hardening/отсутствие информации | V14 Data Protection; V16 Security Logging and Error Handling |
| TM-19 | **Availability and dependency/resource exhaustion.** Flood auth/webhooks/subscription endpoints; large/slow upstream responses; repeated diagnostics/cron/uploads; external outage blocks provisioning/payment/Telegram. | D | Upload limits для update/import/media; cURL connect/total timeout and no redirects; subscription cache; cron lock; queue retry/backoff (`UpdateService.php:20-31`; `LegacyImportService.php:640-650`; `HttpClient.php:41-50`; `SubscriptionService.php:159-166`; `JobWorker.php:25-50`). Общий persisted rate limit, WAF/CDN, response-size caps и production capacity не найдены/неизвестны. | 4 | 4 | 16 | Потенциальный риск + отсутствие информации | V2 Validation/Business Logic; V4 API; V5 File Handling; V13 Configuration; V15 Architecture |

## 9. STRIDE coverage summary

| STRIDE | Наиболее важные сценарии | Главные активы | Следующая проверка |
|---|---|---|---|
| Spoofing | User/admin credential abuse, stolen subscription capability, forged Telegram/payment/cron caller, fake 3X-UI node | A-01–A-07, A-12 | TM-01, TM-03, TM-05–TM-07, TM-09, TM-15 |
| Tampering | Payment/referral state, VPN limits/keys, update/import contents, DB/jobs, content | A-04, A-06, A-09, A-13, A-14 | TM-04, TM-07–TM-09, TM-11, TM-13–TM-16 |
| Repudiation | Admin money/VPN actions, webhook/job retries, backup/update/import, external provider actions | A-02, A-06, A-09, A-10, A-14 | TM-04, TM-07–TM-08, TM-12–TM-15, TM-18 |
| Information disclosure | Subscription URLs/raw links, APP_KEY/secrets, backups, PII/tickets/IP, logs/provider payload | A-03–A-05, A-07–A-13 | TM-05–TM-06, TM-09–TM-12, TM-16–TM-18 |
| Denial of service | Auth/webhook floods, slow 3X-UI/SMTP/providers, cron overlap, large uploads/backups/imports | Все operational assets | TM-01, TM-06, TM-09, TM-12–TM-15, TM-17, TM-19 |
| Elevation of privilege | Operator section abuse/legacy fallback, owner session compromise, update execution, host/APP_KEY access | A-02, A-05, A-09–A-14 | TM-03–TM-04, TM-09–TM-10, TM-13, TM-15, TM-17 |

## 10. ASVS 5.0 focus map

| ASVS area | Применение к VPN Cabinet | Evidence/follow-up |
|---|---|---|
| V1 Encoding and Sanitization | HTML attributes/body, Telegram HTML, dynamic SQL/URLs | `Web::escape`, template/JS/Telegram sinks; TM-11/TM-16 |
| V2 Validation and Business Logic | Prices, free periods, referral ledger, device/traffic limits, webhook transitions | Payment/referral/subscription services; TM-02/TM-07/TM-08/TM-19 |
| V3 Web Frontend Security | CSRF, cookies, browser headers, unsafe links, CSP | `Web::requireCsrf`, session cookie flags, `public/index.php:17-20`; TM-02/TM-03/TM-16/TM-17 |
| V4 API and Web Service | Telegram/payment webhooks, 3X-UI APIs, internal cron | TM-06/TM-07/TM-09/TM-15 |
| V5 File Handling | Update/import/media/backups/downloads | TM-12–TM-14 |
| V6 Authentication | Email/admin/password reset/Telegram magic link, anti-automation | TM-01/TM-03 |
| V7 Session Management | Native PHP sessions, rotation, cookie flags, expiry/re-auth; bearer capabilities where applicable | TM-01/TM-03/TM-05 |
| V8 Authorization | User ownership, section RBAC, owner-only operations, capability scope | TM-02/TM-04/TM-05/TM-08 |
| V11 Cryptography | APP_KEY AES-GCM, webhook HMAC, backup PBKDF2/AES-GCM, password/token generation | TM-07/TM-10/TM-12/TM-13 |
| V12 Secure Communication | TLS to 3X-UI/Telegram/payment/SMTP, proxy/TLS deployment | TM-06/TM-09/TM-12/TM-17 |
| V13 Configuration | Host split, `TRUST_PROXY`, filesystem/DB grants, rate/resource limits, TLS flags | TM-01/TM-09/TM-15/TM-17/TM-19 |
| V14 Data Protection | PII, raw VPN links, provider payloads, logs, retention, backups | TM-05/TM-10–TM-12/TM-18 |
| V15 Secure Coding and Architecture | Threat model, safe concurrency, update supply chain, dependency/resource assumptions | TM-07/TM-08/TM-13–TM-15/TM-19 |
| V16 Security Logging and Error Handling | Admin audit, webhook/job errors, redaction, alerting and retention | TM-07/TM-08/TM-13/TM-15/TM-18 |

V9 Self-contained Tokens, V10 OAuth/OIDC и V17 WebRTC не являются основными областями текущей реализации: найденные login/subscription tokens — opaque random capabilities, OAuth/OIDC и WebRTC routes не обнаружены.

## 11. Разделение выводов

### 11.1. Подтверждённые уязвимости

На этапе threat modeling **не подтверждены**. Поэтому vulnerability cards с Severity/CWE/OWASP category, exploit conditions, fix и regression test не создавались.

### 11.2. Потенциальные риски

1. `TM-03` — Internet-facing admin auth/session без найденного persisted anti-automation и без подтверждённых MFA/session lifetime/re-auth controls.
2. `TM-04` — section-level RBAC, legacy zero-permission fallback и необходимость проверить operation-level least privilege.
3. `TM-05` — subscription URL является высокоценным bearer capability и открывает больше, чем только opaque account metadata.
4. `TM-07/TM-08` — payment/referral state требует local replay/concurrency/out-of-order проверки по всем order types.
5. `TM-09` — admin-configured/3X-derived egress, optional TLS disable и доверие к remote node responses.
6. `TM-10/TM-12` — APP_KEY, DB и full backup образуют единый high-impact secret cluster.
7. `TM-13` — update manifest integrity не равна publisher authenticity; trusted archive получает code/SQL execution.
8. `TM-15` — tenant-wide cron защищён bearer secret в URL и нуждается в log/replay/availability review.
9. `TM-16` — многочисленные HTML/Telegram/content sinks требуют отдельной полной output-encoding проверки.
10. `TM-19` — Internet и integration surfaces требуют capacity/rate/resource review.

### 11.3. Hardening-рекомендации

- Рассмотреть MFA для owner/admin, documented session idle/max lifetime и step-up/re-authentication для backups, updates, staff, secrets и money adjustments.
- Перейти к deny-by-default operation-level permission map; отдельно документировать, кто вправе менять referral balance и обрабатывать withdrawals.
- Сформировать policy для subscription capability: redaction в access logs, минимальный scope HTML-view, rotation/revocation, `Referrer-Policy: no-referrer` на subscription host и cache-control на всех token responses.
- Ввести egress policy для node/SMTP/derived URLs: только `https` (кроме явно локальных test profiles), private/link-local/metadata ranges, DNS rebinding и response-size limits.
- Подписывать update manifest доверенным offline publisher key; проверять signature до распаковки/замены файлов.
- Хранить backup password вне того же trust domain, что APP_KEY/DB; документировать controlled restore drills и Telegram chat ownership.
- Добавить CSP, централизованный contextual output policy и автоматический sink inventory.
- Ввести structured security logging с redaction, immutable/remote retention и alerting по auth/admin/payment/update/backup событиям.
- Предпочесть CLI cron; если web cron нужен, исключить secret-bearing URI из access logs и ограничить source/network layer.

### 11.4. Отсутствие информации

По локальному пакету нельзя установить:

- реальную aaPanel/Nginx/PHP-FPM/TLS конфигурацию, document root, ownership/modes, WAF/rate limiting и network ACL;
- PHP session handler, session file permissions, idle/max lifetime, concurrent-session policy и production cookie behaviour за reverse proxy;
- production DB grants, encryption at rest, backups хоста и доступ операторов hosting/DB;
- фактические версии/настройки 3X-UI, поддержку `limitIp`/`limitHwid`, TLS certificates и network placement;
- redaction/retention в reverse-proxy, PHP, application, DB и external provider logs;
- webhook registration, Telegram bot permissions/forum ownership, backup Telegram chat ownership;
- production cron schedule, access-log treatment path-secret и реальную concurrency/capacity;
- live delivery/availability/contract of Telegram, Crypto Pay, ЮKassa, SMTP и Сбер;
- успешный restore full backup и rollback update с применёнными DB migrations;
- прохождение `tests/run.php` на PHP 8.2/MySQL в текущей среде.

## 12. Передать следующему этапу

Это не подтверждённые уязвимости; не начинать их параллельный полный аудит вне назначенного этапа.

1. Проверить `Auth::canAdmin()` zero-row operator fallback и полную route → section → method privilege matrix (`src/Core/Auth.php:61-77`; `public/index.php:81-105`).
2. Отдельно утвердить business policy для `adjustUserReferralBalance()` и `processReferralWithdrawal()`: сейчас они доступны operator с `users` или `marketing`, а не только owner (`src/Http/AdminController.php:1254-1282,1646-1668`).
3. Формализовать scope subscription capability: raw subscription, HTML metadata, devices/activity, optional keys, device delete и leakage channels (`src/Http/SubscriptionController.php:25-169`).
4. Проверить publisher authenticity update ZIP и controlled rollback после частично применённой DB migration (`src/Update/UpdateService.php:81-183`).
5. Провести local-only SSRF/egress/TLS tests для `vpn_nodes.base_url`, configured/discovered subscription URL и SMTP; не обращаться к чужим серверам.
6. Проверить, не попадает ли `CRON_SECRET` из URL в Nginx/aaPanel logs, browser history, monitoring или support diagnostics.
7. Провести full source/sink review HTML, attributes, URLs, Telegram HTML, media и error messages; наличие `Web::escape()` не доказывает полноту.
8. Провести data lifecycle review для raw links, provider/webhook payloads, connection IP/HWID, tickets, logs, tombstones, imports и backups.

## 13. Приоритет проверки

### P0 — сначала

1. **Admin authentication/session/RBAC:** local credential-abuse tests, session fixation/rotation/expiry, re-auth для high-value operations, zero-row operator, все section/owner gates. Сценарии `TM-03`, `TM-04`.
2. **Subscription capability:** token entropy/lookup/timing, leakage/redaction/cache/referrer, HTML scope, cross-subscription device deletion, rotate/revoke/tombstone consistency. `TM-05`.
3. **Payment + referral integrity:** local fake gateways; invalid signature, mismatch amount/currency/metadata, replay, out-of-order cancel/success, duplicate events, concurrent completion, every payable kind, balance double-spend and withdrawal races. `TM-07`, `TM-08`.
4. **3X-UI trust/egress:** local fake endpoints only; URL schemes, loopback/private/link-local/metadata addresses, DNS changes, TLS off, credential forwarding, response size, hostile links/payloads, multi-node rollback. `TM-09`.
5. **Secrets/backups/update:** `.env`/storage permissions, APP_KEY dependency, backup tamper/wrong-password/controlled restore, owner download/send, signed update policy, partial file/migration failure and rollback. `TM-10`, `TM-12`, `TM-13`.
6. **Installer/cron operational boundary:** installed-state drift, docroot, proxy/Host/XFP/XFF, cron secret logging/replay and scheduler permissions. `TM-15`, `TM-17`.

### P1 — после P0

1. Полная user/Telegram object-authorization matrix для subscriptions, add-ons, catalog, tickets, promo/referral callbacks (`TM-02`, `TM-06`).
2. Полный XSS/HTML attribute/URL/Telegram parse-mode review и local browser regression tests (`TM-16`).
3. SQL construction, mass assignment, fresh schema vs migrations и MySQL/SQLite parity (`TM-11`).
4. Crafted update/import/media ZIP/SQLite/file corpus, resource limits и staging cleanup (`TM-13`, `TM-14`).
5. Queue idempotency, stuck jobs, retry external side effects, broadcast batches и provisioning consistency (`TM-15`).
6. Auth/webhook/subscription/upload resource exhaustion и provider outage degradation (`TM-01`, `TM-06`, `TM-19`).
7. Audit coverage/redaction: money, VPN, secrets, updates, backups, imports, staff, webhook and cron events (`TM-18`).

### P2 — hardening и эксплуатационная зрелость

1. CSP и дополнительные browser policies; dependency/vendor provenance и SBOM.
2. Centralized immutable logs, alerting, dashboards с `unknown/error`, retention и privacy policy.
3. Formal data classification/retention/deletion для PII, IP/HWID, provider payloads, tombstones и backups.
4. Periodic restore/update disaster-recovery drill, secret rotation runbooks, incident response и access review.
5. Production DNS/TLS/aaPanel/PHP-FPM/DB/network review и repeatable deployment baseline.

## Итог

Наивысшая концентрация риска находится не в одной endpoint-функции, а на пересечении пяти control planes: admin/RBAC, bearer subscription, payments/referral ledger, 3X-UI egress и APP_KEY/backups/update. Следующий этап должен начинаться с P0-проверок на локальном экземпляре и fake integrations. До их выполнения описанные сценарии остаются потенциальными рисками, а не подтверждёнными уязвимостями.
