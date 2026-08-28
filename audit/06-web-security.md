# 06. Аудит безопасности веб-слоя

Дата: 2026-08-26  
Версия из `VERSION`: **0.3.42** (`VERSION:1`)  
Проверенный checkout: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`

## 1. Границы и методика

Проверены front controller, Router, HTTP-контроллеры, формы и JavaScript, web/Telegram-вывод пользовательского контента, SQL-вызовы, webhook-проверки, исходящие и ответные HTTP-заголовки, а также приложенный фрагмент Nginx-конфигурации.

README не использовался как доказательство реализации. Файлы других этапов из `/audit/` не читались. Production-код не изменялся. Внешние серверы не проверялись.

Классификация в отчёте:

- **подтверждённая уязвимость** — имеется достижимый путь от контролируемого ввода к нарушению свойства безопасности;
- **потенциальный риск** — опасный путь существует, но эксплуатация зависит от не подтверждённого окружения или дополнительного компрометированного компонента;
- **hardening** — защита в глубину, отсутствие которой само по себе не доказывает эксплуатацию;
- **отсутствие информации** — вывод зависит от reverse proxy, PHP/runtime или production-конфигурации, которых в checkout нет.

### Ограничения проверки

Доступного PHP runtime нет:

```text
$ php -v
zsh:1: command not found: php

$ composer --version
zsh:1: command not found: composer

$ semgrep --version
zsh:1: command not found: semgrep
```

Поэтому выполнены статический code/data-flow review, полный статический реестр маршрутов и локальная моделирующая проверка нормализации URI на Ruby. PHP lint, PHPUnit/интеграционные HTTP-тесты и подтверждение фактических response headers не выполнялись. Это не является доказательством поведения production.

## 2. Итог

| ID | Результат | Severity | Кратко |
|---|---|---:|---|
| WEB-01 | Подтверждённая уязвимость | High | Закодированный разделитель `%2F` меняет административный маршрут после секционной авторизации и позволяет оператору с правом `system` обращаться к запрещённым разделам |
| WEB-02 | Подтверждённая уязвимость | Low | Router глобально исполняет любой GET-handler для `HEAD`, включая одноразовый вход, cron и изменение статуса прочтения тикетов |
| RISK-01 | Потенциальный риск | — | Клиентские заголовки копируются в исходящий запрос к upstream без явного удаления CR/LF/NUL |
| RISK-02 | Потенциальный риск | — | Платёжный URL от provider сохраняется и передаётся в `Location` без локальной allowlist-проверки host |
| RISK-03 | Потенциальный риск / отсутствие информации | — | Для чувствительных HTML/JSON-ответов нет явной общей политики `Cache-Control`; фактическое поведение может зависеть от PHP и reverse proxy |

Подтверждённых CSRF, XSS, SQL injection, response/email header injection, CRLF/log injection, HTML/Telegram injection, open redirect или Host-header injection в исследованных путях не выявлено. Это вывод статического аудита с указанными выше ограничениями, а не утверждение об отсутствии ошибок во всём развёрнутом окружении.

## 3. CSRF: полный POST-контур

### 3.1. Механизм

`Web::csrfToken()` создаёт 24 случайных байта и хранит hex-токен в сессии; `Web::requireCsrf()` принимает `_csrf` или `X-CSRF-Token`, сравнивает через `hash_equals` и возвращает 419 при ошибке (`src/Core/Web.php:28-45`). Cookie сессии имеет `HttpOnly` и `SameSite=Lax`; `Secure` зависит от HTTPS/configured proxy (`src/Core/Web.php:9-25`).

Статический реестр обнаружил **94 регистрации POST** в `public/index.php`:

- 91 регистрация обычных POST вызывает `Web::requireCsrf()`; две регистрации `/s/{token}/devices/{deviceId}/delete` относятся к взаимоисключающим веткам отдельного subscription-host и общего/local Router;
- 3 webhook POST намеренно не используют session-CSRF и аутентифицируются protocol-specific способом;
- установщик находится вне Router, но `InstallerController::install()` вызывает `Web::requireCsrf()` (`public/index.php:23-31`, `src/Http/InstallerController.php:27-36`).

Logout защищён в обоих интерфейсах: пользовательский `WebController::logout()` (`public/index.php:120`, `src/Http/WebController.php:231-235`, форма `views/layouts/app.php:29-33`) и административный `AdminController::logout()` (`public/index.php:156`, `src/Http/AdminController.php:111-116`, форма `views/layouts/admin.php:149-154`).

Удаление устройства защищено в `SubscriptionController::deleteDevice()` до поиска/изменения записи (`src/Http/SubscriptionController.php:157-168`); форма содержит токен (`views/subscription/show.php:132-135`).

Единственный клиентский AJAX POST — отправка ответа в тикет. Скрипт посылает `new FormData(form)`, а формы содержат `_csrf` (`public/assets/tickets.js:159-172`, `views/support/show.php:44-57`, `views/admin/tickets/show.php:46-67`). GET polling сообщений расположен в `public/assets/tickets.js:114-131`.

### 3.2. Реестр каждого POST

Формат: `маршрут → Controller::method`; все строки с отметкой `[CSRF]` вызывают `Web::requireCsrf()` в начале state-changing handler.

#### Public/cabinet/subscription/installer

```text
POST /install                                             → InstallerController::install [CSRF] (вне Router)
POST /login/email                                         → WebController::emailLogin [CSRF]
POST /password/forgot                                     → WebController::requestPasswordReset [CSRF]
POST /password/reset                                      → WebController::resetPassword [CSRF]
POST /register                                            → WebController::register [CSRF]
POST /register/verify                                     → WebController::verifyEmail [CSRF]
POST /logout                                              → WebController::logout [CSRF]
POST /cabinet/profile/email/request                       → WebController::requestProfileEmail [CSRF]
POST /cabinet/profile/email/verify                        → WebController::verifyProfileEmail [CSRF]
POST /cabinet/profile/password                            → WebController::updateProfilePassword [CSRF]
POST /cabinet/promo-code                                  → WebController::redeemPromoCode [CSRF]
POST /cabinet/subscriptions/{subscriptionId}/name         → WebController::updateSubscriptionName [CSRF]
POST /checkout/{planId}/{provider}                        → WebController::checkout [CSRF]
POST /cabinet/subscriptions/{subscriptionId}/renew/{provider}
                                                          → WebController::checkoutSubscriptionRenewal [CSRF]
