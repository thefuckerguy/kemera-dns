# VPN Cabinet: фактическая архитектурная карта

Дата инвентаризации: 2026-08-25  
Объект: исходный код `vpn-cabinet-aaPanel-v0.3.42`  
Назначение: входная карта для последующих security-аудитов, без активного тестирования внешних систем.

## 0. Метод и границы вывода

- README не использовался как доказательство реализации. Выводы ниже основаны на исполняемом PHP/JS-коде, SQL-схемах, шаблонах, конфигурации и deploy-файле.
- Никакие production-файлы не изменялись; добавлен только этот отчёт.
- Внешние серверы не опрашивались. Сетевые интеграции установлены статически по коду.
- Полный поиск уязвимостей в этот этап не входил. **Подтверждённые уязвимости в рамках этой инвентаризации не заявляются.** Неоднозначные места перечислены в разделе «Передать следующему этапу» как предмет проверки, а не как уязвимости.
- Основной источник HTTP-карты — `public/index.php:22-258`; механизм сопоставления — `Vpn\Cabinet\Core\Router::{get,post,dispatch}` (`src/Core/Router.php:12-60`). Для `HEAD` применяется обработчик `GET` (`Router::dispatch`, строки 27-33).

## 1. Архитектура приложения

### 1.1. Общая модель

Проект — серверный PHP 8.2 монолит без внешнего MVC-фреймворка:

1. Nginx/aaPanel направляет отсутствующие статические пути в `public/index.php`; document root должен указывать на `public` (`deploy/nginx-vpn-cabinet.conf:1-7`).
2. `public/index.php` является единым web front controller: загружает bootstrap, разделяет запросы по host, регистрирует маршруты, применяет верхнеуровневую admin-авторизацию и передаёт запрос в `Router` (`public/index.php:5-15,35-105,258`).
3. `bootstrap.php` регистрирует автозагрузку namespace `Vpn\Cabinet\`, читает `.env`, загружает `config/app.php`, настраивает ошибки/логирование, PDO и runtime-настройки из БД (`bootstrap.php:11-31,33-73`).
4. Контроллеры `src/Http/*Controller.php` принимают HTTP-ввод, вызывают доменные/интеграционные сервисы и возвращают PHP-view, JSON, redirect, subscription payload или файл.
5. `src/Domain`, `src/Payment`, `src/Vpn`, `src/Telegram`, `src/Backup`, `src/Import`, `src/Update`, `src/Queue` содержат бизнес-процессы и адаптеры внешних систем.
6. Данные хранятся через PDO в SQLite либо MySQL (`src/Core/Database.php:21-58`); схема продублирована в `database/schema.sql` и `database/schema.sqlite.sql`.
7. UI — server-rendered PHP-шаблоны из `views`, дополненные локальными CSS/JS/font/image/vendor assets из `public/assets`. `View::render`/`View::partial` выбирают шаблон внутри `views` (`src/Core/View.php`), а layout получает уже собранный `$content` (`views/layouts/app.php:39-47`).
8. Background-обработка запускается CLI-cron либо секретным HTTP cron-route и использует БД-очередь `jobs` (`bin/cron.php:22-48`; `src/Http/CronController.php:24-55`; `src/Queue/JobWorker.php:25-98`).

### 1.2. Логические слои и ответственность

| Слой | Фактические компоненты | Ответственность и доказательство |
|---|---|---|
| Entry/deploy | `deploy/nginx-vpn-cabinet.conf`, `public/index.php`, `bootstrap.php` | Nginx rewrite и лимит тела; installer gate; host routing; security headers; bootstrap и global error handler (`deploy/...:4-14`; `public/index.php:17-33,42-105`; `bootstrap.php:25-73`). |
| Core | `Router`, `Auth`, `Web`, `Database`, `Config`, `Env`, `Crypto`, `SettingsService`, `HttpClient`, `MailService`, `Logger`, `View` | Маршрутизация, session/CSRF, PDO, env/runtime config, AES-GCM, HTTP/SMTP, логирование и rendering. |
| HTTP | `WebController`, `AdminController`, `SubscriptionController`, `WebhookController`, `CronController`, `InstallerController` | Границы public/user/admin/subscription/webhook/internal/installer. Маршрут→метод задан в `public/index.php:108-256`. |
| Domain | `UserService`, `EmailAuthService`, `TicketService`, `ReferralService`, `PromoCodeService`, `BroadcastService`, `BotMenuService`, `BotTextService`, `SubscriptionReminderService`, `AutoDemoService` и др. | Пользователи, email-auth, поддержка, партнёрка, промокоды, рассылки, контент бота, напоминания и demo. |
| VPN | `ProvisioningService`, `SubscriptionService`, `SubscriptionAdminService`, `ThreeXUiClient`, `InboundSyncService`, `ConnectionActivityService`, `TrafficResetService`, `ExpiredSubscriptionCleanupService` | Выдача/изменение/отзыв доступов, публичная подписка, 3X-UI, статистика подключений, сброс трафика, cleanup. |
| Payments | `PaymentService`, `CryptoPayGateway`, `YooKassaGateway`, `DeviceUpgradeService`, `TrafficAddonService`, `SubscriptionRenewalService`, `CatalogService`, `SberUsdtPricingService` | Создание и завершение основного заказа и add-on заказов; вебхуки; расчёт RUB по Sber USD sell rate. |
| Telegram | `TelegramApi`, `BotService`, `BotAccessGate`; также `TicketService`, `BroadcastService` | Telegram Bot API, команды/callbacks, magic-link, support forum, captcha/channel gate, уведомления/рассылки. |
| Operations | `JobWorker`, `BackupService`, `LegacyImportService`, `UpdateService`, `bin/*` | Очередь, резервирование, legacy-import, self-update, install/webhook/backup CLI. |

### 1.3. Host-модель

Конфигурация содержит `CABINET_URL`, `ADMIN_URL`, `SUBSCRIPTION_URL` (`config/app.php:12-15`). `public/index.php:42-52` извлекает их host и, если hosts различаются, возвращает `421` для неизвестного Host. Далее:

- subscription host получает только `/health`, `/s/{token}`, `/s/{token}/view`, `/s/{token}/devices/{deviceId}/delete` (`public/index.php:60-67`);
- admin host перенаправляет `/` на `/admin` и отклоняет не-`/admin` пути (`public/index.php:69-75`);
- cabinet host отклоняет `/admin*` (`public/index.php:76-79`);
- при локальном/совмещённом host подписочные endpoints также регистрируются в общем router (`public/index.php:147-151`).

Это логическое разделение реализовано в приложении и предполагает три сайта/virtual hosts с общим document root по deploy-примеру (`deploy/nginx-vpn-cabinet.conf:1-2`).

## 2. Внешние системы и инфраструктурные зависимости

| Система | Направление и протокол | Кодовая точка | Передаваемые данные / credential |
|---|---|---|---|
| Telegram Bot API | Исходящий HTTPS к `https://api.telegram.org/bot{token}/{method}` | `TelegramApi::call` (`src/Telegram/TelegramApi.php:22-41`); методы `sendMessage`, media, forum, copy/forward, setWebhook, getChat/getChatMember (`:44-242`) | Bot token в URL; chat/user/message/thread IDs; тексты, media URL/файлы, reply markup. |
| Telegram webhook | Входящий POST | `/webhooks/telegram` → `WebhookController::telegram` → `BotService::handle` (`public/index.php:142`; `src/Http/WebhookController.php:22-38`) | JSON update; `X-Telegram-Bot-Api-Secret-Token`. |
| Telegram support forum | Двунаправленно через Bot API | `TicketService::{create,addUserMessage,addOperatorMessage,close}` (`src/Domain/TicketService.php:24-79,80-198,200-231`) | Тексты/медиа обращений, forum topic/thread IDs, Telegram message IDs. |
| 3X-UI | Исходящий HTTPS/HTTP, modern и legacy panel API; также чтение public subscription URL | `ThreeXUiClient` (`src/Vpn/ThreeXUiClient.php:27-188,238-404,617-813`) | Bearer token либо username/password→cookie+CSRF; client UUID/email/subId, inbound IDs, лимиты, expiry, flow; ответы links/traffic/IP/activity. |
| Crypto Pay | Исходящий HTTPS createInvoice и входящий webhook | `CryptoPayGateway::{createInvoice,verifyWebhook}` (`src/Payment/CryptoPayGateway.php:17-58`); `/webhooks/cryptopay` (`public/index.php:143`) | `Crypto-Pay-API-Token`, invoice payload; webhook raw JSON и HMAC signature. API base URL задаётся конфигурацией (`config/app.php:39-42`). |
| YooKassa | Исходящий HTTPS create/get payment и входящий notification | `YooKassaGateway::{createPayment,getPayment}` (`src/Payment/YooKassaGateway.php:19-105`); `PaymentService::acceptYooKassaWebhook` (`src/Payment/PaymentService.php:269-329`); route `public/index.php:144` | HTTP Basic `shop_id:secret_key`, idempotence key, amount/receipt/customer email/metadata; notification затем перепроверяется GET payment. |
| SMTP-сервер или PHP mail transport | Исходящий SMTP(S)/STARTTLS либо локальная `mail()` | `MailService::send` (`src/Core/MailService.php:11-88`) | SMTP host/port/encryption/username/password; адрес, subject, plain-text body. |
| Сбер public rates | Исходящий HTTPS GET | URL задан `config/app.php:72-80`; `SberUsdtPricingService::refresh` (`src/Payment/SberUsdtPricingService.php:27-102`) | Fixed URL и HTTP headers; ответ курса используется для планов/периодов/каталога (`SberUsdtPricingService::applyRate`, строки 158-187). |
| Почтовая инфраструктура хоста | Локальная/внешняя в зависимости от PHP-конфигурации | fallback `mail()` в `MailService::send` | Реальный MTA/relay из кода определить нельзя. |
| MySQL | TCP к настроенному DB host либо локально | `Database::connection` (`src/Core/Database.php:42-58`) | DB host/name/user/password, SQL и данные приложения. Альтернатива — локальный SQLite. |
| Nginx + PHP-FPM/aaPanel | Входящий HTTP и исполнение PHP | `deploy/nginx-vpn-cabinet.conf:1-14`, front controller | Host, URI, headers, body, uploaded files; точная PHP-FPM stanza отсутствует в изученном deploy-файле. |
| Пользовательские VPN-клиенты | Входящий GET/HEAD subscription URL | `SubscriptionController::show` → `SubscriptionService::clientPayload` (`src/Http/SubscriptionController.php:25-69`; `src/Vpn/SubscriptionService.php:153-221`) | Capability token в path, User-Agent, IP, HWID/device headers; ответ — base64 subscription. |

Также `SubscriptionController::view` генерирует client-side URL-схемы для Karing, Hiddify, v2rayNG и INCY, а subscription-view выводит их как ссылки; серверного API-взаимодействия с этими приложениями не найдено (`src/Http/SubscriptionController.php:125-154`; `views/subscription/show.php:138-146`).

## 3. Полная карта HTTP-маршрутов

Общие свойства:

- Security headers задаются всем запросам после bootstrap (`public/index.php:17-20`).
- Все state-changing browser routes ниже используют `Web::requireCsrf`, если отдельно не указано; token хранится в session и сверяется `hash_equals` (`src/Core/Web.php:28-45`).
- `Auth::requireUser` и `Auth::requireAdmin` делают повторный lookup активного пользователя/администратора в БД (`src/Core/Auth.php:11-59`).
- В таблицах обработчик указан как метод класса; доказательство route→handler — `public/index.php`.

### 3.1. Public и session actions

| Method | Route | Handler | Контроль / UI |
|---|---|---|---|
| GET | `/` | `WebController::home` | Public landing/plans/news; `public/index.php:108`, `views/home.php`. |
| GET | `/login` | `WebController::login` | Public login view; `:109`, `views/login.php`. |
| POST | `/login/email` | `WebController::emailLogin` | CSRF; email/password auth; `:110`, controller `:95-104`. |
| GET/POST | `/password/forgot` | `forgotPasswordForm` / `requestPasswordReset` | POST CSRF; email or Telegram reset initiation; `:111-112`, controller `:107-129`. |
| GET/POST | `/password/reset` | `resetPasswordForm` / `resetPassword` | POST CSRF; email+code+new password; `:113-114`, controller `:132-163`. |
| GET/POST | `/register` | `registerForm` / `register` | POST CSRF; name/email/password; `:115-116`, controller `:166-193`. |
| GET/POST | `/register/verify` | `verifyEmailForm` / `verifyEmail` | POST CSRF; pending email from session + code; `:117-118`, controller `:196-228`. |
| GET | `/auth/tg/{token}` | `WebController::telegramLogin` | Одноразовый capability token; создаёт user session; `:119`, controller `:84-92`. |
| POST | `/logout` | `WebController::logout` | CSRF; уничтожает общую session; `:120`, controller `:231-235`. |
| GET | `/news/media/{filename}` | `WebController::newsMedia` | Public media download; filename whitelist и `storage/news`; `:121`, controller `:339-357`. |

### 3.2. Authenticated user

Все routes этого раздела вызывают `Auth::requireUser`; POST дополнительно вызывает `Web::requireCsrf` (`src/Http/WebController.php:238-687`).

| Method | Route | Handler / назначение |
|---|---|---|
| GET | `/cabinet` | `WebController::cabinet`; кабинет, подписки, заказы, referrals, promo/catalog (`public/index.php:122`; `views/cabinet.php`). |
| POST | `/cabinet/profile/email/request` | `requestProfileEmail`; начать смену email (`:123`). |
| POST | `/cabinet/profile/email/verify` | `verifyProfileEmail`; подтвердить смену (`:124`). |
| POST | `/cabinet/profile/password` | `updateProfilePassword`; сменить пароль (`:125`). |
| POST | `/cabinet/promo-code` | `redeemPromoCode`; применить промокод (`:126`). |
| POST | `/cabinet/subscriptions/{subscriptionId}/name` | `updateSubscriptionName`; изменить display name только своей подписки (`:127`; controller `:419-443`). |
| POST | `/checkout/{planId}/{provider}` | `checkout`; основной заказ (`:128`). |
| POST | `/cabinet/subscriptions/{subscriptionId}/renew/{provider}` | `checkoutSubscriptionRenewal` (`:129`). |
| POST | `/cabinet/subscriptions/{subscriptionId}/devices/{provider}` | `checkoutDeviceUpgrade` (`:130`). |
| POST | `/cabinet/subscriptions/{subscriptionId}/traffic/{provider}` | `checkoutTrafficAddon` (`:131`). |
| POST | `/cabinet/subscriptions/{subscriptionId}/traffic-reset/{provider}` | `checkoutTrafficReset` (`:132`). |
| POST | `/cabinet/catalog/{code}/{provider}` | `checkoutCatalog` (`:133`). |
| GET | `/payment/success` | `paymentSuccess`; экран результата по `order_id` с проверкой user (`:134`; controller `:577-587`). |
| GET/POST | `/support` | `support` / `createTicket`; список/создание обращения (`:135-136`). |
| GET | `/support/{id}/messages` | `ticketMessages`; JSON polling, ticket ограничен `user_id` (`:137`; controller `:663-675`). |
| GET/POST | `/support/{id}` | `ticket` / `replyTicket`; просмотр/ответ только владельца ticket (`:138-139`; controller `:628-660`). |
| GET | `/instructions` | `instructions`; активные инструкции (`:140`). |
| GET | `/instructions/{slug}` | `instruction`; активная инструкция по slug (`:141`). |

### 3.3. Subscription capability surface

Эти endpoints работают на subscription host и, в combined/local режиме, на общем host (`public/index.php:60-67,147-151`). Account-session не требуется: объект выбирается по `subscriptions.subscription_token` (`SubscriptionService::find`, `src/Vpn/SubscriptionService.php:23-35`).

| Method | Route | Handler | Контроль / результат |
|---|---|---|---|
| GET/HEAD | `/s/{token}` | `SubscriptionController::show` | Проверка token/status/expiry/device limit; возвращает `text/plain` base64 subscription или notice (`src/Http/SubscriptionController.php:25-69`). |
| GET/HEAD | `/s/{token}/view` | `SubscriptionController::view` | Token-scoped HTML: метаданные, visible links, devices, QR/client links (`:71-155`; `views/subscription/show.php`). |
| POST | `/s/{token}/devices/{deviceId}/delete` | `SubscriptionController::deleteDevice` | CSRF session + token-scoped `subscription_id`; удаляет device только из этой подписки (`:157-169`; `SubscriptionService::removeDevice`, `:313-319`). |
| GET/HEAD | `/health` | `SubscriptionController::health` | Public JSON `{"ok":true}` (`:171-175`). |

### 3.4. Webhook

| Method | Route | Handler | Аутентификация / дедупликация |
|---|---|---|---|
| POST | `/webhooks/telegram` | `WebhookController::telegram` | `X-Telegram-Bot-Api-Secret-Token` против config; JSON передаётся `BotService::handle` (`public/index.php:142`; controller `:22-38`). |
| POST | `/webhooks/cryptopay` | `WebhookController::cryptoPay` | Raw body + `Crypto-Pay-Api-Signature`; HMAC проверяет `CryptoPayGateway::verifyWebhook` (`:143`; controller `:41-51`; gateway `:49-58`). `webhook_events` используется для claim/processed (`PaymentService.php:421-439`). |
| POST | `/webhooks/yookassa` | `WebhookController::yooKassa` | JSON notification; `PaymentService::acceptYooKassaWebhook` повторно получает payment по authenticated API, затем сверяет status/metadata/amount (`:144`; controller `:54-66`; service `:269-329`). `webhook_events` используется для claim. |

### 3.5. Cron/internal

| Method | Route | Handler | Контроль |
|---|---|---|---|
| GET | `/internal/cron/{secret}` | `CronController::run` | Path-secret из `CRON_SECRET`, `hash_equals`; неверный secret → 404; `storage/cron.lock` + nonblocking `flock` (`public/index.php:145`; `src/Http/CronController.php:24-55`). |

CLI-эквивалент — `php bin/cron.php`; web-session/HTTP-auth там отсутствуют, но есть `PHP_SAPI === cli` и тот же lock (`bin/cron.php:5-8,22-48`).

### 3.6. Installer

Installer routes регистрируются не в `Router`, а ранним gate до инициализации основного приложения, только когда `.env` отсутствует либо `APP_INSTALLED=false` (`public/index.php:22-33`).

| Method | Route | Handler | Контроль / операция |
|---|---|---|---|
| GET | `/install` | `InstallerController::show` | Показывает requirements и defaults; после установки redirect (`src/Http/InstallerController.php:17-25`). |
| POST | `/install` | `InstallerController::install` | CSRF, PHP extension checks, три разных HTTPS host; создаёт dirs/SQLite/schema/seed/owner, `.env` через temporary+rename (`:27-61,68-121`). |

Любой иной route при открытом installer gate перенаправляется на `/install` (`public/index.php:29-31`).

### 3.7. Admin

`GET/POST /admin/login` публичны; `POST /admin/logout` требует CSRF внутри controller. Все остальные `/admin*` routes до dispatch проходят `Auth::requireAdmin` и section RBAC в `public/index.php:81-105`. POST-обработчики повторно требуют admin и CSRF в `AdminController`; особенно чувствительные функции дополнительно требуют `role=owner` (см. раздел 5).

| Раздел | Routes → handler |
|---|---|
| Auth/profile | `GET /admin/login` → `loginForm`; `POST /admin/login` → `login`; `POST /admin/logout` → `logout`; `GET /admin/profile` → `profile`; `POST /admin/profile` → `saveProfile` (`public/index.php:154-156,253-254`). |
| Dashboard | `GET /admin` → `dashboard` (`:157`). |
| Plans | `GET /admin/plans` → `plans`; `GET|POST /admin/plans/new` → `planForm|savePlan`; `GET|POST /admin/plans/{id}` → `planForm|savePlan`; `POST /admin/plans/{id}/move` → `movePlan` (`:158-163`). |
| Servers/nodes | `GET /admin/servers` → `servers`; `POST /admin/servers/sync` → `syncAllServers`; `GET /admin/nodes` → `nodes`; `GET|POST /admin/nodes/new` → `nodeForm|saveNode`; `GET|POST /admin/nodes/{id}` → `nodeForm|saveNode`; `POST /admin/nodes/{id}/test` → `testNode`; `POST /admin/nodes/{id}/sync-inbounds` → `syncNodeInbounds`; `POST /admin/nodes/{id}/inbound-names` → `saveInboundNames` (`:164-173`). |
| Subscription notices | `GET|POST /admin/subscription-notices` → `subscriptionNotices|saveSubscriptionNotices`; `POST /admin/subscription-notices/reminders` → `saveSubscriptionReminders`; `POST /admin/subscription-notices/custom` → `saveCustomSubscriptionNotice`; `POST /admin/subscription-notices/custom/{id}/delete` → `deleteCustomSubscriptionNotice` (`:174-178`). |
| Support | `GET /admin/tickets` → `tickets`; `GET /admin/tickets/{id}/messages` → `ticketMessages`; `GET /admin/tickets/{id}` → `ticket`; `POST /admin/tickets/{id}/reply` → `replyTicket`; `POST /admin/tickets/{id}/close` → `closeTicket`; `GET|POST /admin/templates` → `templates|saveTemplate`; `GET /admin/support-faq` → `supportFaq`; `POST /admin/support-faq/categories` → `saveFaqCategory`; `POST /admin/support-faq/items` → `saveFaqItem` (`:179-188`). |
| Instructions | `GET|POST /admin/instructions` → `instructions|saveInstruction` (`:189-190`). |
| Users | `GET /admin/users` → `users`; `POST /admin/users/bulk` → `bulkUsers`; `GET|POST /admin/users/new` → `userCreateForm|createUser`; `GET /admin/users/{id}` → `user`; `POST /admin/users/{id}/tag` → `saveUserTag`; `POST /admin/users/{id}/block` → `toggleUserBlock`; `POST /admin/users/{id}/delete` → `deleteUser`; `POST /admin/users/{id}/profile` → `saveUserProfile`; `POST /admin/users/{id}/referral` → `saveUserReferral`; `POST /admin/users/{id}/referral-balance` → `adjustUserReferralBalance`; `POST /admin/users/{id}/subscriptions` → `createUserSubscription`; `POST /admin/users/{id}/connections/sync` → `syncUserConnections`; `POST /admin/users/{id}/demo` → `createUserDemo` (`:191-204`). |
| Subscription admin actions | `POST /admin/subscriptions/{id}/devices/reset` → `resetSubscriptionDevices`; `POST /admin/subscriptions/{id}/rotate` → `rotateSubscription`; `POST /admin/subscriptions/{id}/check` → `checkSubscription`; `POST /admin/subscriptions/{id}/retry` → `retrySubscription`; `POST /admin/subscriptions/{id}/days` → `adjustSubscriptionDays`; `POST /admin/subscriptions/{id}/expires-at` → `setSubscriptionExpiration`; `POST /admin/subscriptions/{id}/limits` → `updateSubscriptionLimits`; `POST /admin/subscriptions/{id}/delete` → `deleteSubscription` (`:205-212`). |
| Orders/jobs | `GET /admin/orders` → `orders`; `GET /admin/jobs` → `jobs`; `POST /admin/jobs/{id}/retry` → `retryJob` (`:213-215`). |
| Broadcasts | `GET|POST /admin/broadcasts` → `broadcasts|createBroadcast` (`:216-217`). |
| Referrals/promotions | `GET|POST /admin/promotions` → `promotions|createPromotion`; `POST /admin/promotions/settings` → `saveReferralSettings`; `POST /admin/promotions/{id}/toggle` → `togglePromotion`; `POST /admin/referral-withdrawals/{id}/{action}` → `processReferralWithdrawal` (`:218-222`). |
| Promo codes/catalog | `GET|POST /admin/promo-codes` → `promoCodes|createPromoCodes`; `POST /admin/promo-codes/{code}/toggle` → `togglePromoCode`; `POST /admin/promo-codes/{code}/delete` → `deletePromoCode`; `GET|POST /admin/catalog` → `catalog|saveCatalogProduct` (`:223-228`). |
| Bot content/settings | `GET|POST /admin/bot-menu` → `botMenu|saveBotMenuButton`; `POST /admin/bot-menu/texts` → `saveBotTexts`; `POST /admin/bot-menu/{id}/delete` → `deleteBotMenuButton`; `GET|POST /admin/bot-settings` → `botSettings|saveBotSettings`; `POST /admin/bot-settings/confirm-forum` → `confirmSupportForum` (`:229-235`). |
| Updates | `GET|POST /admin/updates` → `updates|uploadUpdate` (`:236-237`). |
| Backups/import | `GET /admin/backups` → `backups`; `POST /admin/backups/settings` → `saveBackupSettings`; `POST /admin/backups/full` → `createFullBackup`; `POST /admin/backups/test-telegram` → `testBackupTelegram`; `POST /admin/backups/settings/download` → `downloadSettingsBackup`; `GET /admin/backups/{id}/download` → `downloadBackup`; `POST /admin/backups/{id}/send` → `sendBackup`; `POST /admin/backups/imports/analyze` → `analyzeLegacyImports`; `POST /admin/backups/imports/{id}/recheck` → `recheckLegacyImport`; `POST /admin/backups/imports/{id}` → `runLegacyImport` (`:238-247`). |
| System settings | `GET|POST /admin/settings` → `settings|saveSettings`; `POST /admin/settings/cleanup-expired` → `cleanupExpiredSubscriptions`; `POST /admin/settings/refresh-sber-rate` → `refreshSberRate`; `POST /admin/settings/apply-sber-rate` → `applyManualSberRate` (`:248-252`). |
| Staff | `GET|POST /admin/staff` → `staff|saveStaff` (`:255-256`). |

## 4. Механизмы аутентификации

### 4.1. Пользовательская email/password session

- Учетная запись хранится в `email_accounts(user_id,email,password_hash)`; проверка `password_verify` выполняется в `EmailAuthService::authenticate` (`src/Domain/EmailAuthService.php:130-140`; schema `database/schema.sql:699-707`).
- `WebController::emailLogin` требует CSRF, вызывает authenticate и затем `Auth::loginUser` (`src/Http/WebController.php:95-104`).
- `Auth::loginUser` регенерирует session ID и записывает `$_SESSION['user_id']` (`src/Core/Auth.php:33-38`). На каждом запросе `Auth::user` заново выбирает незаблокированного `users` (`:11-20`).
- Регистрация и reset используют короткий code, но в `email_verification_codes` сохраняется `code_hash`, есть purpose, expiry, attempts (`EmailAuthService.php:24-83,143-211`; `database/schema.sql:709-718`).

### 4.2. Telegram magic login и привязка

- Bot создаёт login link через `UserService::createLoginLink`: random token, в `login_tokens` хранится SHA-256 hash с 10-минутным expiry; `consumeLoginToken` транзакционно проверяет expiry и удаляет token (`src/Domain/UserService.php:161-196`; `database/schema.sql:540-549`).
- Browser получает plain token только в `/auth/tg/{token}` и после успешного consume создаёт обычную user session (`WebController::telegramLogin`, `src/Http/WebController.php:84-92`).
- Привязка существующего cabinet user к Telegram использует отдельный random token/hash в `telegram_link_tokens`, expiry и single-use consume (`UserService::{createTelegramLink,consumeTelegramLink}`, `src/Domain/UserService.php:85-159`; schema `:551-559`).

### 4.3. Telegram bot identity и gate

- Telegram identity поступает из подписанного secret-header webhook, затем `UserService::upsertTelegram` связывает `telegram_id` с `users` (`WebhookController::telegram`, `src/Http/WebhookController.php:22-38`; `UserService.php:19-46`).
- Опциональный `BotAccessGate` — не account-authentication, а дополнительный допуск к функциям бота: CAPTCHA и проверка membership через `getChatMember`; есть challenge expiry, attempts/lock и 300-секундный membership cache (`src/Telegram/BotAccessGate.php:15-130`; таблица `bot_access_checks`, `database/schema.sql:83-97`).

### 4.4. Admin session

- `/admin/login` принимает username/password; `AdminController::login` выбирает active admin и применяет `password_verify`, затем `Auth::loginAdmin` (`src/Http/AdminController.php:93-109`; `src/Core/Auth.php:80-85`).
- `Auth::admin` на каждом запросе сверяет `admin_id` с active row в `admins` (`src/Core/Auth.php:40-49`).
- User и admin используют одну PHP session namespace/cookie на конкретном host; `Auth::logout` очищает всю session (`src/Core/Auth.php:87-96`). Cookie host-only, HttpOnly, SameSite=Lax; Secure зависит от HTTPS/config/trusted proxy (`src/Core/Web.php:9-25`).

### 4.5. Capability и machine-to-machine credentials

- Subscription token: plaintext `subscriptions.subscription_token` в URL, используемый как bearer capability (`database/schema.sql:345-366`; `SubscriptionService::find`, `src/Vpn/SubscriptionService.php:23-35`).
- Telegram webhook secret header: `WebhookController::telegram` (`src/Http/WebhookController.php:22-27`).
- Crypto Pay HMAC: `CryptoPayGateway::verifyWebhook` (`src/Payment/CryptoPayGateway.php:49-58`).
- YooKassa notification доверяется только после server-to-server `getPayment` с Basic auth и бизнес-сверок (`PaymentService::acceptYooKassaWebhook`, `src/Payment/PaymentService.php:269-329`).
- Cron path-secret: `CronController::run` (`src/Http/CronController.php:24-29`).
- 3X-UI: decryptable Bearer token либо username/password login session + cookie/CSRF (`ThreeXUiClient::authContext`, `src/Vpn/ThreeXUiClient.php:741-813`).

## 5. Механизмы авторизации

### 5.1. User object ownership

- `Auth::requireUser` — базовый session gate (`src/Core/Auth.php:23-31`).
- WebController при действиях с подпиской/заказом/тикетом передаёт current user или выполняет запрос по `id AND user_id`; примеры: subscription name (`src/Http/WebController.php:419-443`), payment result (`:577-587`), ticket view/reply/messages (`:628-675`).
- Доменные payment add-on сервисы также получают user и находят subscription по user ownership; это отдельный слой, который нужно подробно проверить на следующем этапе.
- Заблокированный `users.is_blocked=1` перестаёт проходить `Auth::user` (`src/Core/Auth.php:18-20`).

### 5.2. Admin RBAC

- Верхний gate сопоставляет path с section: `dashboard`, `users`, `payments`, `vpn`, `support`, `content`, `marketing`, `staff`, `system`; затем вызывает `Auth::canAdmin` (`public/index.php:81-105`). `/admin/profile` разрешён любому authenticated admin.
- Owner получает все sections. Для operator используются строки `admin_permissions(admin_id,section_key)`; точная fallback-семантика без permission rows находится в `Auth::canAdmin` (`src/Core/Auth.php:61-77`; schema `database/schema.sql:15-21`).
- Дополнительный owner-only gate обнаружен для referral settings (`AdminController.php:1589-1590`), update install (`:1755-1760`), backups/import (`:1773-1956`), bot settings (`:2021-2022`), чувствительных system settings/Sber/forum actions (`:2244-2414`) и staff management (`:2574-2635`, helper `:2758-2765`).
- Admin actions пишут операционные записи в `audit_log` через `AdminController::audit` (вызовы распределены по controller; таблица `database/schema.sql:586-599`).

### 5.3. Subscription authorization

- Здесь субъект — не account, а обладатель token. `SubscriptionService::find` ограничивает все операции найденным `subscription_id` (`src/Vpn/SubscriptionService.php:23-35`).
- Device delete дополнительно требует CSRF session, но не требует `Auth::requireUser`; object scope задаётся парой `deviceId + subscription_id` (`SubscriptionController::deleteDevice`, `src/Http/SubscriptionController.php:157-169`; `SubscriptionService::removeDevice`, `src/Vpn/SubscriptionService.php:313-319`).

### 5.4. Host и operational authorization

- Host allowlist и разведение cabinet/admin/subscription реализованы до route dispatch (`public/index.php:42-79`).
- Installer доступен только до признака installed (`public/index.php:22-33`; `InstallerController::installed`, `src/Http/InstallerController.php:205-208`).
- CLI-команды `bin/cron.php`, `bin/install.php`, `bin/make-update.php`, `bin/decrypt-backup.php`, `bin/set-telegram-webhook.php` полагаются на OS/filesystem/CLI-доступ; прикладного RBAC в CLI нет.

## 6. Основные таблицы БД и связи

Источник текущей схемы: `database/schema.sql:3-918`; SQLite-вариант — `database/schema.sqlite.sql`. Базовые FK включены в SQLite connection (`Database::connection`, `src/Core/Database.php:21-39`). Ниже логическая группировка, не исчерпывающий data dictionary.

### 6.1. Identity и доступ

- `admins` 1—N `admin_permissions`; admin также фигурирует в `audit_log`, `app_updates`, `backup_records`, staff-created/content rows (`database/schema.sql:3-21,586-599,647-668,848-864`).
- `users` 1—0..1 `email_accounts`; 1—N `email_verification_codes`, `login_tokens`, `telegram_link_tokens`; 1—0..1 `bot_access_checks` (`:63-97,540-559,699-718`).
- `user_vpn_settings` создаётся только миграцией `database/migrations/0.3.4_ticket_chat.sql:8-15`; ссылок текущего PHP-кода на эту таблицу не найдено. Это migration/legacy artefact, не подтверждённая активная функция.

### 6.2. Plans, nodes, provisioning

- `plans` 1—N `plan_periods`; M—N `vpn_nodes` через `plan_targets`; plan также связан с subscriptions/orders/add-ons/catalog constraints (`database/schema.sql:99-130,145-161,244-254`).
- `vpn_nodes` 1—0..1 `vpn_node_settings`; 1—N `vpn_inbounds`; порядок/публичные имена inbound — `vpn_inbound_order` (`:163-210`).
- `subscriptions` N—1 `users`, N—1 `plans`, optional `source_order_id`; 1—N `vpn_accesses`, `device_registrations`, reminders; 1—0..1 `subscription_names` и traffic reset state (`:345-432,778-786`).
- `vpn_accesses` N—1 subscription и node; activity/IP detail — `vpn_connection_activity` и `vpn_connection_ips` (`:399-465`).
- `subscription_tombstones` сохраняет token/plan/deleted_at после удаления (`:368-372`).

### 6.3. Orders/payments

- Основной `orders` связан с user и plan; выбранный snapshot периода — `order_plan_periods`; provisioning связывает созданную subscription через `subscriptions.source_order_id` (`database/schema.sql:256-288,345-366`).
- Отдельные типы: `device_upgrade_orders`, `traffic_addon_orders`, `subscription_renewal_orders`, `catalog_orders`; они связаны с user/subscription/product/plan и хранят provider/external/payment payload/status (`:731-776,788-846`).
- `webhook_events(provider,event_key)` — уникальный idempotency/claim ledger (`:576-584`; `PaymentService.php:421-439`).

### 6.4. Referrals и promo

- `referral_campaigns.owner_user_id` → `referral_attributions(user,campaign)`; `referral_profiles` — настройки partner user; `referral_commissions` связывает order/campaign/partner/referred user (`database/schema.sql:212-242,290-304`).
- Payout: `referral_payout_accounts`, `referral_withdrawals`, `referral_balance_transactions` (`:306-343`).
- `promo_codes` optional plan/admin; `promo_redemptions` связывает promo, user, order и subscription (`:670-697`).

### 6.5. Support/content/operations

- `tickets` N—1 user; `ticket_messages` N—1 ticket и optional user/admin; reply graph — `ticket_message_replies`; read cursor — `ticket_read_state` (`database/schema.sql:467-515`).
- Content: `reply_templates`, `instructions`, `support_faq_categories/items`, `bot_menu_buttons` (`:23-61,517-538`).
- Broadcast: `broadcasts` N—1 admin, `broadcast_deliveries` связывает broadcast с user (`:601-645`).
- Ops: `jobs`, `audit_log`, `app_updates`, `system_settings`, `backup_records`, `legacy_imports`, `legacy_import_users`, `legacy_referral_accruals`, `auto_demo_grants` (`:561-668,720-729,848-916`).

## 7. Места хранения секретов и security-sensitive material

| Хранилище | Что находится | Защита/использование в коде |
|---|---|---|
| `.env` | `APP_KEY`, `CRON_SECRET`, DB password, initial Telegram token/webhook secret, Crypto Pay token/API URL, YooKassa shop/secret и host config | Читает `Env::load` (`bootstrap.php:25`; `src/Core/Env.php`). Web-installer пишет через `.env.installing` + rename и chmod 0640 (`InstallerController.php:85-111`). Nginx пример запрещает dotfiles и `.env` extensions (`deploy/...:9-14`) при корректном docroot. |
| `system_settings.value_encrypted` | Runtime settings; secrets: Telegram token/webhook secret, CryptoPay token, YooKassa secret, SMTP password, backup encryption password; также все non-secret settings | `SettingsService::FIELDS` помечает secrets (`src/Core/SettingsService.php:13-80`), но все значения шифруются AES-256-GCM через `Crypto` и `APP_KEY` (`:97-135`; `src/Core/Crypto.php:11-59`). |
| `vpn_nodes` | `api_token_encrypted`, `api_username_encrypted`, `api_password_encrypted`; `base_url`, TLS flag, mode | Decrypt перед 3X-UI auth в `ThreeXUiClient`/node services; таблица `database/schema.sql:163-179`. |
| Password/token hashes | `admins.password_hash`, `email_accounts.password_hash`, verification `code_hash`, `login_tokens.token_hash`, `telegram_link_tokens.token_hash`, CAPTCHA answer hash | Password API и SHA/HMAC comparison; plaintext magic tokens не сохраняются (`Auth`, `EmailAuthService`, `UserService`, `BotAccessGate`). |
| Plain capability/value material в БД | `subscriptions.subscription_token`; `vpn_accesses.raw_links` и `remote_subscription_url`; provider/webhook payload JSON; Telegram/chat identifiers; connection IPs | Нужны для выдачи subscription, diagnostics/idempotency/support. Это не обязательно «секреты» одного класса, но disclosure-sensitive данные и будущие audit targets. |
| PHP session storage | Session IDs и `user_id`/`admin_id`/CSRF/flash/pending verification | Используется native `session_start`; путь/handler session storage проектом не переопределён (`src/Core/Web.php:9-25`). Фактическое место определяется PHP runtime — **информации в репозитории нет**. |
| Full backup | DB snapshot/export, `.env`, `storage/news`, manifest/recovery data | Inner ZIP шифруется AES-256-GCM ключом PBKDF2 от backup password, затем пакуется (`BackupService.php:49-93,266-393`). |
| Settings backup | Безопасный JSON subset DB/settings | Формируется отдельно и не включает secret settings/node credentials (`BackupService::createSettings`, `src/Backup/BackupService.php:98-139` и safe export helpers). |

Секреты не должны трактоваться как одинаковые: password hashes необратимы; runtime settings и node credentials обратимо шифруются `APP_KEY`; subscription token является bearer capability; backup password защищает отдельный payload.

## 8. Операции с файлами

| Область | Чтение/запись/удаление | Кодовые точки и ограничения |
|---|---|---|
| Bootstrap/config | Чтение `.env`, `config/app.php`, `VERSION`; error/app logs | `bootstrap.php:25-31`; `Env::load`; `Logger` пишет JSON lines в `storage/logs/app.log` (`src/Core/Logger.php:33`). |
| Installer | Создание `storage/{cache,logs,updates,backups,imports}`, SQLite; чтение schema/seed; atomic `.env` rename; rollback удаления незавершённой БД | `InstallerController::createInstallation`, `src/Http/InstallerController.php:68-121`; CLI-аналог `bin/install.php`. |
| SQLite | `storage/database.sqlite`, возможные `-wal`/`-shm` | `Database::connection`, `src/Core/Database.php:21-39`; installer cleanup `InstallerController.php:114-118`. |
| Subscription cache | `storage/cache/subscription-{numeric id}.txt`: read/write; invalidation unlink при VPN/admin изменениях | `SubscriptionService::clientPayload`, `src/Vpn/SubscriptionService.php:153-221`; invalidation в `ProvisioningService.php:82,420`, `SubscriptionAdminService.php:108-319`, `InboundSyncService.php:118`. |
| Broadcast/news media | Upload в `storage/news` под random filename; public `readfile`; cleanup unlink | `BroadcastService::storeMedia` (`src/Domain/BroadcastService.php:372-405`) проверяет upload error/size/MIME и разрешает jpg/png/webp/mp4; `WebController::newsMedia` (`src/Http/WebController.php:339-357`) whitelist filename и content type. |
| Update | Owner-uploaded ZIP → `storage/updates`; чтение `update.json`, path/hash validation; backup ZIP → `storage/backups`; `maintenance.lock`; temporary write+rename; SQL migrations; rollback | `UpdateService::{installUpload,validateArchive,installArchive,restoreBackup}` (`src/Update/UpdateService.php:20-212`). Запрещённые prefixes `.env`, `.git`, `storage`, `uploads`, `vendor` заданы в `BLOCKED_PREFIXES` и применяются `assertSafePath` (`:17-18,214-240`). |
| Full/settings backup | ZIP, SQLite `VACUUM INTO` либо portable JSONL export, AES-GCM payload, retention unlink, `readfile` download, Telegram document upload | `BackupService::{createFull,createSettings,send,downloadPath,cleanupRetention}` (`src/Backup/BackupService.php:49-231,266-393,479-496`); controller download `AdminController.php:2779-2795`. |
| Legacy import | Owner upload ZIP/SQLite → `storage/imports`; archive validation; extraction/copy только staging DB; SQLite query-only analysis/import; cleanup | `LegacyImportService::{stageUpload,preview,import}` и staging helpers (`src/Import/LegacyImportService.php:29-156,640-809,910-935`). |
| Locks | `storage/cron.lock` через `fopen/flock`; `storage/maintenance.lock` write/unlink | `bin/cron.php:22-48`; `CronController.php:31-55`; `UpdateService.php:148-182`; gate `public/index.php:54-58`. |
| CLI artifacts | Update ZIP, decrypted backup output, webhook registration | `bin/make-update.php`, `bin/decrypt-backup.php`, `bin/set-telegram-webhook.php`; access control — OS/CLI. |
| Static/UI | Read-only delivery `public/assets/*`; local font, icons, QR JS vendor, CSS/JS/images | Nginx `try_files` (`deploy/...:4-7`); PHP не принимает запись непосредственно в `public/assets`. |

## 9. Background и cron-задачи

Одинаковый orchestration-пайплайн реализован в `bin/cron.php:28-40` и `CronController::run` (`src/Http/CronController.php:36-48`):

1. `JobWorker::run(30)` — обрабатывает DB queue. `JobWorker` возвращает зависшие `processing` старше 10 минут, claim-ит job транзакционно, допускает до 5 attempts и выставляет delayed retry (`src/Queue/JobWorker.php:25-98`). Типы: `provision_order`, `send_broadcast`, `admin_subscription_action` (`:100-133`).
2. `SubscriptionReminderService::run` — Telegram-напоминания об expiry с дедупликацией `subscription_reminders` (`src/Domain/SubscriptionReminderService.php:24-86`).
3. `ProvisioningService::expireDue` — отключение истёкших VPN access (`src/Vpn/ProvisioningService.php:187-202`).
4. `ExpiredSubscriptionCleanupService::run` — опциональное удаление/cleanup истёкших подписок (`src/Vpn/ExpiredSubscriptionCleanupService.php:22-91`).
5. `SberUsdtPricingService::refresh` — периодический курс (`src/Payment/SberUsdtPricingService.php:27-102`).
6. `InboundSyncService::syncActiveDue(600)` — active nodes/inbounds (`src/Vpn/InboundSyncService.php:45-86`).
7. `ConnectionActivityService::syncActive` — onlines/last-online/IP/fail2ban snapshots из 3X-UI (`src/Vpn/ConnectionActivityService.php:25-103`).
8. `TrafficResetService::run` — периодические traffic reset actions (`src/Vpn/TrafficResetService.php:19-89`).
9. `BackupService::runScheduled` — auto full backup/Telegram/retention по settings (`src/Backup/BackupService.php:171-201`).
10. Purge старых `login_tokens` и cancel просроченных pending `orders` (`bin/cron.php:38-39`).

Дополнительные фоновые механизмы:

- `BroadcastService::createAndQueue` создаёт `send_broadcast` jobs; `processBatch` ведёт deliveries и при необходимости повторно ставит job (`src/Domain/BroadcastService.php:23-115,117-198`).
- Payment completion вызывает provisioning синхронно (`PaymentService.php:148,220,415`; `ProvisioningService::provisionOrder`, `src/Vpn/ProvisioningService.php:31-84`). `JobWorker` умеет исполнять `provision_order`, однако producer, который вставляет job этого типа, в изученном текущем `src` не найден; фактические producers найдены для `send_broadcast` и `admin_subscription_action` (`src/Domain/BroadcastService.php:105,192,337`; `src/Http/AdminController.php:959`).
- Cron не является long-running daemon: ожидается периодический внешний scheduler. Конкретный aaPanel cron schedule в `deploy` отсутствует — **информации в репозитории нет**.

## 10. Все места взаимодействия с внешней сетью

### 10.1. Универсальный HTTP transport

`HttpClient::request` — общий cURL wrapper: method, headers, optional JSON/body, Basic auth, TLS verification flag, connect/total timeout, redirects disabled; для доменов Сбера может использовать bundled CA (`src/Core/HttpClient.php:15-91`). Его потребители:

- `TelegramApi` — Telegram Bot API;
- `CryptoPayGateway` — createInvoice;
- `YooKassaGateway` — create/get payment;
- `SberUsdtPricingService` — public rate;
- `ThreeXUiClient` — panel APIs и public subscription;
- `SubscriptionService` — fallback fetch `vpn_accesses.remote_subscription_url`, а diagnostics может вызвать public subscription URL (`src/Vpn/SubscriptionService.php:153-221,245-287,327-450`).

### 10.2. Другие transports

- `MailService` использует `stream_socket_client` к configured SMTP, optional STARTTLS/AUTH LOGIN, либо `mail()` (`src/Core/MailService.php:11-88`).
- PDO MySQL открывает DB network connection (`src/Core/Database.php:42-58`).
- Nginx/PHP получают входящие browser/webhook/VPN-client requests; точные network ACL/WAF/TLS settings отсутствуют в изученном deploy-файле.

### 10.3. Административно задаваемые сетевые destinations

- `vpn_nodes.base_url`, TLS verify и API mode/credentials задаются в admin node UI (`AdminController::{nodeForm,saveNode,testNode}`, routes `public/index.php:166-173`; таблица `database/schema.sql:163-179`).
- `vpn_accesses.remote_subscription_url` получается от 3X-UI/provisioning и позже запрашивается `SubscriptionService` (`src/Vpn/SubscriptionService.php:168-190`).
- CryptoPay API URL задаётся env/config, не обычным user input (`config/app.php:39-42`).
- Sber URL fixed в PHP config (`config/app.php:72-80`).
- SMTP destination задаётся owner-managed system settings (`SettingsService::FIELDS`, `src/Core/SettingsService.php:65-71`; `AdminController::saveSettings`, owner check `:2244-2249`).

## 11. Trust boundaries

| Boundary | Недоверенная/менее доверенная сторона → доверенная сторона | Пересекаемые данные | Кодовая точка / контроль |
|---|---|---|---|
| TB-01 Browser public → app | Анонимный browser → PHP/controllers | Host, URI, query/form, cookies, upload | Nginx/front controller; host allowlist `public/index.php:42-79`; Router `src/Core/Router.php:27-60`. |
| TB-02 Browser session → user domain | Cookie-holder → user-owned records | Session ID, CSRF, profile/order/ticket inputs | `Web::startSession/requireCsrf` (`src/Core/Web.php:9-45`); `Auth::requireUser` (`src/Core/Auth.php:23-31`); ownership queries. |
| TB-03 Admin browser → privileged operations | Admin/possibly operator → whole tenant/system | Node URLs/credentials, users, plans, settings, files, updates/imports/backups | Global section RBAC `public/index.php:81-105`; `Auth::canAdmin`; owner-only gates in `AdminController`. |
| TB-04 Capability URL → subscription/VPN secrets | Любой обладатель URL token → subscription config/device list | Path token, device headers, User-Agent/IP | `SubscriptionController` and `SubscriptionService`; DB token lookup (`src/Vpn/SubscriptionService.php:23-35`). |
| TB-05 Telegram → webhook | Telegram delivery infrastructure → bot domain | Secret header + arbitrary update JSON | `WebhookController::telegram`, `src/Http/WebhookController.php:22-38`. |
| TB-06 Payment provider → webhook/payment state | CryptoPay/YooKassa notification → order completion/provisioning | Raw JSON/signature/payment ID/status/amount/metadata | Crypto HMAC; YooKassa API re-fetch; `PaymentService::accept*Webhook`, `src/Payment/PaymentService.php:232-329`. |
| TB-07 App → payment/Telegram/Sber/SMTP | App secrets/data → external providers | Tokens/basic auth, PII, amounts, messages, mail | Gateways/API services in sections 2 and 10. |
| TB-08 App ↔ 3X-UI nodes | Cabinet admin/data plane → independently operated VPN nodes | Credentials, UUID/client id, limits, keys, traffic/IP/activity | `ProvisioningService`, `ThreeXUiClient`; configurable node URLs/TLS. |
| TB-09 App → DB/filesystem | Request/domain data → persistent trusted state | SQL params, sessions (PHP-managed), SQLite, cache, logs, uploads, backups | PDO prepared statements/transactions; file operations in section 8. |
| TB-10 Owner upload → executable/update/import pipeline | Owner-supplied ZIP/SQLite → project files/schema/domain data | update manifest/files/SQL; legacy DB rows | `UpdateService`, `LegacyImportService`; admin owner-only controller gates. |
| TB-11 Scheduler/CLI → privileged jobs | OS scheduler/operator или URL-secret holder → system-wide tasks | Cron secret/CLI execution; DB jobs; external calls | `bin/cron.php`, `CronController::run`; `storage/cron.lock`. |
| TB-12 Reverse proxy → app-derived scheme/IP/Host | Proxy headers → cookie Secure flag, client IP, host routing | `X-Forwarded-Proto`, `X-Forwarded-For`, `Host` | Только при `TRUST_PROXY` для XFP/XFF (`src/Core/Web.php:19-21,101-109`); host logic `public/index.php:42-52`. |

## 12. Пользовательские данные: источники и sinks

### 12.1. Источники данных

- Browser: `$_GET`, `$_POST`, `$_FILES`, route params, session/cookies; формы email/auth/profile/order/support/subscription/admin (`src/Http/*Controller.php`).
- Request metadata: Host, URI, IP/XFF, HTTPS/XFP, User-Agent и device ID headers (`public/index.php:22,42`; `Web::ip`; `SubscriptionService::registerDevice`, `src/Vpn/SubscriptionService.php:453-503`).
- Webhooks: raw `php://input` и provider headers (`src/Http/WebhookController.php:22-66`).
- Telegram update structure: message/callback/user/chat/media/thread IDs and text (`BotService::handle`, `src/Telegram/BotService.php`).
- External responses: payment objects, 3X-UI JSON/links/activity/IPs, Sber JSON, SMTP result.
- Owner uploads: update ZIP, legacy ZIP/SQLite, broadcast media.

### 12.2. HTML/DOM

- Controllers передают массивы в PHP views. Стандартный HTML encoder — `Web::escape` (`src/Core/Web.php:112-115`); пример ticket subject/body/attributes/CSRF — `views/support/show.php:9-53`.
- Ticket polling JS создаёт DOM и помещает message values через `textContent`, не через `innerHTML` (`public/assets/tickets.js:38-79,114-130`).
- Layout выводит `$content` raw (`views/layouts/app.php:43`), но это уже буфер целого внутреннего PHP-template; потому безопасность зависит от каждого template, а не от layout encoder.
- Admin/user/subscription views выводят DB/user/provider content и должны быть отдельным предметом XSS-аудита; текущая инвентаризация не доказывает полное отсутствие пропущенного raw sink.

### 12.3. SQL

- Типовой sink — PDO prepared statement с positional parameters: auth (`src/Core/Auth.php:18-20,47-49`), subscription lookup (`src/Vpn/SubscriptionService.php:25-35`), tickets (`src/Domain/TicketService.php:41-48,97-104`).
- Динамические SQL fragments встречаются в сервисах для server-side выбранных режимов/порядка/драйвера; их происхождение нужно проверять точечно на SQLi-этапе.
- Raw schema/seed SQL выполняется installer (`InstallerController.php:96-104`); update migrations исполняются из owner-uploaded update archive (`UpdateService`). Это отдельная privileged trust boundary, не public SQL input.
- В БД попадают email/name/tag/ticket content/promo/referral phone, Telegram identities/messages, payment payloads, node responses, connection IPs/device fingerprints, настройки и admin input.

### 12.4. Исходящие HTTP-запросы

- В CryptoPay/YooKassa уходят server-generated order IDs, amount/currency, description, return URL; YooKassa receipt также может содержать customer email (`src/Payment/CryptoPayGateway.php:17-46`; `src/Payment/YooKassaGateway.php:19-84`).
- В 3X-UI уходят client UUID/email/subId/comment, flow, device/traffic limits и expiry; поля формируются `ProvisioningService` перед `ThreeXUiClient::provision` (`src/Vpn/ProvisioningService.php:270-315`).
- В upstream subscription GET проксируются User-Agent и настроенные HWID/device headers текущего VPN-client (`SubscriptionService::upstreamHeaders`, `src/Vpn/SubscriptionService.php:529-542`).
- Admin input может стать destination через `vpn_nodes.base_url`; remote subscription URL приходит от 3X-UI. Это важные SSRF/egress audit points, но не объявленная здесь уязвимость.

### 12.5. Telegram

- User profile/Telegram identity и ticket body попадают в support forum; operator response — в user chat (`TicketService.php:24-79,80-198`). Текст при HTML parse mode проходит helper `TicketService::e` в показанных send paths (`:68-71,116,165-168,184-187`).
- Broadcast content/media/button URLs вводятся admin и отправляются пользователям (`BroadcastService::createAndQueue/processBatch`, `src/Domain/BroadcastService.php:23-198`).
- Subscription ready/reminder, password reset, referral и bot menu тексты отправляются через `TelegramApi`; соответствующие message templates могут включать user/order/subscription values.
- Full backup может быть отправлен в configured Telegram chat как document (`BackupService::send`, `src/Backup/BackupService.php:142-169`).

### 12.6. Файловая система

- Public user не имеет общего filename/path параметра для записи. Broadcast media, update и legacy import доступны admin/owner flows; имена staging файлов генерируются/нормализуются соответствующими сервисами.
- Public `news/media/{filename}` допускает ограниченный filename pattern и читает только `storage/news` (`WebController::newsMedia`, `src/Http/WebController.php:339-357`).
- Subscription ID в cache filename берётся как integer DB id (`SubscriptionService.php:159`). Backup record ID и import/update IDs разрешаются сервисами через DB/staging paths.
- Логи получают exception messages/context и потенциально внешние provider/node errors (`bootstrap.php:33-40`; `Logger`); состав чувствительных данных в логах требует отдельного data exposure-аудита.

### 12.7. 3X-UI

- Главный sink — `ThreeXUiClient::provision/update/disable/resetTraffic/delete` (`src/Vpn/ThreeXUiClient.php:27-188`).
- `ProvisioningService` формирует клиентский объект из user/subscription/plan/node данных: UUID, client email/name, subId, flow, traffic bytes, expiry milliseconds, device limits, Telegram ID/comment (`src/Vpn/ProvisioningService.php:270-315`).
- Admin выбирает node, inbound targets и public inbound names; `InboundSyncService` синхронизирует remote state в `vpn_inbounds`/`vpn_inbound_order`.
- Ответные raw links и remote subscription URLs сохраняются в `vpn_accesses` и затем выдаются по subscription token (`database/schema.sql:399-418`; `SubscriptionService::clientPayload`, `src/Vpn/SubscriptionService.php:153-221`).

## 13. UI и asset surface

- Public/user views: landing, login/register/reset/verify, cabinet, payment success, support chat, instructions (`views/home.php`, `views/login.php`, `views/register.php`, `views/reset-password.php`, `views/verify-email.php`, `views/cabinet.php`, `views/payment-success.php`, `views/support/*`, `views/instructions/*`).
- Subscription UI: `views/subscription/show.php` под `views/layouts/subscription.php`; JS QR/copy/client links — `public/assets/subscription.js` + vendored `qrcode.min.js`.
- Admin UI покрывает dashboard/users/plans/nodes/orders/jobs/support/content/marketing/bot/update/backup/import/settings/staff (`views/admin/*`), layout `views/layouts/admin.php`, scripts `admin-ui.js`, `bot-menu-editor.js`, `plan-periods.js`, `tickets.js`.
- Static files отдаются напрямую из `public/assets`; upload media лежит вне document root и отдаётся через controller.

## 14. Передать следующему этапу

Это **не список подтверждённых уязвимостей**. Это точки, для которых текущей инвентаризации недостаточно и нужен профильный анализ/локальные regression tests:

1. **Admin RBAC semantics:** `Auth::canAdmin` разрешает operator без единой строки `admin_permissions` все sections, кроме `staff` (`src/Core/Auth.php:70-74`). На authorization-этапе установить, является ли это намеренным backward-compatible default, и проверить каждый privileged handler независимо от path grouping.
2. **Subscription capability scope:** token открывает keys/device list, а token+CSRF позволяет удалять устройство без user account session (`src/Http/SubscriptionController.php:71-169`). На capability/CSRF-этапе формализовать threat model, leakage channels, token rotation и ожидаемый объём полномочий.
3. **Login abuse controls:** в `AdminController::login` и email login видна фиксированная задержка ошибки, но отдельный persisted rate-limit/lockout для web login в изученном коде не найден. Это отсутствие найденной реализации, не доказательство exploitable vulnerability; проверить на auth-этапе.
4. **Update trust:** `UpdateService::validateArchive` проверяет product/version/path/file hashes, но модель authenticity/signature отдельно не установлена; фактическая boundary — owner-uploaded archive (`src/Update/UpdateService.php:81-121`). Проверить supply-chain assumptions и rollback tests.
5. **Admin-configured egress:** `vpn_nodes.base_url`, 3X-UI-derived subscription URLs и SMTP host являются network destinations. Провести SSRF/egress/TLS review локально, включая redirects, DNS/private ranges и `verify_tls=false` semantics.
6. **XSS/output completeness:** есть системный `Web::escape` и безопасный DOM pattern в ticket JS, но требуется автоматическая инвентаризация всех raw `<?=`, HTML templates, admin-configurable HTML/URLs и Telegram parse-mode contexts.
7. **Sensitive data lifecycle:** проверить retention/redaction для `provider_payload`, webhook payload, raw VPN links, connection IPs, device fingerprints, logs, tombstones, imports и backups.
8. **Installer/deploy state:** проверить эксплуатационные permissions, web-server rules и поведение при рассинхронизации `.env`/`APP_INSTALLED`; текущий deploy-файл не содержит полной TLS/PHP-FPM/ACL-конфигурации.
9. **Legacy/migration drift:** `user_vpn_settings` существует в миграции, но не используется текущим PHP-кодом; сверить реальные upgrade paths и итоговую production schema, не делая вывод только по fresh-install schema.

## Attack surface index

Компоненты для следующих этапов аудита:

1. `public/index.php` host routing, installer/maintenance gates, route-to-section mapping.
2. `Router::dispatch`: decoding, route parameters, method/HEAD behavior.
3. `Web` + native PHP sessions: cookie flags, trusted proxy, CSRF, redirect, old input/flash.
4. `Auth`/`AdminController`: user/admin login, logout, RBAC defaults, owner-only actions, brute-force/session lifecycle.
5. `EmailAuthService`/`UserService`: registration, reset/change email, code/token generation, expiry, attempts, account linking.
6. Telegram webhook, `BotService`, `BotAccessGate`, support forum mirroring and bot commands/callback authorization.
7. Subscription capability endpoints, token generation/rotation/tombstones, HWID/device accounting, cache and key display.
8. `ProvisioningService`/`SubscriptionAdminService`: lifecycle consistency, retry, expiry/delete/rotate, cross-node rollback.
9. `ThreeXUiClient`/node admin: configurable destination, TLS mode, credential storage, modern/legacy API payloads, link and activity parsing.
10. Payment state machines: base order, device/traffic/reset/renewal/catalog, CryptoPay HMAC, YooKassa re-fetch, amount/currency/metadata checks, webhook idempotency.
11. Referral balance/withdrawal/commission and promo redemption transaction boundaries.
12. Ticket/support/broadcast/content HTML + Telegram output encoding, media and URL handling.
13. SQL construction across controllers/services; prepared statements, driver-specific fragments, update migration execution.
14. `UpdateService`: ZIP paths, manifest trust, hashes, atomic replace, migrations, backup/rollback, maintenance behavior.
15. `BackupService`: backup password/key model, archive format, safe export, download/send authorization, retention and restore procedure.
16. `LegacyImportService`: ZIP/SQLite parsing, staging paths, resource limits, identity/referral/subscription reconciliation and optional provisioning.
17. `JobWorker`/cron: secret exposure, replay/concurrency, stuck claims, retry/idempotency and external side effects.
18. `HttpClient`/SMTP: SSRF, DNS rebinding/private networks, TLS verification, CA selection, timeouts, response/resource limits, credential leakage.
19. Filesystem/storage/logging: permissions, public reachability, symlinks, temp files, logs, cache, news media, SQLite WAL/SHM, backups/imports/updates.
20. Views and `public/assets`: full XSS/DOM-XSS/open-redirect review, CSP absence/policy decisions, vendored JS provenance.
21. Fresh install vs migrations vs actual deployed schema; SQLite/MySQL behavioral parity.
22. Nginx/aaPanel/PHP-FPM operational configuration, three-domain cookie/host isolation, TLS, body limits and cron scheduling.