POST /cabinet/subscriptions/{subscriptionId}/devices/{provider}
                                                          → WebController::checkoutDeviceUpgrade [CSRF]
POST /cabinet/subscriptions/{subscriptionId}/traffic/{provider}
                                                          → WebController::checkoutTrafficAddon [CSRF]
POST /cabinet/subscriptions/{subscriptionId}/traffic-reset/{provider}
                                                          → WebController::checkoutTrafficReset [CSRF]
POST /cabinet/catalog/{code}/{provider}                   → WebController::checkoutCatalog [CSRF]
POST /support                                             → WebController::createTicket [CSRF]
POST /support/{id}                                        → WebController::replyTicket [CSRF]
POST /s/{token}/devices/{deviceId}/delete                 → SubscriptionController::deleteDevice [CSRF]
```

Доказательство регистрации: `public/index.php:25-26,63,110-150`. Доказательство проверок: `src/Http/WebController.php:95-233,360-640`, `src/Http/SubscriptionController.php:157-168`, `src/Http/InstallerController.php:27-36`.

#### Admin

```text
POST /admin/login                                         → AdminController::login [CSRF]
POST /admin/logout                                        → AdminController::logout [CSRF]
POST /admin/plans/new                                     → AdminController::savePlan [CSRF]
POST /admin/plans/{id}                                    → AdminController::savePlan [CSRF]
POST /admin/plans/{id}/move                               → AdminController::movePlan [CSRF]
POST /admin/servers/sync                                  → AdminController::syncAllServers [CSRF]
POST /admin/nodes/new                                     → AdminController::saveNode [CSRF]
POST /admin/nodes/{id}                                    → AdminController::saveNode [CSRF]
POST /admin/nodes/{id}/test                               → AdminController::testNode [CSRF]
POST /admin/nodes/{id}/sync-inbounds                      → AdminController::syncNodeInbounds [CSRF]
POST /admin/nodes/{id}/inbound-names                      → AdminController::saveInboundNames [CSRF]
POST /admin/subscription-notices                          → AdminController::saveSubscriptionNotices [CSRF]
POST /admin/subscription-notices/reminders                → AdminController::saveSubscriptionReminders [CSRF]
POST /admin/subscription-notices/custom                   → AdminController::saveCustomSubscriptionNotice [CSRF]
POST /admin/subscription-notices/custom/{id}/delete       → AdminController::deleteCustomSubscriptionNotice [CSRF]
POST /admin/tickets/{id}/reply                            → AdminController::replyTicket [CSRF]
POST /admin/tickets/{id}/close                            → AdminController::closeTicket [CSRF]
POST /admin/templates                                     → AdminController::saveTemplate [CSRF]
POST /admin/support-faq/categories                        → AdminController::saveFaqCategory [CSRF]
POST /admin/support-faq/items                             → AdminController::saveFaqItem [CSRF]
POST /admin/instructions                                  → AdminController::saveInstruction [CSRF]
POST /admin/users/bulk                                    → AdminController::bulkUsers [CSRF]
POST /admin/users/new                                     → AdminController::createUser [CSRF]
POST /admin/users/{id}/tag                                → AdminController::saveUserTag [CSRF]
POST /admin/users/{id}/block                              → AdminController::toggleUserBlock [CSRF]
POST /admin/users/{id}/delete                             → AdminController::deleteUser [CSRF]
POST /admin/users/{id}/profile                            → AdminController::saveUserProfile [CSRF]
POST /admin/users/{id}/referral                           → AdminController::saveUserReferral [CSRF]
POST /admin/users/{id}/referral-balance                   → AdminController::adjustUserReferralBalance [CSRF]
POST /admin/users/{id}/subscriptions                      → AdminController::createUserSubscription [CSRF]
POST /admin/users/{id}/connections/sync                   → AdminController::syncUserConnections [CSRF]
POST /admin/users/{id}/demo                               → AdminController::createUserDemo [CSRF]
POST /admin/subscriptions/{id}/devices/reset              → AdminController::resetSubscriptionDevices [CSRF]
POST /admin/subscriptions/{id}/rotate                     → AdminController::rotateSubscription [CSRF]
POST /admin/subscriptions/{id}/check                      → AdminController::checkSubscription [CSRF]
POST /admin/subscriptions/{id}/retry                      → AdminController::retrySubscription [CSRF]
POST /admin/subscriptions/{id}/days                       → AdminController::adjustSubscriptionDays [CSRF]
POST /admin/subscriptions/{id}/expires-at                 → AdminController::setSubscriptionExpiration [CSRF]
POST /admin/subscriptions/{id}/limits                     → AdminController::updateSubscriptionLimits [CSRF]
POST /admin/subscriptions/{id}/delete                     → AdminController::deleteSubscription [CSRF]
POST /admin/jobs/{id}/retry                               → AdminController::retryJob [CSRF]
POST /admin/broadcasts                                    → AdminController::createBroadcast [CSRF]
POST /admin/promotions                                    → AdminController::createPromotion [CSRF]
POST /admin/promotions/settings                           → AdminController::saveReferralSettings [CSRF]
POST /admin/promotions/{id}/toggle                        → AdminController::togglePromotion [CSRF]
POST /admin/referral-withdrawals/{id}/{action}            → AdminController::processReferralWithdrawal [CSRF]
POST /admin/promo-codes                                   → AdminController::createPromoCodes [CSRF]
POST /admin/promo-codes/{code}/toggle                     → AdminController::togglePromoCode [CSRF]
POST /admin/promo-codes/{code}/delete                     → AdminController::deletePromoCode [CSRF]
POST /admin/catalog                                       → AdminController::saveCatalogProduct [CSRF]
POST /admin/bot-menu                                      → AdminController::saveBotMenuButton [CSRF]
POST /admin/bot-menu/texts                                → AdminController::saveBotTexts [CSRF]
POST /admin/bot-menu/{id}/delete                          → AdminController::deleteBotMenuButton [CSRF]
POST /admin/bot-settings                                  → AdminController::saveBotSettings [CSRF]
POST /admin/bot-settings/confirm-forum                    → AdminController::confirmSupportForum [CSRF]
POST /admin/updates                                       → AdminController::uploadUpdate [CSRF]
POST /admin/backups/settings                              → AdminController::saveBackupSettings [CSRF]
POST /admin/backups/full                                  → AdminController::createFullBackup [CSRF]
POST /admin/backups/test-telegram                         → AdminController::testBackupTelegram [CSRF]
POST /admin/backups/settings/download                     → AdminController::downloadSettingsBackup [CSRF]
POST /admin/backups/{id}/send                             → AdminController::sendBackup [CSRF]
POST /admin/backups/imports/analyze                       → AdminController::analyzeLegacyImports [CSRF]
POST /admin/backups/imports/{id}/recheck                  → AdminController::recheckLegacyImport [CSRF]
POST /admin/backups/imports/{id}                          → AdminController::runLegacyImport [CSRF]
POST /admin/settings                                      → AdminController::saveSettings [CSRF]
POST /admin/settings/cleanup-expired                      → AdminController::cleanupExpiredSubscriptions [CSRF]
POST /admin/settings/refresh-sber-rate                    → AdminController::refreshSberRate [CSRF]
POST /admin/settings/apply-sber-rate                      → AdminController::applyManualSberRate [CSRF]
POST /admin/profile                                       → AdminController::saveProfile [CSRF]
POST /admin/staff                                         → AdminController::saveStaff [CSRF]
```

Регистрации находятся в `public/index.php:154-256`; каждый перечисленный handler содержит `Web::requireCsrf()` в `src/Http/AdminController.php` (68 вызовов). Для важных специальных случаев: login/logout — `src/Http/AdminController.php:93-116`, settings — `src/Http/AdminController.php:2242-2349`, device actions — `src/Http/AdminController.php:1344-1440`.

### 3.3. Webhook-исключения

| POST | Почему session-CSRF не применяется | Доказательство отдельной аутентификации |
|---|---|---|
| `/webhooks/telegram` | server-to-server Bot API | обязательный `X-Telegram-Bot-Api-Secret-Token`, непустой configured secret и `hash_equals`: `src/Http/WebhookController.php:22-38` |
| `/webhooks/cryptopay` | server-to-server payment event | HMAC-SHA256 raw body с secret, производным от token: `src/Payment/CryptoPayGateway.php:49-57`; проверка до разбора/изменения заказа: `src/Payment/PaymentService.php:232-267` |
| `/webhooks/yookassa` | server-to-server payment event | входное тело не считается доверенным: payment повторно запрашивается по TLS у API ЮKassa, затем сверяются metadata, сумма, валюта, статус и `paid`: `src/Payment/PaymentService.php:269-299`, `src/Payment/YooKassaGateway.php:86-93`, TLS-параметры `src/Core/HttpClient.php:41-49` |

Повторные payment events дедуплицируются через `webhook_events(provider,event_key)` (`src/Payment/PaymentService.php:418-439`, `database/schema.sql:576-584`).

**Вывод по CSRF:** подтверждённого CSRF не выявлено. Webhook-исключения имеют техническое обоснование и собственные проверки подлинности/authoritative verification.

## 4. XSS и HTML/DOM-контексты

Базовая функция контекстного HTML-экранирования использует `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` (`src/Core/Web.php:112-115`). `View::render()` загружает только server-chosen template/layout paths (`src/Core/View.php:11-24`); `$content` в layout является уже отрендеренным доверенным шаблоном, а не прямым пользовательским значением (`views/layouts/app.php:39-45`, `views/layouts/admin.php:156-159`).

### 4.1. Проверенные пользовательские источники и sinks

| Контент | Источник/хранение | Web/UI/JS sink | Результат |
|---|---|---|---|
| Тикеты, темы, ответы, цитаты | prepared INSERT в `tickets`, `ticket_messages`: `src/Domain/TicketService.php:24-51,80-104`; таблицы `database/schema.sql:467-500` | HTML-текст и `data-*` экранированы: `views/support/show.php:9-38`, `views/admin/tickets/show.php:9-40`; AJAX создаёт DOM через `createElement`/`textContent`: `public/assets/tickets.js:38-79` | Stored/DOM/attribute XSS не подтверждён |
| Имя/username пользователя | prepared update в `src/Domain/UserService.php:143-154`; `users` | `Web::escape` в cabinet/admin: `views/cabinet.php:45`, `views/admin/users.php:77-82`, `views/admin/user.php:23-25`; Telegram-ссылка использует `rawurlencode` и HTML escape: `src/Domain/TicketService.php:429-442` | XSS/Telegram HTML injection не подтверждены |
| Имя подписки | owner check, control-char/length validation и prepared upsert: `src/Domain/SubscriptionNameService.php:12-41`; `subscription_names`: `database/schema.sql:374-381` | HTML/output/header значения escaped либо base64/rawurlencode: `views/cabinet.php:70-75`, `views/subscription/show.php:122-134`, `src/Http/SubscriptionController.php:220-247` | XSS/header injection не подтверждены |
| FAQ | validation/prepared upsert: `src/Domain/SupportFaqService.php:48-75`; таблицы `database/schema.sql:23-43` | public/admin output escaped: `views/support/index.php:13-37`, `views/admin/support-faq.php:4-7`; Telegram variables escaped: `src/Telegram/BotService.php:1182-1205` | Stored XSS/Telegram HTML injection не подтверждены |
| Инструкции | slug allowlist и prepared INSERT/UPDATE: `src/Http/AdminController.php:763-783`; таблица `database/schema.sql:527-538` | public list/body escaped: `views/instructions/index.php:1-2`, `views/instructions/show.php:1-2`; route lookup prepared: `src/Http/WebController.php:685-695`; Telegram variables escaped: `src/Telegram/BotService.php:1248-1269` | URL/HTML/Telegram injection не подтверждены |
| Broadcasts/новости/media | validation, prepared INSERT: `src/Domain/BroadcastService.php:25-108`; `broadcasts`: `database/schema.sql:601-628` | cabinet title/message escaped: `views/cabinet.php:166-180`; Telegram text escaped: `src/Domain/BroadcastService.php:408-417`; upload MIME allowlist и random filename: `src/Domain/BroadcastService.php:364-405`; media route filename allowlist/fixed MIME: `src/Http/WebController.php:339-356` | Stored XSS/content-type confusion не подтверждены |
| Bot menu | type/callback/style allowlists и prepared statements: `src/Domain/BotMenuService.php:76-120`; таблица `database/schema.sql:45-60` | JSON помещается в escaped `data-*`: `views/admin/bot-menu.php:55-60`; preview использует `textContent`/DOM nodes: `public/assets/bot-menu-editor.js:45-90` | DOM/attribute XSS не подтверждён; URL scheme вынесен в hardening |
| Bot text templates | encrypted `system_settings`, prepared save: `src/Domain/BotTextService.php:120-154,187-215` | Telegram намеренно использует `parse_mode=HTML`: `src/Telegram/TelegramApi.php:44-78`; динамические пользовательские variables на проверенных call-sites проходят `self::e`, например FAQ/instructions/tickets: `src/Telegram/BotService.php:1193-1205,1261-1269`, `src/Domain/TicketService.php:158-194` | Пользовательская Telegram HTML injection не подтверждена; администраторский HTML — заявленная функция шаблонов |
| Серверы/inbounds | `vpn_nodes`, `vpn_inbounds`: `database/schema.sql:163-201`; prepared update names: `src/Http/AdminController.php:596-633` | названия выводятся через `Web::escape`, в том числе `views/admin/servers.php:38-70`, `views/subscription/show.php:125-127` | Stored XSS не подтверждён |
| Referral | prepared queries/updates в `src/Domain/ReferralService.php`; таблицы `database/schema.sql:212-242,290-341` | links/comments/profile data escaped: `views/cabinet.php:162`, `views/admin/promotions.php:28-51`; Telegram variables escaped на call-sites `src/Telegram/BotService.php:195-218,1086-1096` | HTML/URL/Telegram injection не подтверждены |
| Catalog | code/type validation и prepared upsert/select: `src/Payment/CatalogService.php:24-76`; таблицы `database/schema.sql:813-845` | public/admin name/description escaped: `views/cabinet.php:179-180`, `views/admin/catalog.php:18-19` | Stored XSS/SQL injection не подтверждены |
| Admin reply templates | code allowlist и prepared INSERT/UPDATE: `src/Http/AdminController.php:719-753`; `reply_templates`: `database/schema.sql:517-525` | form values/body escaped: `views/admin/templates.php:15-20`; ticket select `data-body` escaped и присваивается textarea `.value`: `views/admin/tickets/show.php:55-64`, `public/assets/tickets.js:152-157` | Attribute/DOM XSS не подтверждён |

Reflected inputs (поиск/filters, old form values, flash messages) также выводятся через `Web::escape`; примеры: `views/admin/users.php:18-33`, `views/layouts/app.php:40-42`, `views/layouts/admin.php:147-157`. В проверенном прикладном JavaScript пользовательские сообщения не передаются в `innerHTML`.

**Вывод по XSS:** подтверждённых reflected, stored, DOM, HTML-attribute, URL- или JavaScript-context XSS не выявлено.

## 5. Injection

### 5.1. SQL injection

Данные маршрутов/form/query в исследованных CRUD-путях передаются как bound parameters. Отдельно проверены динамические SQL-фрагменты:

- transport column тикета ограничен двумя константами до конкатенации (`src/Domain/TicketService.php:367-374`);
- broadcast audience выбирает один из фиксированных фрагментов через `match` (`src/Domain/BroadcastService.php:347-358`);
- таблица отменяемого payment выбирается через фиксированный `match` (`src/Payment/PaymentService.php:370-385`);
- bulk-user placeholders строятся после `array_map('intval')`, значения bindятся (`src/Http/AdminController.php:885-904`);
- динамические `LIMIT` предварительно clamp/cast в int (`src/Domain/ReferralService.php:334-340`, `src/Backup/BackupService.php:203-206`, `src/Import/LegacyImportService.php:64-70`);
- backup table identifiers поступают из констант или DB metadata и проходят `/^[A-Za-z0-9_]+$/` (`src/Backup/BackupService.php:121-129,319-348`);
- SQLite migration identifiers извлекаются regex с `[A-Za-z0-9_]+` (`src/Update/UpdateService.php:247-277`).

**Вывод:** подтверждённого SQL injection не выявлено.

### 5.2. Response/header/email/CRLF/log injection

- `Content-Disposition` backup очищает quote/CR/LF и применяет `basename` (`src/Http/AdminController.php:2788-2794`).
- News MIME определяется только из allowlisted extension после строгого filename regex (`src/Http/WebController.php:339-356`).
- Subscription response headers используют integer, `base64_encode`, `rawurlencode` и HTTP(S)-URL, валидируемые в admin settings (`src/Http/SubscriptionController.php:185-247`, `src/Http/AdminController.php:2292-2319`).
- Mail recipient/from проходят `FILTER_VALIDATE_EMAIL`; subject/from-name очищаются от CR/LF и MIME-base64-кодируются; SMTP hostname фильтруется (`src/Core/MailService.php:11-35,40-83,115-123`).
- Logger получает константные message-строки, а переменный context сериализует JSON, поэтому переводы строк внутри значений экранируются (`src/Core/Logger.php:9-34`; call-sites, например `src/Http/WebhookController.php:36,49,64`).
- Telegram user content экранируется `htmlspecialchars` до `parse_mode=HTML`, как показано в разделе 4; broadcasts дополнительно используют `BroadcastService::sanitizeTelegramHtml()` (`src/Domain/BroadcastService.php:408-417`).

**Вывод:** подтверждённых response-header, email-header, CRLF, log, HTML или Telegram Markdown/HTML injection не выявлено.

### 5.3. RISK-01 — потенциальная инъекция в исходящие upstream-заголовки

`SubscriptionService::upstreamHeaders()` копирует `HTTP_USER_AGENT` и configured device-ID headers из `$_SERVER` без явного удаления `\r`, `\n` и NUL (`src/Vpn/SubscriptionService.php:529-542`). Затем `HttpClient::request()` конкатенирует имя/значение в строки cURL header list (`src/Core/HttpClient.php:36-49`). Путь достигается при запросе `/s/{token}`, если stored links пусты и задан `remote_subscription_url` (`src/Vpn/SubscriptionService.php:153-190`).

Это **потенциальный риск**, а не подтверждённая уязвимость: типичный Nginx/PHP стек отклоняет CR/LF в входных заголовках, а поведение установленной версии libcurl не проверено из-за отсутствия runtime. Безопасное усиление: allowlist допустимых имён, удаление/отклонение `[\x00\r\n]` в значениях и локальный fake-upstream regression test, подтверждающий ровно один header field.

## 6. HTTP security

| Проверка | Кодовое доказательство | Классификация/вывод |
|---|---|---|
| Content sniffing | глобальный `X-Content-Type-Options: nosniff`: `public/index.php:17`; также subscription response: `src/Http/SubscriptionController.php:201-203,229-233` | Реализовано |
| Clickjacking | глобальный `X-Frame-Options: DENY`: `public/index.php:18` | Реализовано |
| Referrer/Permissions | `strict-origin-when-cross-origin`, запрет camera/microphone/geolocation: `public/index.php:19-20` | Реализовано |
| CSP | нет в `public/index.php:17-20` и приложенном Nginx snippet `deploy/nginx-vpn-cabinet.conf:1-15` | Hardening; отсутствие CSP само по себе не названо уязвимостью |
| HSTS | нет в PHP и приложенном Nginx snippet | Отсутствие информации о TLS-vhost/aaPanel/edge; hardening на HTTPS edge |
| CORS | приложение не отправляет `Access-Control-Allow-*`; AJAX использует `credentials: same-origin`: `public/assets/tickets.js:114-131,167-172` | По коду действует browser same-origin default; фактические edge headers не известны |
| Cache-Control | explicit `no-store` есть у subscription text/notice (`src/Http/SubscriptionController.php:192-247`) и backup download (`src/Http/AdminController.php:2788-2794`); news media намеренно public immutable (`src/Http/WebController.php:339-356`) | Для authenticated HTML/JSON нет общей explicit policy — RISK-03/нужна runtime-проверка PHP session cache limiter и proxy |
| Host header | при разных configured hosts неизвестный host получает 421 (`public/index.php:42-52`); absolute URLs строятся из Config; installer defaults из Host отображаются escaped и submitted URL обязан быть HTTPS bare domain (`src/Http/InstallerController.php:163-202`) | Подтверждённой Host-header injection не выявлено; поведение edge неизвестно |
| Open redirect | `Web::redirect` принимает только локальный path либо строку с literal `http://`/`https://` (`src/Core/Web.php:84-90`); пользовательский admin `return_to` allowlisted (`src/Http/AdminController.php:885-895`) | Прямого user-controlled open redirect не найдено; provider URL — RISK-02 |

### RISK-02 — provider-controlled payment redirect

Платёжные сервисы сохраняют `payment_url`, полученный из Crypto Pay/ЮKassa, например `src/Payment/CatalogService.php:99-116`, а `WebController` передаёт его в `Web::redirect`, например `src/Http/WebController.php:485-499,503-512,535-573`. `Web::redirect()` не проверяет host (`src/Core/Web.php:84-90`).

Это не подтверждённый open redirect: обычный web input URL не контролирует, запросы к provider выполняются с TLS verification и без follow redirects (`src/Core/HttpClient.php:41-49`). Эксплуатация требует злонамеренного/скомпрометированного provider response, локальной подмены БД либо иного нарушения trust boundary. Hardening: перед сохранением/redirect разрешать только `https`, запрещать credentials/control chars и проверять documented provider host allowlist; локальный regression test должен отклонять `https://attacker.invalid/`.

### RISK-03 — cache policy чувствительных ответов

В authenticated HTML/JSON handlers нет явного общего `Cache-Control: no-store, private`. PHP `session_start()` может выставлять cache-limiter headers в зависимости от `session.cache_limiter`, но ini/runtime отсутствуют. Поэтому это **потенциальный риск и отсутствие информации**, а не подтверждённая утечка. Рекомендуется явно добавлять `Cache-Control: no-store, private` и `Pragma: no-cache` для login/cabinet/admin/ticket JSON/payment pages и проверять фактические headers локальным `curl -I` через тот же Nginx/PHP-FPM стек.

### Hardening HTTP

1. Включить `Strict-Transport-Security` на TLS-vhost после подтверждения полного HTTPS coverage, предпочтительно `max-age=31536000; includeSubDomains` (preload только после отдельного operational решения).
2. Ввести CSP сначала в `Report-Only`; текущие inline `style`/`onclick`/`onsubmit` потребуют nonce/hash либо выноса обработчиков.
3. Добавить `Content-Security-Policy: frame-ancestors 'none'` как современное дополнение к `X-Frame-Options: DENY`.
4. Явно задать `Cache-Control` для чувствительных страниц независимо от PHP ini и reverse proxy.
5. Для Bot menu URL заменить один `FILTER_VALIDATE_URL` (`src/Domain/BotMenuService.php:76-91`) на allowlist разрешённых схем/host policy. Сейчас значение задаёт администратор и передаётся в Telegram button (`src/Telegram/BotService.php:1209-1213`), поэтому это hardening, а не доказанная web-XSS.

## 7. Router и необычные encoded paths

Router переводит любой `HEAD` в `GET`, затем выполняет один `rawurldecode`, удаляет trailing slash и сопоставляет параметры как `([^/]+)` (`src/Core/Router.php:27-53`). Front controller до этого использует **не декодированный** `parse_url(..., PHP_URL_PATH)` для host isolation и административной секционной авторизации (`public/index.php:22,42-52,69-105`).

Локальная моделирующая проверка дала:

```text
/admin%2Ftickets      | predecode_section=system  | routed=/admin/tickets
/admin%252Ftickets    | predecode_section=system  | routed=/admin%2Ftickets
/admin/%2E%2E/tickets | predecode_section=system  | routed=/admin/../tickets
/admin/tickets/       | predecode_section=support | routed=/admin/tickets
/admin%2Fusers        | predecode_section=system  | routed=/admin/users
```

| Вариант | Результат |
|---|---|
| `%2F` / `%2f` | после секционной авторизации становится структурным `/`; подтверждён WEB-01 |
| `%2E` | декодируется в `.`, но Router не нормализует dot-segments; проверенный `/admin/%2E%2E/tickets` не совпадает с зарегистрированным маршрутом; traversal не подтверждён |
| двойное кодирование `%252F` | декодируется один раз в literal `%2F`; второго decode-sink на маршруте не найден, route не совпадает |
| trailing slash | `rtrim` делает `/admin/tickets/` эквивалентным `/admin/tickets`; секционная проверка остаётся `support`, отдельного bypass не выявлено |
| `HEAD` | глобально сопоставляется с GET и исполняет side effects; подтверждён WEB-02 |

## 8. Подтверждённые уязвимости

### WEB-01 — обход секционных прав администратора через encoded slash

- **ID:** WEB-01
- **Severity:** High
- **CWE:** CWE-863 — Incorrect Authorization
- **OWASP:** OWASP Top 10 2021 A01 — Broken Access Control
- **Затронутые файлы:**
  - `public/index.php:22,42-52,69-105,154-256`;
  - `src/Core/Router.php:27-53`;
  - `src/Core/Auth.php:52-77`;
  - пример достижимого sink: `src/Http/AdminController.php:636-716`;
  - модель прав: `database/schema.sql:3-21`;
  - данные тикетов: `database/schema.sql:467-500`.
- **Маршруты/API:** пример `GET /admin%2Ftickets`, `GET /admin%2Ftickets/{id}`, `POST /admin%2Ftickets/{id}/reply`, `POST /admin%2Ftickets/{id}/close`; аналогично маршруты users/vpn/content/marketing, если соответствующий handler не имеет дополнительной owner-only проверки.
- **Условия эксплуатации:**
  1. атакующий имеет действующую сессию admin с ролью `operator`;
  2. у оператора есть строка `admin_permissions.section_key='system'`, но нет разрешения целевого раздела, например `support`;
  3. запрос поступает на admin/shared host и сохраняет `%2F` до PHP front controller (обычное поведение URI в Nginx/PHP нужно подтвердить интеграционным тестом; сам PHP code-path однозначен после получения такого `REQUEST_URI`);
  4. для POST атакующий использует свой действующий CSRF token. CSRF не устраняет authorization bypass.
- **Последствия:** чтение чужих административных разделов и выполнение доступных там действий с правами оператора. На примере support — чтение всех тикетов/пользовательского контента и возможность отвечать/закрывать тикеты. Дополнительные owner-only проверки, где они есть, сохраняются; уязвимость не превращает operator в owner и не аутентифицирует anonymous user.
- **Доказательство из кода:**
  1. `$path` получается без `rawurldecode` (`public/index.php:22`).
  2. `/admin%2Ftickets` начинается с `/admin`, но не с `/admin/tickets`, поэтому `match` выбирает `default => 'system'` (`public/index.php:81-93`).
  3. `Auth::canAdmin('system')` проверяет именно строку `admin_permissions` (`src/Core/Auth.php:61-77`), после чего request допускается (`public/index.php:101-104`).
  4. Router позже выполняет `rawurldecode`, получает `/admin/tickets` и вызывает зарегистрированный handler (`src/Core/Router.php:27-53`, route `public/index.php:179-183`).
  5. `AdminController::tickets()`, `ticket()`, `replyTicket()` и `closeTicket()` повторяют только `Auth::requireAdmin()`; проверки `canAdmin('support')` внутри методов нет (`src/Http/AdminController.php:636-716`).
- **Безопасный способ проверки:** только на локальном fixture. Создать operator с единственным permission `system`, выполнить обычный `GET /admin/tickets` и убедиться в 403, затем `GET /admin%2Ftickets`; уязвимая версия дойдёт до 200/рендера списка. Для POST использовать тестовую БД и транзакцию с rollback либо mock handler: normal `/admin/tickets/{id}/close` должен быть 403, encoded variant также обязан стать 403 после исправления. Не проверять production.
- **Исправление:**
  1. получить и валидировать canonical path **один раз** до maintenance/host/auth checks;
  2. либо отклонять encoded path separators `%2f`/`%5c` до decode, либо декодировать ровно один раз и передавать один и тот же canonical path и middleware, и Router без повторного decode;
  3. не выполнять двойное декодирование;
  4. как defense in depth хранить required section в route metadata или вызывать controller-level authorization guard, чтобы permission не зависел от другой интерпретации URI.
- **Regression test:** матрица для operator permissions `{system}`, `{support}`, `{users}` по normal и encoded маршрутам: `%2F`, lowercase `%2f`, `%252F`, `%2E`, trailing slash. Для каждого GET и POST expected section должен определяться по тому же canonical path, что использует Router. Operator с `system` без `support` должен получать 403 и на `/admin/tickets`, и на `/admin%2Ftickets`; owner должен сохранять доступ; anonymous — redirect/login.

### WEB-02 — HEAD глобально исполняет state-changing GET handlers

- **ID:** WEB-02
- **Severity:** Low
- **CWE:** CWE-650 — Trusting HTTP Permission Methods on the Server Side
- **OWASP:** OWASP Top 10 2021 A04 — Insecure Design
- **Затронутые файлы:**
  - `src/Core/Router.php:27-34`;
  - `public/index.php:119,137-138,145,180-181`;
  - `src/Http/WebController.php:84-92,628-634,663-675`;
  - `src/Domain/UserService.php:161-182`;
  - `src/Http/CronController.php:22-55`;
  - `src/Http/AdminController.php:649-707`.
- **Маршруты/API:** `HEAD /auth/tg/{token}`, `HEAD /internal/cron/{secret}`, `HEAD /support/{id}`, `HEAD /support/{id}/messages`, admin ticket equivalents; фактически любой GET route.
- **Условия эксплуатации:** запрос `HEAD` достигает приложения. Для magic login нужен bearer token; для cron — cron secret; для тикета — соответствующая authenticated session.
- **Последствия:**
  - одноразовый login token помечается использованным и создаётся authenticated session (`UserService::consumeLoginToken()` обновляет `used_at`: `src/Domain/UserService.php:170-181`; затем `Auth::loginUser()`: `src/Http/WebController.php:84-92`, `src/Core/Auth.php:33-38`);
  - cron запускает jobs, reminders, provisioning, cleanup, backup и DB cleanup (`src/Http/CronController.php:31-48`);
  - ticket GET/polling изменяют read state (`src/Http/WebController.php:628-634,663-669`, `src/Http/AdminController.php:649-700`).
  Link scanners/proxies часто используют HEAD, поэтому magic link может быть преждевременно потреблён. Для cron и login possession bearer secret уже даёт GET-возможность, поэтому severity ограничена Low.
- **Доказательство из кода:** Router без route-specific решения присваивает `$routeMethod = $method === 'HEAD' ? 'GET' : $method` (`src/Core/Router.php:29-33`) и вызывает тот же handler (`src/Core/Router.php:36-53`). Только subscription/media handlers местами вручную подавляют body; другие GET handlers не защищены от side effects.
- **Безопасный способ проверки:** локальная тестовая БД. (1) Создать login token, выполнить HEAD и проверить, что до исправления `login_tokens.used_at` изменился, а последующий GET отклонён. (2) Подменить cron dependencies/mocked job worker и убедиться, что HEAD не увеличивает counters. (3) Открыть fixture ticket через HEAD и проверить неизменность `ticket_read_state`. Не запускать против внешнего/production URL.
- **Исправление:** не преобразовывать HEAD в GET глобально. Добавить явную регистрацию `$router->head()` только для безопасных resource routes (`/health`, media, subscription metadata при явно проверенной семантике) либо route flag `head_safe`. Для остальных возвращать 405. Magic login должен обрабатывать HEAD без consumption; cron лучше перевести на authenticated POST либо явно отклонять HEAD; read-state менять отдельным POST или не менять при HEAD.
- **Regression test:** для каждого GET route с side effects отправить HEAD и проверить одновременно status, отсутствие изменения БД/сессии/job counters и отсутствие body. Для разрешённых resource HEAD проверить совпадение headers с GET и пустое тело.

## 9. Отсутствие информации

Не подтверждены текущим checkout:

1. Фактические заголовки TLS-vhost/aaPanel/CDN/WAF: HSTS, CSP, CORS, cache policy и удаление response headers на edge.
2. Значения PHP `session.cache_limiter`, `session.cookie_secure` после proxy, версии PHP/cURL и поведение CR/LF на Nginx → PHP-FPM → libcurl.
3. URI normalization конкретного Nginx/aaPanel до `REQUEST_URI`. WEB-01 подтверждён на уровне PHP для переданного encoded URI, но end-to-end regression должен зафиксировать реальное proxy поведение.
4. Runtime-поведение MySQL/SQLite обеих поддерживаемых конфигураций и фактические migrations: PHP runtime отсутствует.
5. Внешние provider/Telegram endpoints не тестировались и не должны тестироваться в рамках этого этапа.

## 10. Передать следующему этапу

- **Потенциальный RBAC-риск, не расширялся в отдельный auth-аудит:** `Auth::canAdmin()` считает operator без единой строки в `admin_permissions` допущенным ко всем разделам, кроме `staff` (`src/Core/Auth.php:70-74`). Возможно, это сознательная backward-compatibility политика; следующему этапу аутентификации/авторизации следует сверить её с требованиями и проверить fail-safe provisioning/deprovisioning операторов.
- После исправления WEB-01 провести отдельный controller-level RBAC regression audit всех admin routes, чтобы секционные права не зависели только от front-controller path-prefix middleware.

## 11. Приоритет исправлений

1. **WEB-01:** единый canonical path до authorization и Router + controller/route-level permission metadata.
2. **WEB-02:** убрать глобальный HEAD→GET и разрешать HEAD явно.
3. Явная no-store policy для authenticated responses и проверка фактических headers на локальном Nginx/PHP-FPM.
4. Sanitization исходящих upstream headers и provider redirect allowlist.
5. HSTS/CSP hardening на TLS edge после совместимого rollout.
