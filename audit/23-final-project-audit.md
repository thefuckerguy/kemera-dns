# Окончательный аудит проекта VPN Cabinet

Дата: 2026-08-26  
Версия исследованного пакета: `0.3.42`  
Основание: только `audit/02-functionality.md`, `audit/17-test-gap-analysis.md`, `audit/19-product-gaps.md`, `audit/20-competitor-feature-matrix.md`, `audit/21-feature-backlog.md`, `audit/22-final-security-report.md`.

Этот документ объединяет продуктовый, функциональный, конкурентный, тестовый и security-срезы. README не используется как доказательство реализации. Production, чужие внешние серверы и реальные Telegram, 3X-UI, SMTP, Crypto Pay и ЮKassa в рамках этого итогового этапа не проверялись.

# 1. Executive summary

VPN Cabinet 0.3.42 — уже не прототип, а функционально насыщенный коммерческий кабинет для продажи и сопровождения VPN-доступа поверх 3X-UI. Код подтверждает сквозные контуры регистрации, оплаты, provisioning, продления, add-ons, подписочной страницы, Telegram-бота, поддержки, рассылок, промокодов, рефералов, backup, update и cron. Функциональный аудит не нашёл заявленных в README бизнес-функций, для которых отсутствовал бы кодовый контур; восемь строк матрицы имеют статус `PARTIAL` и объединены ниже в семь областей, а одна queue-ветка является недостижимой.

Сильнейшая сторона продукта — объединение billing, Telegram, support и subscription management в одном PHP-приложении. Это отличает VPN Cabinet от Remnawave и Marzban, где сопоставимый коммерческий слой в основном дают отдельные магазины, и от 3X-UI, ориентированного прежде всего на control plane.

Главные ограничения продукта сейчас:

- управленческие показатели недостоверны или неполны: dashboard считает не все виды оплат, а часть health-карточек статична;
- нет единого финансового реестра, reconciliation, refund/chargeback workflow и продуктовой воронки;
- support, marketing и DevOps-контуры работают, но плохо масштабируются: нет SLA/assignment, событийной аналитики, heartbeat/alerts и полноценной observability;
- subscription output уступает лидерам по multi-format templates и response rules;
- отсутствуют recurring billing, 2FA, управляемые сессии и публичный scoped management API.

Security-состояние требует отдельного приоритета перед дальнейшим ростом. Итоговый security-report содержит **52 дедуплицированные подтверждённые находки: 13 High, 30 Medium и 9 Low; Critical не подтверждены**. Наиболее опасны pre-hijacking аккаунта, обход и fail-open RBAC, stored SSRF и повторное использование 3X-UI credentials, потеря оплаченных entitlement при гонках, неподписанный/неатомарный updater, ошибки Telegram forum authorization и несогласованность локального expiry с удалённым revoke.

Динамический security-baseline из разрешённого отчёта выполнялся только на временной копии с PHP 8.2.31, одноразовой SQLite-БД и loopback/fake dependencies: lint прошли 114 PHP-файлов, штатный runner завершился `OK: 193 tests`. Это локальное доказательство и не подтверждение production. MySQL, multi-worker, browser и production-equivalent проверки остаются обязательными.

Рекомендуемый порядок работ:

1. закрыть High access-control, identity, 3X-UI, Telegram и update/recovery риски;
2. сделать платежные, provisioning и revoke-процессы идемпотентными и восстанавливаемыми;
3. вернуть достоверность dashboard/health и создать единый финансовый реестр;
4. построить CI с SQLite/MySQL, HTTP/security, concurrency и fault-injection сценариями;
5. только после этого развивать onboarding, multi-format subscriptions, lifecycle automation, recurring billing и node orchestration.

# 2. Что представляет собой VPN Cabinet сейчас

VPN Cabinet — PHP 8.2/PDO web-приложение для aaPanel, которое объединяет пользовательский кабинет, публичный сайт, Telegram-бот, административную панель, биллинг и интеграцию с 3X-UI.

| Контур | Фактическая реализация | Route/API | DB | UI/Telegram |
|---|---|---|---|---|
| Регистрация и доступ | `WebController::register()`, `verifyEmail()`, `emailLogin()`; `EmailAuthService`; Telegram magic login | `/register`, `/register/verify`, `/login/email`, `/auth/tg/{token}` (`public/index.php:109-119`) | `users`, `email_accounts`, `email_verification_codes`, `login_tokens` | `views/register.php`, `views/verify-email.php`, `views/login.php`; `BotService::sendWebLink()` |
| Продажи и продления | `PaymentService`, `SubscriptionRenewalService`, `DeviceUpgradeService`, `TrafficAddonService`, `CatalogService` | `/checkout/*`, `/cabinet/subscriptions/*`, `/cabinet/catalog/*` (`public/index.php:128-137`) | `orders`, `subscription_renewal_orders`, `device_upgrade_orders`, `traffic_addon_orders`, `catalog_orders` | `views/home.php`, `views/cabinet.php`, `views/payment-success.php`; bot payment/renewal flows |
| VPN provisioning | `ProvisioningService`, `ThreeXUiClient`, `InboundSyncService` | admin node routes и payment completion | `vpn_nodes`, `vpn_inbounds`, `plan_targets`, `subscriptions`, `vpn_accesses` | node/plan/admin views; выдача subscription URL в боте |
| Подписка и устройства | `SubscriptionController`, `SubscriptionService`, `ConnectionActivityService` | `/s/{token}`, `/s/{token}/view`, device delete (`public/index.php:147-151`) | `subscriptions`, `vpn_accesses`, `device_registrations`, `vpn_connection_activity`, `vpn_connection_ips` | `views/subscription/show.php`, кабинет, Telegram device flow |
| Поддержка | `TicketService`, `SupportFaqService`, Telegram forum sync | `/support*`, `/admin/tickets*` (`public/index.php:135-141`, `179-188`) | `tickets`, `ticket_messages`, `ticket_read_state`, `reply_templates`, FAQ tables | `views/support/*`, `views/admin/tickets/*`, forum topics |
| Маркетинг и партнёры | `BroadcastService`, `PromoCodeService`, `ReferralService` | `/admin/broadcasts`, `/admin/promotions`, `/admin/promo-codes` | broadcast, promo, referral, withdrawal и ledger tables | admin campaign/promo/referral views; cabinet и Telegram |
| Эксплуатация | `CronController`, `JobWorker`, `BackupService`, `UpdateService` | `/internal/cron/{secret}`, `/health`, `/admin/jobs`, `/admin/backups`, `/admin/updates` | `jobs`, `backup_records`, `app_updates`, `system_settings` | admin jobs/backups/updates/settings |

Архитектурная граница продукта — внешний 3X-UI: VPN Cabinet продаёт, учитывает и сопровождает доступ, но не является собственным VPN core/node panel. Создание такого control plane вместо 3X-UI в backlog обоснованно отклонено.

# 3. Что полностью реализовано

Ниже `IMPLEMENTED` означает, что в разрешённом функциональном аудите найден сквозной кодовый путь. Это не означает, что внешний провайдер или production deployment проверен.

| Область | Полностью реализованные возможности | Кодовое доказательство |
|---|---|---|
| Публичный сайт и аккаунт | Landing и документы; email-регистрация с кодом; email login; профиль и смена email/пароля; Telegram linking; password reset; Telegram magic login; Telegram CAPTCHA/channel gate; редактируемые bot menus/texts | `WebController`, `EmailAuthService`, `UserService`, `BotAccessGate`, `BotMenuService`, `BotTextService`; routes `public/index.php:108-125`, `229-232`; tables `users`, `email_accounts`, `email_verification_codes`, `login_tokens`, `telegram_link_tokens`, `bot_access_checks`, `bot_menu_buttons`; соответствующие public/admin views |
| Тарифы и платежи | Тарифы и периоды; free periods; auto-demo; первая покупка и продление; device upgrade; traffic addon/reset; Crypto Pay; ЮKassa и чек; Сбер USDT/RUB; оплата реферальным балансом | `AdminController::savePlan()`, `PlanPeriodService`, `PaymentService`, `SubscriptionRenewalService`, `DeviceUpgradeService`, `TrafficAddonService`, `AutoDemoService`, `YooKassaGateway`, `CryptoPayGateway`; routes `/checkout/*`, `/cabinet/subscriptions/*`; five payable tables и `webhook_events`; plan/payment UI и bot flows |
| 3X-UI и подписки | 3X-UI provisioning; multi-node/targets; inbound sync/order/names; Flow; raw subscription; HTML/QR/deeplinks; notices/tombstones; activity/IP/risk; диагностика, retry/rebind/rotate/reset/delete; ручные user/demo/subscription; user filters/tags/block/bulk | `ThreeXUiClient`, `ProvisioningService`, `InboundSyncService`, `SubscriptionController`, `SubscriptionService`, `ConnectionActivityService`, `SubscriptionAdminService`; routes `public/index.php:147-151`, `164-173`, `193-212`; tables `vpn_nodes`, `vpn_inbounds`, `plan_targets`, `subscriptions`, `vpn_accesses`, activity/tombstone tables; subscription/admin UI |
| Поддержка и контент | FAQ и категории; инструкции; web tickets с polling/unread/reply-to; reply templates; Telegram forum topic и двусторонний sync; auto-detect/confirm forum | `SupportFaqService`, `TicketService`, `BotService::handleForumMessage()`, `AdminController::confirmSupportForum()`; routes `/support*`, `/admin/tickets*`, `/admin/templates`, `/admin/bot-settings/confirm-forum`; support/FAQ/template tables и views |
| Маркетинг и партнёры | Broadcasts по `all/active/expired`, news, JPG/PNG/WEBP/MP4, buttons/repeats; promo batch/preview/redeem; referrals/attribution/commissions; withdrawals; catalog checkout | `BroadcastService`, `PromoCodeService`, `ReferralService`, `CatalogService`; routes `/admin/broadcasts*`, `/admin/promo-codes*`, `/admin/promotions*`, `/cabinet/catalog/*`; broadcast/promo/referral/catalog tables; admin/cabinet/bot UI |
| Администрирование | Admin login/profile; staff CRUD; backups; legacy import; ZIP updates; cron orchestration; job queue/retry; expiry cleanup; reminders; web/CLI installer; centralized settings и encrypted secrets | `AdminController`, `BackupService`, `LegacyImportService`, `UpdateService`, `CronController`, `JobWorker`, `ExpiredSubscriptionCleanupService`, `SubscriptionReminderService`, `InstallerController`, `SettingsService`, `Crypto`; admin/system routes; `admins`, `backup_records`, `legacy_imports`, `app_updates`, `jobs`, settings tables; admin views |
| Дополнительно, не заявлено README | Локальный `/health`; частичный административный `audit_log`; отдельная jobs page с manual retry | `SubscriptionController::health()` (`src/Http/SubscriptionController.php:171`), `AdminController::audit()` (`src/Http/AdminController.php:2744`), `AdminController::jobs/retryJob()` (`src/Http/AdminController.php:1456`, `1463`); tables `audit_log`, `jobs`; `views/admin/jobs.php` |

# 4. Что реализовано частично

| Возможность | Что есть | Чего не хватает / ограничение | Доказательство |
|---|---|---|---|
| Три независимых адреса | Host-aware URL builders, `CABINET_URL`, `SUBSCRIPTION_PUBLIC_URL`, host dispatch | DNS/TLS и фактическая изоляция deployment локально не подтверждены | `public/index.php:45-79`; settings/env; отдельные views |
| Адаптивный интерфейс | Общие CSS/JS и responsive markup | Browser/render QA по viewport не выполнен | `public/assets`, public/admin views; только source-level UI checks в `tests/run.php:1916-1952` |
| HWID и device limit | Stable-header registration, `device_registrations`, удаление устройства, remote `limitIp/limitHwid` | Самодекларируемый header не доказывает физическое устройство; raw URI вне registry не контролируется; enforcement remote-version dependent | `SubscriptionService::registerDevice()/devices()/removeDevice()` (`src/Vpn/SubscriptionService.php:289-319`, `453-527`); `ProvisioningService.php:283-298`; `/s/{token}` |
| RBAC | Owner/operator, section permissions и route-to-section map | Zero-row operator fail-open; только секционная, а не action-level гранулярность | `Auth::canAdmin()` (`src/Core/Auth.php:61-77`), `admin_permissions`, `public/index.php:81-105`, staff UI. Security-классификация — `AUTHZ-002` в §7 |
| Dashboard/analytics | Реальные KPI, registrations/segments и часть revenue | Три health-карточки статичны; view не показывает часть рассчитанной аналитики; revenue включает не все payable kinds | `AdminController::dashboard()` (`src/Http/AdminController.php:119-171`); `views/admin/dashboard.php:25-56` |
| SQLite/MySQL | Два DSN, schemas, installer/backup branches | MySQL runtime и полный migration path не подтверждены; schema drift зафиксирован отдельно | `Database`, `database/schema.sql`, `database/schema.sqlite.sql`, installer; test bootstrap в основном SQLite |
| Audit trail | `audit_log` и вызовы `AdminController::audit()` для ряда mutations | Нет UI/filter/export и не доказано полное покрытие действий | `database/schema.sql:586-599`; `src/Http/AdminController.php:2744-2755`; route/view отсутствуют |

# 5. Что заявлено, но фактически отсутствует

**Таких функций в проверенном перечне README не выявлено.** `audit/02-functionality.md` нашёл кодовые контуры для всех рассмотренных заявленных бизнес-функций. Это не отменяет частичную реализацию deployment/runtime свойств из §4 и не подтверждает работу внешних интеграций на production.

Нельзя смешивать этот вывод с конкурентными и продуктовыми gaps. Recurring billing, 2FA, multi-format template engine, response rules, Prometheus exporter, infrastructure cost model, public management API, refund/reconciliation и health-based failover действительно не найдены, но разрешённые материалы не утверждают, что они были обещаны текущим README.

Отдельно: ветка `JobWorker::handle('provision_order')` присутствует, но producer не найден; это `DEAD/UNREACHABLE`, а не отсутствующая заявленная пользовательская функция (`src/Queue/JobWorker.php:69-78`; тест ожидает отсутствие provisioning jobs в `tests/run.php:1006`).

# 6. Технический долг

| ID | Долг | Влияние | Доказательство / действие |
|---|---|---|---|
| TD-01 | Один самописный последовательный runner | Нет имен тестов, isolation, coverage, fail/skip discipline; часть checks ищет строки в исходниках | `tests/run.php:56-62`, `1831-2020`, `2346`; внедрить framework/именованные suites и явный fail-on-missing-driver |
| TD-02 | Нет CI/runtime matrix | Не доказаны MySQL, supported upper PHP, browser, concurrency и fault-injection | В проекте не найдены PHPUnit/Pest, CI, coverage, PHPStan/Psalm и MySQL job; базовый план — PHP 8.2/upper + SQLite/MySQL |
| TD-03 | Security regression gaps | Happy-path runner не покрывает HTTP auth/RBAC, webhook ingress, ZIP corpus, SSRF/TLS, restore и races | Матрица `audit/17-test-gap-analysis.md`; P0 suite должен использовать только local/fake endpoints |
| TD-04 | Schema drift | Fresh install и последовательный upgrade расходятся | `DB-INT-01/CQSC-04`: migrations `0.3.4_ticket_chat.sql`, `0.3.5_node_flow.sql` и `database/schema*.sql`; добавить repair migration и schema-diff CI |
| TD-05 | Мёртвая queue-ветка `provision_order` | Усложняет модель исполнения и вводит в заблуждение | `JobWorker::handle()`; либо вернуть единственный идемпотентный producer, либо удалить/document synchronous provisioning |
| TD-06 | Разные payment contracts | Разные order services по-разному принимают `mini_app_invoice_url` | `CQSC-06`: `PaymentService`/`SubscriptionRenewalService` против `DeviceUpgradeService`/`CatalogService`; ввести общий payment initiator contract |
| TD-07 | Magic runtime version | Outgoing User-Agent не соответствует `VERSION` | `SberUsdtPricingService.php:55` содержит `0.3.18` при `VERSION=0.3.42`; единый `VersionProvider` |
| TD-08 | Неполные runtime requirements | `fileinfo` используется, но не заявлен и не проверен installer | `BroadcastService::storeMedia()`; `composer.json`, web/CLI installer preflight; добавить `ext-fileinfo` |
| TD-09 | Ошибка logging может быть незаметна | `Logger` подавляет ошибку записи, хотя служит fallback error handler | `src/Core/Logger.php:24-34`; добавить проверяемый sink/fallback и health probe |
| TD-10 | Update builder не fail-closed | Не проверяются результаты `addFile`, `addFromString`, `close` | `bin/make-update.php`; проверять каждый return и повторно валидировать готовый ZIP |
| TD-11 | Ограниченные списки/read models | Users/tickets/orders ограничены `LIMIT 500/300/500`, нет customer timeline и единого ledger | `AdminController.php:836-849`, `639-645`, `1443-1453`; pagination, filters и read models |
| TD-12 | Неподтверждённая recovery-практика | Backup создаётся, но controlled restore/MySQL drill не доказан; DB migrations updater не откатывает | `BackupService`, `UpdateService`; scheduled restore evidence и storage-safe manual recovery |

Security impact для TD-03/04/09/10/12 раскрыт в §7 и не дублируется здесь как отдельные новые уязвимости.

# 7. Security

Классификация ниже полностью перенесена из дедуплицированного `audit/22-final-security-report.md`. CVSS 4.0 не рассчитывался, поскольку deployment-specific vectors не подтверждены. High/Medium/Low — подтверждённые security findings с техническим основанием; среди них есть как классические уязвимости, так и явно названные исходным отчётом security-relevant integrity/reliability/availability defects. Потенциальные гипотезы, hardening и отсутствие информации вынесены отдельно и не повышены до уязвимостей. Каждая безопасная проверка подразумевает только disposable local copy/test DB и loopback/fake dependencies; production, реальные credentials и чужие внешние сервисы использовать нельзя.

## Critical

Подтверждённых Critical findings нет.

## High

### AUTH-01 — Pre-hijacking через неподтверждённый email Telegram-профиля

- **Severity / CWE / OWASP:** High; CWE-287; A07:2021 Identification and Authentication Failures.
- **Затронуто:** `EmailAuthService::verifyRegistration()`, `UserService::setEmail()/createLoginLink()`, `BotService`; POST `/register`, POST `/register/verify`, GET `/auth/tg/{token}`; `users`, `email_accounts`, `email_verification_codes`; registration/verification UI.
- **Условия эксплуатации:** атакующий заранее записывает email будущей жертвы в неподтверждённый Telegram-профиль; жертва позднее подтверждает тот же email.
- **Последствия:** email account связывается с Telegram identity атакующего; возможен устойчивый доступ к кабинету, подпискам, покупкам и поддержке через magic links.
- **Доказательство:** `src/Telegram/BotService.php:226-244,340-343,1272-1280`; `src/Domain/UserService.php:72-82,161-182`; `src/Domain/EmailAuthService.php:24-52,65-127`; `database/schema.sql:63-81,699-718`. Dynamic: `DV-AUTH-01` подтвердил перенос `email_accounts.user_id` в disposable SQLite.
- **Безопасная проверка:** synthetic attacker/victim records в одноразовой локальной БД; убедиться, что receipt email не становится verified identity.
- **Исправление:** разделить receipt email и verified login identity; запретить merge только по `users.email`; linking — лишь с подтверждением обеих сторон.
- **Regression test:** Telegram user с `victim@example.test` и `email_verified_at=NULL` не получает email account жертвы, а его magic link не открывает её кабинет.

### AUTHZ-001 / WEB-01 — Обход RBAC и host-разделения через encoded path

- **Severity / CWE / OWASP:** High; CWE-863; A01:2021 Broken Access Control.
- **Затронуто:** `public/index.php`, `Router::dispatch()`; admin routes, включая `/admin/users/{id}`; admin user UI.
- **Условия эксплуатации:** operator имеет одну разрешённую секцию и отправляет путь с encoded separator, например `/admin%2Fusers/1`.
- **Последствия:** handler декодирует путь иначе, чем host/RBAC guard; возможны чтение и административные действия вне разрешённой секции.
- **Доказательство:** `public/index.php:22,42-105`; `src/Core/Router.php:27-60`; `/admin/users/{id}`; `views/admin/user.php`. Dynamic `DV-AUTHZ-02`: canonical path — 403, encoded path — 200.
- **Безопасная проверка:** локальная role/path matrix для canonical, `%2F` и double-encoded форм; проверять отсутствие вызова handler и DB side effects.
- **Исправление:** единожды канонизировать path до host/RBAC/routing; отклонять encoded separators и неоднозначное encoding; сохранить method-level authorization.
- **Regression test:** все формы одного пути выбирают одну секцию и дают одинаковый 403 для роли без grant.

### AUTHZ-002 — Fail-open RBAC для оператора без `admin_permissions`

- **Severity / CWE / OWASP:** High; CWE-862; A01:2021 Broken Access Control.
- **Затронуто:** `Auth::canAdmin()`, admin section middleware, `admin_permissions`, все admin UI кроме staff.
- **Условия эксплуатации:** active operator остаётся без permission rows после legacy/import/manual DB state либо сбоя сохранения.
- **Последствия:** доступ к users, VPN, payments и system settings вместо deny-by-default.
- **Доказательство:** `src/Core/Auth.php:61-77`; `public/index.php:81-105`; `database/schema.sql:3-21`. Dynamic `DV-AUTHZ-01`: zero-row operator получил 200 на users/settings.
- **Безопасная проверка:** synthetic operator без rows в локальной БД; матрица всех секций.
- **Исправление:** owner — единственный явный bypass; отсутствие grant для operator всегда deny; staff+permissions создавать атомарно; legacy rows мигрировать.
- **Regression test:** новый/legacy operator без rows получает 403 везде; удаление последнего grant не расширяет доступ.

### DB-BL-01 / DB-BL-02 / PAY-04 / PAY-05 / PAY-01 (audit/15) — Потеря оплаченных entitlement

- **Severity / CWE / OWASP:** High; CWE-362; A04:2021 Insecure Design.
- **Затронуто:** `DeviceUpgradeService::create()/complete()`, `SubscriptionRenewalService::complete()`, `PromoCodeService::redeem()`, `SubscriptionAdminService::updateLimits()/setExpiration()`; `device_upgrade_orders`, `subscription_renewal_orders`, `subscriptions`; cabinet purchase UI/routes.
- **Условия эксплуатации:** два add-on/renewal/promo действия создаются до завершения первого и применяются одновременно либо в неблагоприятном порядке.
- **Последствия:** одна оплаченная дельта устройств, трафика или срока теряется; споры, chargeback и ручное восстановление.
- **Доказательство:** `src/Payment/DeviceUpgradeService.php:24-76,97-133`; `SubscriptionRenewalService.php:25-111,198-252`; `PromoCodeService.php:103-199`; `SubscriptionAdminService.php:46-77`; `database/schema.sql:670-697,731-811`. Dynamic `DV-PAY-04`: итог 2 вместо 3 для двух device add-ons.
- **Безопасная проверка:** только локальные независимые DB sessions/processes с детерминированным barrier и fake 3X-UI.
- **Исправление:** хранить экономическую дельту; lock order+subscription в одной транзакции; atomic increment/extend; `action_id`; ordered durable outbox для remote sync.
- **Regression test:** два add-on суммируются; два 30-day renewal дают +60 дней; повтор completion идемпотентен; SQLite/MySQL дают одинаковый итог.

### 3XUI-01 / PR-05 — Stored SSRF в 3X-UI и remote subscription URL

- **Severity / CWE / OWASP:** High; CWE-918; A10:2021 Server-Side Request Forgery.
- **Затронуто:** `AdminController::saveNode()`, `InboundSyncService::sync()`, `ThreeXUiClient::request()/fetchPublicSubscription()`, `SubscriptionService::visibleLinks()`, `HttpClient::request()`; `vpn_nodes.base_url`, `subscription_url_template`, `vpn_accesses.remote_subscription_url`; `/admin/nodes*` и subscription fetch.
- **Условия эксплуатации:** operator с VPN grant сохраняет внутренний URL либо такой URL уже присутствует в БД; приложение выполняет outbound request.
- **Последствия:** доступ к localhost/private/link-local/metadata services, внутреннее сканирование и частичное раскрытие ответов/ошибок.
- **Доказательство:** `AdminController.php:472-559`; `InboundSyncService.php:15-67`; `ThreeXUiClient.php:617-772,896-904`; `HttpClient.php:15-91`; `SubscriptionService.php:153-213,245-284,339-375`. Dynamic `DV-3XUI-01`/`DV-SUB-05` доставили loopback URL в fake transport.
- **Безопасная проверка:** injected resolver/transport на loopback; corpus IPv4/IPv6/private/redirect/rebinding без внешней сети.
- **Исправление:** единый `OutboundUrlPolicy`: HTTPS, port allowlist, запрет non-global A/AAAA, IP pinning с SNI, проверка redirects/rebinding; egress firewall.
- **Regression test:** весь private/redirect/rebinding corpus отклоняется до transport; разрешённый public host проходит hostname validation.

### 3XUI-02 — Повторное использование credentials после смены endpoint и transport downgrade

- **Severity / CWE / OWASP:** High; CWE-522/CWE-319/CWE-295; A02:2021 Cryptographic Failures.
- **Затронуто:** `AdminController::saveNode()`, `ThreeXUiClient::request()/ensureLogin()`, `HttpClient`; encrypted credential columns `vpn_nodes`; POST `/admin/nodes/{id}`; node form.
- **Условия эксплуатации:** operator меняет scheme/host/port, оставляя secret fields пустыми, либо включает HTTP/`verify_tls=false`.
- **Последствия:** старый API token/login/password отправляется новому endpoint; возможен захват 3X-UI.
- **Доказательство:** `AdminController.php:472-547`; `views/admin/nodes/form.php:25-50`; `ThreeXUiClient.php:741-813`; `HttpClient.php:41-49,65-71`; `database/schema.sql:163-179`. Dynamic `DV-3XUI-02` подтвердил сохранение старого token после смены `base_url`.
- **Безопасная проверка:** synthetic secret + fake endpoint; убедиться, что transport не вызывается после смены authority без re-entry.
- **Исправление:** привязать credentials к canonical authority; при его смене очистить secrets и disable node до owner re-entry; запретить downgrade/TLS-off в production; поддержать private CA.
- **Regression test:** смена host/scheme/port обнуляет credentials; смена display name сохраняет; HTTP/self-signed отклоняется.

### 3XUI-04 — Локальный expiry не гарантирует удалённый revoke

- **Severity / CWE / OWASP:** High; CWE-672; A01:2021 Broken Access Control.
- **Затронуто:** `SubscriptionAdminService::adjustDays()/setExpiration()/syncRemote()`, `ProvisioningService::expireDue()/disableSubscription()`, `ThreeXUiClient`; `subscriptions`, `vpn_accesses`; admin subscription routes и `/s/{token}`.
- **Условия эксплуатации:** subscription локально истекает, а один remote node timeout/отклоняет revoke.
- **Последствия:** кабинет скрывает подписку, но ранее импортированный raw key остаётся активным; обычный retry может не подобрать access с error.
- **Доказательство:** `SubscriptionAdminService.php:27-71,288-324`; `ProvisioningService.php:187-200,400-420`; `ThreeXUiClient.php:97-128`; `SubscriptionController.php:25-68,103-118`. Dynamic status: needs local stateful fake node.
- **Безопасная проверка:** stateful local fake: first revoke fails, second succeeds; никаких реальных panels.
- **Исправление:** `revocation_pending`, durable per-access jobs с lease/backoff/verification; terminal expired только после всех nodes либо раздельные local/remote states.
- **Regression test:** public access закрывается сразу, retry сохраняется; восстановленный node отключается; повтор job идемпотентен.

### TG-02 — Forum topic ID не scoped по chat ID

- **Severity / CWE / OWASP:** High; CWE-639; A01:2021 Broken Access Control.
- **Затронуто:** `BotService::handleForumMessage()`, `TicketService::findByTopic()`; Telegram webhook; `tickets.forum_topic_id`; ticket UI.
- **Условия эксплуатации:** support forum меняется, а в новом chat повторяется старый `message_thread_id`.
- **Последствия:** reply/close адресует чужой старый ticket; cross-user disclosure и нарушение истории поддержки.
- **Доказательство:** `BotService.php:80-83,488-515`; `TicketService.php:57-77,247-251`; `database/schema.sql:467-500`; `AdminController.php:2019-2068,2407-2443`. Dynamic `DV-TG-01`: два tickets с одинаковым topic ID маршрутизировались без chat scope.
- **Безопасная проверка:** два synthetic chats с одинаковым topic ID в fake Telegram flow.
- **Исправление:** хранить composite `forum_chat_id + forum_topic_id`, UNIQUE composite index; ambiguous legacy mappings quarantine.
- **Regression test:** одинаковый topic ID в двух chats адресует только точную пару; ambiguous row fail-closed.

### FUB-01 — Update package не подтверждает publisher authenticity

- **Severity / CWE / OWASP:** High; CWE-345/CWE-494; A08:2021 Software and Data Integrity Failures.
- **Затронуто:** `UpdateService::validateArchive()/installArchive()`, `bin/make-update.php`; POST `/admin/updates`; `app_updates`; update UI.
- **Условия эксплуатации:** злоумышленник подменяет канал релиза либо убеждает owner загрузить self-authored ZIP с пересчитанными hashes.
- **Последствия:** произвольная запись PHP и выполнение migration SQL с правами приложения; полный compromise code/DB.
- **Доказательство:** `UpdateService.php:81-183`; `bin/make-update.php:24-50`; `AdminController.php:1748-1768`; `database/schema.sql:647-660`. Dynamic `DV-UPDATE-01`: unsigned 0.3.43 ZIP принят validator.
- **Безопасная проверка:** synthetic signed/unsigned ZIP corpus в temp app root.
- **Исправление:** detached Ed25519 signature над canonical manifest+archive digest; pinned keys вне update paths; rotation/revocation и anti-rollback до extraction.
- **Regression test:** unsigned/wrong-key/modified/replayed package отклоняется без file/SQL/record side effects; trusted key принимается.

### INFRA-01 — Неаутентифицированный web-installer новой инсталляции

- **Severity / CWE / OWASP:** High; CWE-306; A01:2021 Broken Access Control.
- **Затронуто:** early installer branch `public/index.php`, `InstallerController`; GET/POST `/install`; install UI, `.env`, owner bootstrap.
- **Условия эксплуатации:** fresh aaPanel site опубликован до завершения установки, `APP_INSTALLED=false`.
- **Последствия:** первый Internet-клиент задаёт owner/domains/bootstrap state и захватывает новую инсталляцию.
- **Доказательство:** `public/index.php:22-33`; `InstallerController.php:27-121,163-208`. Dynamic `DV-INFRA-02`: anonymous GET `/install` вернул 200/form.
- **Безопасная проверка:** fresh disposable install; destructive production POST запрещён.
- **Исправление:** CLI-only bootstrap либо одноразовый out-of-band token/local allowlist; после setup закрыть route в web server и приложении.
- **Regression test:** `/install` без token — 403; token expiring/one-time и не логируется; после install route всегда закрыт.

### REL-01 — Неатомарный claim и длинная SQLite write-транзакция legacy import

- **Severity / CWE / OWASP:** High; CWE-362/CWE-400; A04:2021 и API4:2023.
- **Затронуто:** `LegacyImportService::import()`, `Database::transaction()`; POST `/admin/backups/imports/{id}`; `legacy_imports`, `legacy_import_users`; backups UI.
- **Условия эксплуатации:** double submit/two owner workers запускают один import; большая валидная SQLite держит `BEGIN IMMEDIATE`.
- **Последствия:** повторный import, `SQLITE_BUSY`, блокирование payments/tickets/jobs/devices и неверный terminal status.
- **Доказательство:** `LegacyImportService.php:121-127,152-155,188-412,638-697,759-863`; `Database.php:35-38,61-89`; `public/index.php:245-247`. Dynamic: требуется local two-worker стенд.
- **Безопасная проверка:** bounded synthetic legacy DB, два локальных workers, barrier после status read.
- **Исправление:** atomic conditional claim с lease/attempt; resumable batches/checkpoints; pagination; finalize только владельцем lease.
- **Regression test:** два запуска дают один claim; concurrent writer не starve; resume не дублирует balance/subscription/provisioning.

### VPN-01 — Provisioning одного доступа выполняется несколькими исполнителями

- **Severity / CWE / OWASP:** High; CWE-362; A04:2021 Insecure Design.
- **Затронуто:** `ProvisioningService::provisionOrder()/provisionTarget()`, `ThreeXUiClient`, `PaymentService::markPaid()`; `subscriptions`, `vpn_accesses`; webhooks, `provision_order`, admin retry.
- **Условия эксплуатации:** webhook retry, stale job recovery и ручной retry пересекаются при медленном remote ответе.
- **Последствия:** duplicate remote create/update, перезапись state, двойные уведомления и возможная коллизия `client_email`.
- **Доказательство:** `ProvisioningService.php:31-84,204-243,300-398,529-566`; `ThreeXUiClient.php:27-94`; `PaymentService.php:388-415`; `database/schema.sql:345-366,399-418`. Dynamic: нужен synchronized stateful fake node.
- **Безопасная проверка:** два local executors и fake 3X-UI с barrier перед finalize.
- **Исправление:** per-subscription/access `lease_token/lease_until`; finalize только lease owner; UNIQUE `(node_id, normalized client_email)`; stable remote idempotency UUID.
- **Regression test:** два executors дают один remote call/notify; stale response не меняет state; crash recovery завершает существующую сущность.

### UPD-01 / FUB-03 / FUB-04 — Updater не сериализован и неатомарен относительно БД

- **Severity / CWE / OWASP:** High; CWE-362/CWE-703/CWE-755; A04:2021 и A08:2021.
- **Затронуто:** `UpdateService::installArchive()/restoreBackup()`, maintenance gate; POST `/admin/updates`; `app_updates`, filesystem, migrations.
- **Условия эксплуатации:** два owner update пересекаются либо SQL migration частично проходит и следующая падает.
- **Последствия:** смешанные версии файлов, частичная/повторная SQL, старая codebase с новой schema и неработоспособное приложение.
- **Доказательство:** `UpdateService.php:20-77,124-212`; `public/index.php:54-58,236-247`; `database/schema.sql:647-660`. Dynamic `DV-UPDATE-03`: files восстановлены и status `rolled_back`, но probe table осталась.
- **Безопасная проверка:** temp app/DB, два local installers и fault points после каждой install phase.
- **Исправление:** OS `flock` + DB active-install claim; блок mutating admin/cron; staged release switch; verified DB snapshot/restore либо forward-only recovery; честный `manual_recovery_required`.
- **Regression test:** второй install останавливается до side effects; fault возвращает точные file/schema invariants либо сохраняет recovery lock/artifact без ложного `rolled_back`.

## Medium

### AUTH-02 — Отсутствует application-level rate limiting login

- **Severity / CWE / OWASP:** Medium; CWE-307; A07:2021.
- **Затронуто:** `EmailAuthService::login()`, `WebController`/`AdminController::login()`; POST `/login/email`, `/admin/login`; account tables и login forms.
- **Условия:** Internet-клиент получает session/CSRF и параллельно выполняет brute force/credential stuffing. **Последствия:** account takeover при слабом/reused password и истощение PHP workers на password hashing.
- **Доказательство:** `EmailAuthService.php:130-141`; `WebController.php:95-105`; `AdminController.php:93-109`; `public/index.php:109-110,154-155`; persisted limiter storage отсутствует. `DV-AUTH-02`: шесть user/admin failures без 429.
- **Безопасная проверка:** локальный burst по synthetic accounts. **Исправление:** atomic limiter по normalized identifier+IP, global bucket, backoff, `Retry-After`, admin alerts/MFA.
- **Regression test:** N+1 даёт generic 429; parallel requests не обходят bucket; политика success/other IP детерминирована.

### AUTH-04 — OTP issuance допускает mail abuse и неатомарный cooldown

- **Severity / CWE / OWASP:** Medium; CWE-799; A04:2021.
- **Затронуто:** registration/reset/email-change issuance в `EmailAuthService`; POST `/register`, `/password/forgot`, `/cabinet/profile/email/request`; `email_verification_codes`.
- **Условия:** повторная регистрация либо два workers одновременно проходят старый cooldown. **Последствия:** email flood, SMTP quota/reputation loss и инвалидирование предыдущего OTP.
- **Доказательство:** `EmailAuthService.php:24-62,231-279,366-400`; `WebController.php:115-129,175-193,360-394`; `database/schema.sql:709-718`. `DV-AUTH-04`: два registration emails.
- **Безопасная проверка:** fake SMTP/fake clock, sequential+parallel issuance. **Исправление:** atomic per-email/IP/purpose claim/cooldown; send только победителю.
- **Regression test:** в окне создаётся и отправляется не более одного OTP; прошлый code не теряется без успешной issuance.

### AUTH-05 — Смена recovery email без recent re-authentication

- **Severity / CWE / OWASP:** Medium; CWE-620; A07:2021.
- **Затронуто:** `EmailAuthService::beginEmailChange()/verifyEmailChange()`; profile email routes/UI; `email_verification_codes`, `email_accounts`.
- **Условия:** у атакующего украдена активная user session и доступ к его собственному mailbox. **Последствия:** временный hijack превращается в постоянный takeover/recovery control.
- **Доказательство:** `EmailAuthService.php:231-319`; `WebController.php:360-394`; `public/index.php:123-124`; `database/schema.sql:699-718`. `DV-AUTH-05`: email изменён без current password.
- **Безопасная проверка:** synthetic session + fake mail. **Исправление:** current password либо recent MFA/re-auth перед issuance/verify; уведомление старого email и revoke path.
- **Regression test:** valid OTP без recent-auth не меняет email; expired recent-auth требует повторного подтверждения.

### AUTH-06 / CSPR-05 — Password reset не отзывает sessions и magic links

- **Severity / CWE / OWASP:** Medium; CWE-613; A07:2021.
- **Затронуто:** `EmailAuthService::resetPassword()`, `Auth`, `UserService` login tokens; reset и `/auth/tg/{token}`; PHP sessions, `login_tokens`.
- **Условия:** cookie или magic link украден до reset. **Последствия:** reset не прекращает compromise; прежняя session/capability остаётся рабочей.
- **Доказательство:** `EmailAuthService.php:179-221`; `Auth.php:11-38,87-96`; `UserService.php:161-183`; `database/schema.sql:540-559`. `DV-AUTH-06`: old session/token сохранились.
- **Безопасная проверка:** две local sessions и unused synthetic token. **Исправление:** `auth_epoch/password_changed_at`, transactional revoke sessions и login/link tokens, revoke-all UI.
- **Regression test:** старые sessions/token после reset дают 401/redirect; новый пароль работает, старый нет.

### AUTH-07 / WEB-02 — Auth state меняется по GET и HEAD

- **Severity / CWE / OWASP:** Medium; CWE-352/CWE-650; A01:2021 и A04:2021.
- **Затронуто:** `Router::dispatch()`, `WebController::telegramLogin()`, `UserService::consumeLoginToken()`; GET/HEAD `/auth/tg/{token}`; `login_tokens`.
- **Условия:** browser/crawler/prefetch открывает bearer link; Router отправляет HEAD в GET handler. **Последствия:** login CSRF/session swapping и преждевременное consume ссылки.
- **Доказательство:** `Router.php:27-33`; `public/index.php:119`; `WebController.php:84-93`; `UserService.php:161-182`; `Auth.php:33-38`. `DV-AUTH-07/DV-WEB-01`: HEAD установил auth и `used_at`.
- **Безопасная проверка:** local HTTP request с fake token. **Исправление:** HEAD side-effect-free; GET — no-store interstitial; завершение login — POST+CSRF+confirm.
- **Regression test:** HEAD/GET не меняют session/`used_at`; POST без CSRF — 419; valid POST consumes once и regenerates ID.

### PAY-01 — Resource amplification через YooKassa webhook

- **Severity / CWE / OWASP:** Medium; CWE-400; API4:2023 и A04:2021.
- **Затронуто:** `WebhookController::yooKassa()`, `PaymentService::acceptYooKassaWebhook()`, `YooKassaGateway::getPayment()`; POST `/webhooks/yookassa`; webhook/payment tables.
- **Условия:** внешний клиент отправляет много синтаксически валидных неизвестных IDs/large bodies. **Последствия:** outbound quota/worker exhaustion и DoS webhook processing.
- **Доказательство:** `WebhookController.php:53-66`; `PaymentService.php:269-300`; `YooKassaGateway.php:86-105`; `public/index.php:144`. `DV-PAY-01`: пять IDs → пять provider GET; 2 MiB body без 413.
- **Безопасная проверка:** local fake provider с call counter. **Исправление:** edge/app rate+body limits, schema validation, bounded lookup budget и safe dedupe.
- **Regression test:** burst ограничен; provider calls ≤ budget; oversized body отклоняется 413 до JSON/network.

### PAY-02 — Нефинальное YooKassa событие поглощает финальный webhook

- **Severity / CWE / OWASP:** Medium; CWE-345/CWE-841; A04:2021.
- **Затронуто:** `PaymentService` claim/finalize; `/webhooks/yookassa`; `webhook_events.processed_at`, payable tables.
- **Условия:** pending/non-terminal event приходит перед terminal с тем же key. **Последствия:** paid/canceled transition подавляется, order остаётся pending либо доступ не выдаётся.
- **Доказательство:** `PaymentService.php:269-300,418-439`; `database/schema.sql:576-584`. `DV-PAY-02`: pending отметил `processed_at`, final replay подавлен.
- **Безопасная проверка:** fake provider state sequence. **Исправление:** раздельные received/verified/finalized states; terminal idempotency только после terminal transition; revision/status tracking.
- **Regression test:** pending→succeeded/canceled одного key выполняет terminal transition ровно один раз.

### PAY-03 — Stale unfinished webhook claim не имеет lease/recovery

- **Severity / CWE / OWASP:** Medium; CWE-703; A04:2021.
- **Затронуто:** `PaymentService` webhook claim; `webhook_events`.
- **Условия:** worker падает после INSERT claim и до finalize; provider повторяет event. **Последствия:** событие подавляется навсегда, order не завершается.
- **Доказательство:** `PaymentService.php:418-439`; `database/schema.sql:576-584`. `DV-PAY-03`: stale claim не перехвачен.
- **Безопасная проверка:** insert expired synthetic claim и повторить локальный webhook. **Исправление:** `lease_token`, `lease_until`, attempts, conditional takeover и reconciliation.
- **Regression test:** expired claim забирает один worker; active lease не крадётся; completion ровно один.

### DB-BL-03 — Повторное fulfilment заказа каталога

- **Severity / CWE / OWASP:** Medium; CWE-841; A04:2021.
- **Затронуто:** `CatalogService::complete()`, `TicketService::create()`; POST `/cabinet/catalog/{code}/{provider}`; `catalog_orders`, tickets/messages; catalog UI.
- **Условия:** crash между ticket creation и linking либо два concurrent completion. **Последствия:** несколько tickets и потенциально несколько ручных выдач по одной оплате.
- **Доказательство:** `CatalogService.php:120-164`; `TicketService.php:24-77`; `database/schema.sql:827-846`; `public/index.php:133`. Статический data-flow; нужен failpoint.
- **Безопасная проверка:** local fault injection между create/link. **Исправление:** unique fulfilment/action key и `catalog_order_id` на ticket; одна transaction либо idempotent outbox.
- **Regression test:** crash/parallel completion оставляет один root ticket/message и один `ticket_id`.

### 3XUI-03 / DOS-02 — Неограниченный размер внешнего HTTP response

- **Severity / CWE / OWASP:** Medium; CWE-400; A04:2021 и API4:2023.
- **Затронуто:** `HttpClient::request()` и потребители 3X-UI, Telegram, subscription, payments.
- **Условия:** compromised/misconfigured endpoint возвращает большой chunked/gzip body. **Последствия:** PHP OOM, worker/cron starvation и повторяющийся DoS.
- **Доказательство:** `HttpClient.php:15-91`; `ThreeXUiClient.php:238-425,677-737`; `TelegramApi.php:22-41,136-149`; `SubscriptionService.php:153-221`. `DV-3XUI-03`: 2 MiB полностью загружены в память.
- **Безопасная проверка:** fake streaming transport на limit/limit+1. **Исправление:** write callback с decompressed byte cap; per-use budgets, content-type/header/JSON bounds.
- **Regression test:** limit проходит; limit+1/chunked/gzip прерывается без state mutation и с bounded memory.

### SUB-01 — Самодекларируемый HWID позволяет обход и исчерпание device limit

- **Severity / CWE / OWASP:** Medium; CWE-290/CWE-345; A04:2021.
- **Затронуто:** `SubscriptionController::show()`, `SubscriptionService::registerDevice()`; GET `/s/{token}` с device headers; `device_registrations`.
- **Условия:** bearer holder повторяет один ID или генерирует разные client-controlled IDs. **Последствия:** limit не соответствует физическим устройствам; legit owner может лишиться слотов.
- **Доказательство:** `SubscriptionController.php:25-68`; `SubscriptionService.php:453-503`; `database/schema.sql:420-432`; `config/app.php:51-53`. `DV-SUB-01`: два произвольных `X-HWID` приняты.
- **Безопасная проверка:** local synthetic subscription/header corpus. **Исправление:** signed activation/device credential; length/format bounds; owner revoke/rename.
- **Regression test:** произвольный header не создаёт trusted slot; forged/oversized отклоняется; valid activation идемпотентна.

### SUB-02 — Subscription bearer token даёт анонимное управление устройствами

- **Severity / CWE / OWASP:** Medium; CWE-863; A01:2021.
- **Затронуто:** `SubscriptionController::view()/deleteDevice()`; `/s/{token}/view`, POST `/s/{token}/devices/{id}/delete`; `device_registrations`; subscription UI.
- **Условия:** атакующий получает subscription URL и anonymous-session CSRF. **Последствия:** удаление device row, нарушение доступа/лимита; read capability становится management capability.
- **Доказательство:** `SubscriptionController.php:71-169`; `public/index.php:148-150`; `SubscriptionService` device lookup/delete; `database/schema.sql:420-432`. `DV-SUB-03`: device удалён без user login.
- **Безопасная проверка:** disposable bearer/session. **Исправление:** raw token read-only; management только authenticated owner или отдельный scoped rotatable credential.
- **Regression test:** anonymous bearer POST — 401/403 без mutation; owner удаляет только device своей subscription.

### SUB-03 — Subscription credentials хранятся plaintext в DB и cache

- **Severity / CWE / OWASP:** Medium; CWE-312; A02:2021.
- **Затронуто:** `SubscriptionService`; `subscriptions.subscription_token`, `vpn_accesses.raw_links/remote_subscription_url`, `storage/cache/subscription-*.txt`; `/s/{token}`.
- **Условия:** read access к DB/cache/full backup. **Последствия:** массовая кража VPN credentials и обход account authentication.
- **Доказательство:** `SubscriptionService.php:153-233,245-286`; `database/schema.sql:345-372,399-418`; динамическая сводка внутри `audit/22-final-security-report.md` сообщает о synthetic raw markers в DB/cache.
- **Безопасная проверка:** scan disposable DB/cache/backup на markers. **Исправление:** keyed-hash token lookup, encrypt raw links, encrypted/no plaintext cache, rotation/cleanup и backup minimization.
- **Regression test:** marker отсутствует в DB/cache/full backup; lookup/rotation/revoke работают.

### TG-01 — Support forum не проверяет роль отправителя

- **Severity / CWE / OWASP:** Medium; CWE-862; A01:2021.
- **Затронуто:** `BotService::handleForumMessage()`, `TicketService::addOperatorMessage()/close()`; Telegram webhook; tickets/messages.
- **Условия:** обычный forum member пишет reply, `/tpl` или `/close` в ticket topic. **Последствия:** фишинг от имени support, отправка контента и закрытие ticket.
- **Доказательство:** `BotService.php:80-83,488-515`; `TicketService.php:125-177,200-238`; `database/schema.sql:3-21,467-525`. `DV-TG-01`: arbitrary actor создал operator message с `admin_id=NULL`.
- **Безопасная проверка:** fake Telegram actors/member roles. **Исправление:** mapping admin↔Telegram ID, active+support grant, role as secondary control, fail-closed.
- **Regression test:** member/disabled/no-support actor не действует; разрешённый actor получает attribution и audit.

### TG-04 — Нет общего throttling Telegram-действий

- **Severity / CWE / OWASP:** Medium; CWE-770; A04:2021.
- **Затронуто:** private/callback/ticket/login/payment flows `BotService`; Telegram webhook; user/ticket/order tables и Bot API calls.
- **Условия:** Telegram user быстро повторяет actions. **Последствия:** flood tickets/links/payment attempts, расход provider quota и нагрузка.
- **Доказательство:** `BotService.php:126-486`; `BotAccessGate.php:20-23,94-134`; общего limiter storage нет. Replay premise подтверждён `DV-TG-01`.
- **Безопасная проверка:** fake clock+parallel synthetic updates. **Исправление:** atomic DB/Redis quotas per Telegram ID/action, open-ticket cap и edge limiter.
- **Regression test:** N+1 не создаёт DB/API side effect; buckets разделены и race-safe.

### FUB-02 — Decompression/resource exhaustion через update ZIP

- **Severity / CWE / OWASP:** Medium; CWE-409/CWE-400; A04:2021.
- **Затронуто:** `UpdateService::installUpload()/validateArchive()/installArchive()`; POST `/admin/updates`; `storage/updates`.
- **Условия:** privileged upload или compromised release содержит маленький highly-compressed ZIP без entry/ratio limits. **Последствия:** OOM, CPU/disk exhaustion, timeout и outage.
- **Доказательство:** `UpdateService.php:20-43,81-121,150-170`; `config/app.php:82-84`. `DV-UPDATE-02`: ZIP 2432 bytes с 2 MiB entry принят.
- **Безопасная проверка:** local ZIP corpus в temp root. **Исправление:** metadata preflight по count, manifest/per-entry/total size, ratio, duplicates/methods; streaming copy/hash; cleanup/quota.
- **Regression test:** limit+1 отклоняется до extraction/install; нет orphan files/DB rows.

### FUB-05 — Незашифрованный settings backup раскрывает bearer promo codes

- **Severity / CWE / OWASP:** Medium; CWE-200/CWE-312; A02:2021.
- **Затронуто:** `BackupService::createSettings()/SAFE_TABLES`, `PromoCodeService::redeem()`, backup send; `promo_codes`, `backup_records`; backup UI/Telegram.
- **Условия:** settings ZIP ошибочно считается несекретным и читается получателем/из storage. **Последствия:** active promo codes можно redeem для бесплатной выдачи/продления.
- **Доказательство:** `BackupService.php:24-40,98-137,401-409`; `AdminController.php:1860-1903`; `views/admin/backups.php:51-59`; `PromoCodeService.php:78-190`. `DV-BACKUP-01` нашёл marker в ZIP с `contains_secrets=false`.
- **Безопасная проверка:** synthetic promo marker в disposable export. **Исправление:** исключить/hash codes; если нужны для restore — encrypt и честно помечать secret-bearing; rotate раскрытые codes.
- **Regression test:** active/expired/used markers отсутствуют; manifest/UI точно отражают sensitivity.

### FUB-07 — Resource exhaustion через валидную legacy SQLite

- **Severity / CWE / OWASP:** Medium; CWE-400; A04:2021.
- **Затронуто:** `LegacyImportService` analyze/import; owner import routes; legacy SQLite, `legacy_imports`, `legacy_import_users`.
- **Условия:** privileged upload большой, но валидной DB с множеством rows/large cells. **Последствия:** OOM, CPU/write-lock, timeout и storage growth.
- **Доказательство:** `LegacyImportService.php:20-22,80-112,152-155,310-375,638-650,759-863`; full scans/`fetchAll` без полного logical budget.
- **Безопасная проверка:** bounded adversarial local SQLite corpus. **Исправление:** row/cell/total-byte/time limits, paginated fetch, isolated worker/progress и smaller batches.
- **Regression test:** каждый limit+1 отклоняется до target mutation; staged artifact имеет честный cleanup status.

### FUB-08 — Update builder следует symlink вне source tree

- **Severity / CWE / OWASP:** Medium; CWE-59; A01:2021.
- **Затронуто:** `bin/make-update.php`; release staging/output ZIP.
- **Условия:** compromised build workspace содержит допустимо названный symlink наружу. **Последствия:** local secret/чужой файл попадает в update package.
- **Доказательство:** `bin/make-update.php:23-49`; `DV-UPDATE-04` включил outside marker в ZIP.
- **Безопасная проверка:** temp tree с internal/external/broken symlinks. **Исправление:** reject symlinks, canonical containment, same-byte read/hash/add без TOCTOU, проверка ZIP close/manifest.
- **Regression test:** symlinks/path swap отклоняются; marker вне root отсутствует.

### FUB-10 — Неограниченное накопление news media

- **Severity / CWE / OWASP:** Medium; CWE-400; A04:2021.
- **Затронуто:** `BroadcastService::storeMedia()/createAndQueue()`, full backup; POST `/admin/broadcasts`, GET `/news/media/{filename}`; `storage/news`, `broadcasts`.
- **Условия:** compromised/abusive content-admin многократно загружает файлы в допустимых per-file limits. **Последствия:** заполнение диска и раздувание backup до outage.
- **Доказательство:** `BroadcastService.php:74-113,364-405`; `BackupService.php:294-304`; `public/index.php:121,216-217`; `database/schema.sql:601-628`; global quota/retention нет.
- **Безопасная проверка:** local small quota + concurrent fake uploads. **Исправление:** global/per-admin bytes/count quota, free-space reserve, reference-counted retention/delete и backup preflight.
- **Regression test:** quota boundaries race-safe; failed upload без orphan; удаляется только unreferenced media.

### INFRA-02 / CSPR-07 — Cron bearer capability раскрывается в URL и staff UI

- **Severity / CWE / OWASP:** Medium; CWE-598/CWE-200; A02:2021 и A01:2021.
- **Затронуто:** `CronController::run()`, `AdminController::settings()`, `views/admin/settings.php`; GET `/internal/cron/{secret}`.
- **Условия:** system/fail-open operator видит URL либо request target попадает в logs/history. **Последствия:** сторонний запуск tenant-wide cron, jobs/reminders/expiry/sync/backups и resource amplification.
- **Доказательство:** `public/index.php:145,248-252`; `CronController.php:24-55`; `AdminController.php:1986-2000`; `views/admin/settings.php:96-99`; `Auth.php:61-77`. Audit/18 подтвердил disclosure synthetic URL.
- **Безопасная проверка:** DOM/HTML scan synthetic operator; не запускать provider tasks. **Исправление:** CLI cron; иначе owner-only masked rotation, header/POST credential, network allowlist/mTLS, rate limit/redaction; rotate old secret.
- **Regression test:** non-owner output не содержит secret; old credential не работает; invalid request не запускает tasks.

### INFRA-03 / CSPR-01 — CLI installer сохраняет `.env` с небезопасными правами

- **Severity / CWE / OWASP:** Medium; CWE-732; A05:2021.
- **Затронуто:** `bin/install.php`, `.env`; APP_KEY/DB/provider/cron secrets.
- **Условия:** CLI install при permissive umask либо existing/symlink `.env`. **Последствия:** secrets readable другими local users/processes; с DB dump раскрываются encrypted settings.
- **Доказательство:** `bin/install.php:9-30,144-152`; `.env.example:13-40`; contrast `InstallerController.php:106-111`. `DV-CLI-01`: mode остался 0644.
- **Безопасная проверка:** temp install под umask 022. **Исправление:** lstat regular/non-symlink, owner check, atomic exclusive 0600 replace и verify mode.
- **Regression test:** final `.env` 0600/approved 0640; symlink/existing unsafe file исправляется или install aborts без secret stdout.

### CSPR-02 — Full backup создаёт plaintext intermediates в persistent каталоге

- **Severity / CWE / OWASP:** Medium; CWE-459/CWE-312; A02:2021.
- **Затронуто:** `BackupService::createFull()/createInnerArchive()/export`; `storage/backups/system`; DB, `.env`, `backup_records`.
- **Условия:** local watcher читает каталог либо process падает до `finally`. **Последствия:** раскрытие DB, APP_KEY, PII, tickets и provider credentials.
- **Доказательство:** `BackupService.php:49-95,263-317,319-391,464-491`; `DV-BACKUP-02` увидел `.sqlite`, `.inner.zip`, `.payload` в persistent directory.
- **Безопасная проверка:** local watcher/temp data. **Исправление:** per-run 0700 temp dir вне backup root, 0600 exclusive files, streaming encryption, startup crash cleanup.
- **Regression test:** watcher backup root не видит plaintext; fault/crash не оставляет artifacts после recovery.

### CSPR-03 — Decrypt CLI небезопасно создаёт plaintext output

- **Severity / CWE / OWASP:** Medium; CWE-732/CWE-377; A02:2021.
- **Затронуто:** `bin/decrypt-backup.php`; decrypted ZIP output.
- **Условия:** permissive umask либо pre-existing symlink output path. **Последствия:** backup plaintext становится world-readable или перезаписывает target.
- **Доказательство:** `bin/decrypt-backup.php:14-45`; `BackupService.php:264-306`; `DV-BACKUP-03`: mode 0644 и symlink overwrite.
- **Безопасная проверка:** temp output/symlink. **Исправление:** refuse existing/symlink; exclusive no-follow 0600 create, checked writes/flush, cleanup own partial.
- **Regression test:** output 0600; symlink/existing path без mutation; partial удалён; stdout без plaintext.

### BCAST-01 — Broadcast delivery не имеет atomic claim

- **Severity / CWE / OWASP:** Medium; CWE-362; A04:2021.
- **Затронуто:** `BroadcastService::processBatch()`, `JobWorker`; `broadcasts`, `broadcast_deliveries`, `jobs`; broadcast UI.
- **Условия:** два workers обрабатывают один broadcast. **Последствия:** duplicate Telegram messages и неверная статистика.
- **Доказательство:** `BroadcastService.php:117-198,320-361`; `JobWorker.php:25-98`; `database/schema.sql:601-645`; UNIQUE rows не защищает внешний send side effect.
- **Безопасная проверка:** two-worker barrier + fake Telegram. **Исправление:** atomic `processing` claim с lease token/TTL; finalize только lease owner; документировать at-least-once window.
- **Regression test:** workers получают непересекающиеся deliveries; sent не выбирается; stale lease возвращается после TTL.

### TICKET-01 — Ticket state меняется по устаревшему snapshot

- **Severity / CWE / OWASP:** Medium; CWE-362; A04:2021.
- **Затронуто:** `TicketService` reply/close; user/admin support POST routes; `tickets`, `ticket_messages`.
- **Условия:** user reply пересекается с admin close либо два operators закрывают ticket. **Последствия:** reopened/wrong state, duplicate close messages/notifications, неверный audit order.
- **Доказательство:** `TicketService.php:80-122,125-237`; `WebController.php:615-660`; `AdminController.php:649-715`; `database/schema.sql:467-500`.
- **Безопасная проверка:** local barrier после status read. **Исправление:** explicit state machine, row version/conditional update in one transaction, 409 conflict, transactional outbox.
- **Regression test:** close+reply имеет один документированный исход; double close даёт одну message/notification; stale version не меняет state.

### DOS-01 — Неограниченная история tickets

- **Severity / CWE / OWASP:** Medium; CWE-400; API4:2023.
- **Затронуто:** `TicketService::messages()`, user/admin ticket APIs, `Web::json()`; `ticket_messages`; support/admin UI.
- **Условия:** authenticated user накапливает много messages, затем открывает history/polling. **Последствия:** DB/storage growth, memory/response amplification и worker exhaustion.
- **Доказательство:** `TicketService.php:24-33,80-104,254-265`; `WebController.php:590-675`; `AdminController.php:636-706`; `Web.php:93-98`. `DV-DOS-01`: все 2003 rows возвращены одним array.
- **Безопасная проверка:** local synthetic large history. **Исправление:** quotas/rate limit, cursor pagination hard cap, retention/archive и response budget.
- **Regression test:** 2000 rows дают page limit; quota+1 — 429/422; memory/latency bounded.

### CRON-01 — Последовательный cron не имеет wall-clock budget

- **Severity / CWE / OWASP:** Medium; CWE-400; API4:2023.
- **Затронуто:** `bin/cron.php`, `CronController::run()`, jobs/reminders/activity/expiry/reset/backups; `cron.lock`.
- **Условия:** backlog или slow Telegram/3X-UI task удерживает run дольше interval. **Последствия:** starvation поздних задач; следующий run получает busy.
- **Доказательство:** `bin/cron.php:22-47`; `CronController.php:24-55`; `JobWorker.php:25-51`; `SubscriptionReminderService.php:37-40,117-183`; `ConnectionActivityService.php:25-99`.
- **Безопасная проверка:** local slow fakes+fake clock. **Исправление:** per-task queues/locks, global deadline, pagination, circuit breakers, independent errors и lag metrics.
- **Regression test:** slow provider не лишает поздние tasks fair slot; exception изолирован; run укладывается в deadline.

### ADMIN-01 — Конкурентные admin changes теряются и применяются remote не по порядку

- **Severity / CWE / OWASP:** Medium; CWE-362; A04:2021.
- **Затронуто:** `SubscriptionAdminService` days/expiry/limits/rotate/delete; admin routes; `subscriptions`, `vpn_accesses`, 3X-UI.
- **Условия:** два admins либо admin+paid renewal одновременно меняют subscription; remote responses приходят reverse-order. **Последствия:** lost update, DB/3X-UI divergence и неверные limits/expiry.
- **Доказательство:** `SubscriptionAdminService.php:27-71,80-109,112-208,288-325`; `public/index.php:205-212`; `database/schema.sql:345-366,399-418`.
- **Безопасная проверка:** parallel local forms + stateful fake node. **Исправление:** optimistic version/ETag, atomic increments, ordered outbox с monotonic desired version, lease/state machine для destructive actions.
- **Regression test:** increments суммируются; stale form — 409; reverse responses сохраняют latest desired version.

### BACKUP-01 — Коллизия имён backups в одну секунду

- **Severity / CWE / OWASP:** Medium; CWE-362; A04:2021.
- **Затронуто:** `BackupService::createFull()/createSettings()/runScheduled()`; owner backup routes/UI; `backup_records`, `storage/backups/system`.
- **Условия:** два owner requests либо manual+scheduled backup стартуют в одну секунду. **Последствия:** overwrite/corrupt archive, несколько records на один path, отправка неверного snapshot.
- **Доказательство:** `BackupService.php:49-61,98-109,171-239`; `AdminController.php:1841-1903`; `database/schema.sql:848-864`. `DV-BACKUP-01`: две records на один path.
- **Безопасная проверка:** concurrent local backups с synthetic data. **Исправление:** UUID/record/random suffix, per-run staging, atomic exclusive rename, scheduler claim, hash/size verification.
- **Regression test:** N same-second backups имеют N разных валидных paths/hashes и корректные records.

## Low

### AUTH-03 — Email/user enumeration через различающиеся ответы

- **Severity / CWE / OWASP:** Low; CWE-204; A07:2021.
- **Затронуто:** registration/reset в `EmailAuthService`/`WebController`; POST `/register`, `/password/forgot`; account/OTP tables и forms.
- **Условия:** anonymous client сравнивает response/flash для известных и неизвестных emails. **Последствия:** user list/recovery-channel hints для phishing/credential stuffing.
- **Доказательство:** `EmailAuthService.php:37-41,143-162,366-380`; `WebController.php:115-129,175-193`; registration/forgot views. `DV-AUTH-03`: observable results различались; timing oracle не воспроизведён.
- **Безопасная проверка:** local known/unknown synthetic emails. **Исправление:** одинаковые status/body/redirect/work; cooldown до existence check; rate limit.
- **Regression test:** observed snapshots known/unknown/repeated совпадают в ограниченном timing threshold.

### TG-03 — Telegram updates не имеют replay/idempotency protection

- **Severity / CWE / OWASP:** Low; CWE-294; A04:2021.
- **Затронуто:** `WebhookController::telegram()`, `BotService::handle()`; `update_id`, `callback_query.id`; ticket/order effects.
- **Условия:** Telegram retry/internal replay/duplicate delivery. **Последствия:** повторные messages/actions и amplification.
- **Доказательство:** `WebhookController.php:22-38`; `BotService.php:56-83`; Telegram inbox uniqueness отсутствует. `DV-TG-01`: один update создал две operator messages.
- **Безопасная проверка:** local replay/parallel duplicate. **Исправление:** durable inbox UNIQUE(`update_id`), transactional claim/finalize, TTL; callback ID как action key.
- **Regression test:** duplicate меняет ticket/order один раз; failed processing безопасно retry-able.

### TG-05 — Telegram forum actions не имеют application audit actor

- **Severity / CWE / OWASP:** Low; CWE-778; A09:2021.
- **Затронуто:** `BotService::handleForumMessage()`, `TicketService` operator paths; `ticket_messages.admin_id`, `audit_log`.
- **Условия:** reply/template/close выполняется из forum. **Последствия:** нельзя установить сотрудника и восстановить incident timeline.
- **Доказательство:** `BotService.php:488-515`; `TicketService.php:125-177,200-238`; `database/schema.sql:485-500,586-599`. `DV-TG-01`: `admin_id=NULL`, audit rows=0.
- **Безопасная проверка:** fake authorized/unauthorized actors. **Исправление:** после TG-01 сохранять `admin_id` и минимальный actor snapshot; audit allow/deny без body/secrets.
- **Regression test:** каждое разрешённое действие имеет active `admin_id` и audit row, без payload/media/secrets.

### FUB-06 — Ошибка cleanup скрывает оставшийся backup/import file

- **Severity / CWE / OWASP:** Low; CWE-459; A04:2021.
- **Затронуто:** `BackupService::cleanupRetention()`, `LegacyImportService` cleanup; records и storage.
- **Условия:** permission/read-only/I/O error мешает `unlink`. **Последствия:** sensitive orphan остаётся без штатного retry/retention.
- **Доказательство:** `BackupService.php:222-240`; `LegacyImportService.php:406-407,738-751,919-926`; динамическая сводка внутри `audit/22-final-security-report.md`: leftover остался, причина не сохранена.
- **Безопасная проверка:** temp permission failure. **Исправление:** не очищать path до доказанного удаления; `cleanup_failed`, attempts/error, retry queue и orphan inventory.
- **Regression test:** success/already-absent/failure различаются; retry после восстановления permission удаляет тот же file.

### FUB-09 / CSPR-04 — Backup password отображается в TTY

- **Severity / CWE / OWASP:** Low; CWE-522; A02:2021.
- **Затронуто:** interactive prompt `bin/decrypt-backup.php`.
- **Условия:** screen sharing, shoulder surfing или terminal recording. **Последствия:** раскрытие reusable backup password.
- **Доказательство:** `bin/decrypt-backup.php:16-23`; `DV-BACKUP-03`: synthetic password попал в PTY output.
- **Безопасная проверка:** disposable PTY. **Исправление:** secure prompt с `stty -echo` и guaranteed restore; automation через protected FD, не argv/env.
- **Regression test:** transcript не содержит password; echo возвращается после success/failure/interrupt.

### INFRA-04 — `TRUST_PROXY` доверяет forwarding headers любого клиента

- **Severity / CWE / OWASP:** Low; CWE-345; A05:2021.
- **Затронуто:** `Web::ip()` и HTTPS/Secure-cookie detection; `X-Forwarded-For/Proto`.
- **Условия:** `TRUST_PROXY=true` и direct/untrusted-hop reachability. **Последствия:** spoofed audit/limiter IP и ошибочное scheme/cookie decision.
- **Доказательство:** `Web.php:15-24,101-110`; `DV-INFRA-01`: attacker-controlled IP возвращён приложением.
- **Безопасная проверка:** local trusted/untrusted proxy matrix. **Исправление:** trusted proxy CIDR allowlist/chain parser; ignore headers от иных `REMOTE_ADDR`; закрыть direct reachability.
- **Regression test:** untrusted XFF/XFP игнорируется; trusted chain выбирает документированный hop.

### CSPR-06 — OTP сохраняется plaintext в session `_old_input`

- **Severity / CWE / OWASP:** Low; CWE-312; A02:2021.
- **Затронуто:** `Web::flash()`/old-input filter, `View::render()`, auth controllers; PHP session.
- **Условия:** OTP verification падает, session backend читается до следующего render. **Последствия:** действующий code сохраняется plaintext.
- **Доказательство:** `Web.php:47-74,117-132`; `View.php:11-24`; `WebController.php:144-163`; `DV-AUTH-06`: `code` и nested `verification_code` остались.
- **Безопасная проверка:** synthetic failed form/session dump. **Исправление:** per-form allowlist либо recursive denylist `code/otp/pin/passcode/verification`.
- **Regression test:** top-level/nested secrets отсутствуют, safe email/channel сохраняются.

### PRIV-01 — Raw HWID хранится и показывается без необходимости

- **Severity / CWE / OWASP:** Low; CWE-312; A02:2021.
- **Затронуто:** `SubscriptionService::registerDevice()`, `device_registrations.label`, `views/admin/user.php`, full backup.
- **Условия:** DB/backup reader или admin открывает user view. **Последствия:** лишняя корреляция hardware/client identifier и раскрытие arbitrary header.
- **Доказательство:** `SubscriptionService.php:453-504`; `database/schema.sql:420-432`; `views/admin/user.php:125-140`; динамическая сводка внутри `audit/22-final-security-report.md`: synthetic raw HWID сохранён.
- **Безопасная проверка:** marker scan local DB/HTML/backup. **Исправление:** keyed HMAC fingerprint, masked local label, migration pseudonymize/delete raw IDs, least-privilege display.
- **Regression test:** raw marker отсутствует в DB/log/HTML/new backups; uniqueness/device limit работают.

### DOS-03 — Публичный Crypto Pay webhook линейно наращивает неротируемый log

- **Severity / CWE / OWASP:** Low; CWE-400; API4:2023.
- **Затронуто:** `WebhookController::cryptoPay()`, `Logger::write()`, `storage/logs/app.log`; POST `/webhooks/cryptopay`.
- **Условия:** внешний client многократно отправляет invalid signatures. **Последствия:** disk fill, влияющий на SQLite WAL, backup/update и всё приложение.
- **Доказательство:** `WebhookController.php:41-50`; `Logger.php:24-34`; `bootstrap.php:33-55`; `public/index.php:143`; короткий run подтвердил append path.
- **Безопасная проверка:** local burst под малым log budget. **Исправление:** edge rate/body limits, aggregation/sampling, logrotate/remote sink/disk alert, без raw body/secrets.
- **Regression test:** burst получает 429; identical errors не дают line-per-request; retention держит объём в budget.

## Потенциальные риски, hardening и отсутствие информации

Эти пункты **не являются дополнительными подтверждёнными уязвимостями**:

- потенциальные гипотезы требуют local production-equivalent proxy/browser, MySQL/multi-worker, fake-provider или fault-injection стенда: login timing, CR/LF/provider redirects, partial provisioning, remote `limitIp/limitHwid`, multi-host cron, payment crash windows, key rotation/AAD и topology-dependent aaPanel risks;
- hardening: MFA/WebAuthn и recent re-auth, operation-level RBAC, explicit `Cache-Control: no-store`/`Referrer-Policy`, разделение read/management capabilities, central outbound URL/TLS/size policies, outbox/leases/reconciliation, keyring/rotation/domain separation, retention/redaction, signed release provenance/SBOM и remote immutable logging;
- подтверждённые quality/integrity defects без отдельной vulnerability severity: schema drift (`DB-INT-01/CQSC-04`), недолговечное referral retry (`DB-INT-03`), SQLite/MySQL money/default differences (`DB-INT-04`), missing `ext-fileinfo` (`CQSC-01`), silent logger failure (`CQSC-03`), PHP upper-version deprecations (`CQSC-05`), inconsistent payment URL contract (`CQSC-06`), stale User-Agent version (`CQSC-07`), unchecked update-builder calls (`CQSC-08`).

Не подтверждены production aaPanel/Nginx/PHP-FPM/TLS/docroot/file permissions, session backend/GC, MySQL version/isolation/grants/migration history, реальный 3X-UI contract/TLS/enforcement, current webhook/forum ownership, log redaction/retention, controlled full restore, Composer CVE audit, PHP 8.5 и production capacity. Ни один локальный finding не доказывает текущее production-состояние без отдельной разрешённой проверки.

# 8. Что сделано хорошо

1. Пароли используют `password_hash(PASSWORD_DEFAULT)`/`password_verify`; plaintext password storage не найден (`EmailAuthService`, admin auth paths).
2. Успешный user/admin login регенерирует session ID; cookies имеют HttpOnly, SameSite=Lax и host-only, Secure зависит от HTTPS determination (`Auth.php:33-38,80-85`; `Web.php:15-24`).
3. Mutating web POST-контур использует CSRF; update/backup/import routes owner-only; provider webhooks отделены и имеют собственную authentication.
4. OTP имеет HMAC, 15-minute TTL, 5 attempts, row locking и delete-on-success; Telegram login/link tokens создаются CSPRNG, хранятся hash, имеют TTL/`used_at` (`EmailAuthService`; `UserService.php:85-182`).
5. Telegram webhook требует непустой secret header и `hash_equals`; user ticket/subscription/device mutations ограничены owner predicates.
6. Crypto Pay проверяет raw-body HMAC; ЮKassa re-fetch сверяет metadata, amount, currency и terminal status; `UNIQUE(provider,event_key)` и transactional transitions снижают обычный replay (`PaymentService.php:232-300,316-439`).
7. Scoped business queries используют PDO placeholders; подтверждённой SQL injection не найдено. Uniqueness защищает one order→one subscription, promo per user и referral commission/ledger.
8. HTML/Telegram sinks в проверенных местах экранируются; ticket JS использует `textContent`; SVG не разрешён upload allowlist; MIME определяется server-side; first-party JS без `eval/new Function/document.write`.
9. 3X-UI credentials/settings используют AES-256-GCM с random IV/tag; `random_bytes`, `random_int`, `hash_equals` применяются для capabilities/secrets.
10. Updater уже блокирует absolute/traversal и записи в `.env`, `.git`, `storage`, uploads, `vendor`; есть owner+CSRF, per-file hashes, temp rename и file rollback, хотя authenticity/atomicity требуют исправления.
11. Full backup outer payload использует PBKDF2-HMAC-SHA256 и AES-256-GCM; password не помещается в archive; download/send/import owner-only.
12. SQLite включает WAL, foreign keys и busy timeout; обычный `JobWorker` claim транзакционный; cron имеет single-host `flock`; критические tables содержат ряд dedupe/unique constraints.
13. Disposable PHP 8.2.31/SQLite baseline прошёл lint 114 PHP files и штатные `193 tests` без внешних запросов.

# 9. Сравнение с конкурентами

Срез конкурентов в разрешённом отчёте: Remnawave 3.3.2, Marzban 0.8.4, Hiddify Manager 12.3.3, 3X-UI 3.7.0, V2Board 1.7.4 на 2026-08-26. `UNKNOWN` у конкурента не трактуется как отсутствие.

| Feature | VPN Cabinet | Лучший аналог | Gap |
|---|---|---|---|
| Users / traffic / automation | YES | Несколько систем — YES | Существенного feature gap нет |
| Roles | YES, но section-level и с `AUTHZ-002` | Hiddify — YES | Deny-by-default и более точные operation grants |
| Audit log | YES/PARTIAL: записи есть, UI/coverage нет | Точный лидер не подтверждён | Read-only UI, filters/export и coverage map |
| Management API | PARTIAL | Remnawave/Marzban/Hiddify/3X-UI — YES | Нет versioned API и scoped/expiring key lifecycle |
| Client formats | PARTIAL: Base64 links + HTML/deeplinks | Remnawave/Marzban/3X-UI/V2Board — YES | Нет Mihomo/Clash/Sing-box/Xray JSON generators/templates |
| Subscription templates | PARTIAL | Remnawave/Marzban/3X-UI/V2Board — YES | Нет versioned format template editor |
| Response rules | NO | Remnawave — YES | Нет declarative header/UA/OS→format/template/status/header rules |
| HWID/device management | YES, но модель ограничена | Remnawave/3X-UI — YES | Stable header не proof, raw keys вне local registry |
| Routing | NO | Remnawave/Marzban/Hiddify/3X-UI/V2Board — YES | Нет traffic routing/health-based steering |
| Plans/payments/coupons/trial/renewal/referrals | YES | V2Board — YES; у Remnawave/Marzban commercial add-ons | VPN Cabinet силён интегрированным commercial layer |
| Universal balance | PARTIAL: только referral balance | V2Board — YES | Общего wallet нет; backlog рекомендует не делать без экономики/ledger |
| Recurring payments | NO | Remnawave Minishop — PARTIAL для ecosystem | Нет mandate/saved method/off-session charge/dunning |
| Tickets | YES | V2Board — YES | Нет assignment/SLA/search/pagination/CSAT/attachments lifecycle |
| Broadcasts | YES | Remnawave Minishop/V2Board — PARTIAL | Сильная база, но сегменты/conversion/safe draft flow ограничены |
| CRM/segmentation | PARTIAL | У сравниваемых систем также не выше PARTIAL | Нужны customer timeline, events и dynamic segments, не full CRM |
| Health/monitoring | PARTIAL | Remnawave/Marzban/Hiddify/3X-UI — YES | Нет честной readiness, cron heartbeat, alerts и incident layer |
| Prometheus | NO | Remnawave — YES | Нужен bounded exporter/external stack, не встроенный TSDB |
| Node analytics/costs | PARTIAL/NO | Remnawave — YES; 3X-UI силён в node analytics | Нет capacity/cost/region/weight/margin model |
| Failover/load balancing | PARTIAL: несколько links | 3X-UI — YES | Нет health-based placement/drain/failover |
| 2FA | NO | 3X-UI — YES | Admin TOTP/WebAuthn/recovery/step-up отсутствуют |
| Session management | PARTIAL | 3X-UI/V2Board — YES | Нет inventory, TTL и revoke current/others/all |

Итог позиционирования: VPN Cabinet сильнее как единый коммерческий кабинет «продажа + Telegram + support + billing + 3X-UI», но уступает инфраструктурным панелям в observability/routing/API и лидерам subscription layer в formats/templates/response rules.

# 10. Какие функции добавить

## Must have

- Достоверная revenue model по всем пяти payable kinds и единый финансовый register/export (`FB-001`, `FB-004`).
- Liveness/readiness, cron heartbeat, queue age, service health и alerts (`FB-002`, `FB-006`).
- RBAC deny-by-default и security remediation из §7 до расширения staff-функций (`FB-003`).
- Refund/chargeback/reconciliation state machine после утверждения финансовых правил (`FB-005`).
- Release/restore reliability: signed updates, preflight, post-deploy smoke, controlled restore evidence (`FB-017`).
- CI/runtime matrix и P0 security regression suite из `audit/17-test-gap-analysis.md`.

## Quick wins

- Исправить dashboard revenue/health/unused analytics и operation count (`FB-001`, `FB-002`, `FB-038`).
- Добавить Jobs link/badge и read-only audit-log UI (`FB-037`, `FB-024`).
- Payment/provisioning status polling с bounded states (`FB-039`).
- Support filters/pagination/priority v1 и inline customer context (`FB-009`).
- Broadcast draft→test→preview→confirm→schedule (`FB-027`).
- Pagination users/tickets/orders и URL filters (`FB-026`).

## Competitive advantage

- Guided onboarding до подтверждённого first connection и paid-but-not-connected follow-up (`FB-008`, `FB-022`).
- Multi-format subscription templates и declarative response rules (`FB-012`, `FB-013`).
- Self-service diagnostics/retry с rate limits и audit (`FB-021`).
- Partner portal, web payout request и statements поверх существующего referral ledger (`FB-030`, `FB-040`).
- Support lifecycle с assignment/SLA/context, затем attachments/reopen/categories/CSAT (`FB-009`, `FB-035`).
- Campaign events/conversion и dynamic lifecycle segments после event taxonomy (`FB-007`, `FB-010`).

## Long-term

- Recurring billing/auto-renewal/dunning после unified ledger/reconciliation (`FB-011`).
- Capacity/region/weight/cost, drain, controlled migration и failover (`FB-016`, затем `FB-033`, `FB-034`).
- Management API со scoped/expiring keys и signed outbound webhooks (`FB-019`).
- MRR/ARR/churn/LTV/unit economics после finance+event+capacity layers (`FB-023`).
- Session inventory/TTL/revoke-all, admin 2FA и selected high-impact approvals (`FB-014`, `FB-015`, `FB-025`).
- Versioned tariffs/draft/impact preview и self-service plan lifecycle (`FB-031`, `FB-020`).

Не рекомендуется сейчас: собственный VPN core вместо 3X-UI, универсальный wallet без доказанной экономики, full CRM deals pipeline, обещание абсолютного anti-copy через local HWID, встроенный TSDB/Prometheus stack и безусловные автоматические partner payouts.

# 11. Roadmap

Ниже используется единый каталог `T01–T20`. Каждый item описан один раз; §12 задаёт окончательный порядок исполнения без повторения содержания.

## 0–2 недели

### T01 — Канонизация путей и RBAC deny-by-default

- **Описание:** исправить `AUTHZ-001/WEB-01` и `AUTHZ-002`; мигрировать legacy operators, ввести route/role matrix.
- **Зачем:** закрыть прямой административный bypass и восстановить модель минимальных прав.
- **Приоритет:** P0 security. **Сложность:** M.
- **Зависимость:** inventory active operators/permissions; owner bypass policy.
- **Security implications:** изменение auth boundary; нужны canonical/encoded/double-encoded tests и zero-side-effect assertions.

### T02 — Закрыть bootstrap и cron capabilities

- **Описание:** CLI/out-of-band installer bootstrap; закрыть `/install`; перевести cron на CLI, скрыть/ротировать URL secret.
- **Зачем:** исключить захват fresh install и утечку tenant-wide scheduler capability.
- **Приоритет:** P0 security. **Сложность:** S–M.
- **Зависимость:** aaPanel deployment runbook и текущий scheduler.
- **Security implications:** не логировать token; обеспечить one-time/expiry; проверить, что invalid cron request не вызывает tasks.

### T03 — Временные 3X-UI guardrails и полный outbound policy

- **Описание:** немедленно ограничить endpoint changes owner-only/allowlist; затем внедрить URL/IP/redirect/TLS/response-size policy и credential authority binding.
- **Зачем:** закрыть stored SSRF, credential exfiltration и response DoS.
- **Приоритет:** P0 security. **Сложность:** L.
- **Зависимость:** утверждённый перечень nodes/ports/private CA; injected resolver/transport.
- **Security implications:** fail-closed; запрет HTTP/TLS-off; не ломать SNI при IP pinning; corpus IPv4/IPv6/rebinding.

### T04 — Telegram support authorization и scoping

- **Описание:** admin↔Telegram mapping, active/support grant, composite chat+topic key, temporary disable опасных forum commands до исправления.
- **Зачем:** исключить действия обычного участника и cross-chat ticket routing.
- **Приоритет:** P0 security. **Сложность:** M.
- **Зависимость:** support staff identities и migration forum mappings.
- **Security implications:** fail-closed ambiguous legacy rows; actor attribution/audit; replay/throttle задачи связаны с T12.

### T05 — Исправить identity linking и session recovery

- **Описание:** устранить `AUTH-01`; добавить login/OTP limit, generic responses, recent re-auth, reset revoke/auth epoch и POST confirmation magic links.
- **Зачем:** закрыть account pre-hijacking и сделать recovery фактически прекращающим compromise.
- **Приоритет:** P0 security. **Сложность:** L.
- **Зависимость:** правила account linking, session registry/handler и migration receipt emails.
- **Security implications:** избежать orphan/incorrect merges; parallel OTP tests; revoke всех старых capabilities атомарно.

### T06 — Истинный dashboard и operational health v1

- **Описание:** учесть пять payable kinds, не смешивать валюты; liveness/readiness для DB/storage/cron/queue; static green заменить `unknown`.
- **Зачем:** владелец не должен принимать решения по неполным деньгам и ложному green status.
- **Приоритет:** P0 product/operations. **Сложность:** M.
- **Зависимость:** единые определения gross revenue/currency и heartbeat storage.
- **Security implications:** health не раскрывает secrets/topology; dependency checks имеют timeout и не становятся SSRF/DoS.

### T07 — P0 CI и regression harness

- **Описание:** именованные PHP 8.2/upper, SQLite/MySQL jobs; local HTTP auth/RBAC/webhook suite; ZIP/SSRF/TLS corpus; deterministic concurrency/fault injection; fail-on-skip.
- **Зачем:** текущие 193 asserts не доказывают security boundaries и могут молча пропускать DB blocks.
- **Приоритет:** P0 quality/security. **Сложность:** L.
- **Зависимость:** PHP/MySQL runtime, fake providers, test framework и fixtures.
- **Security implications:** только synthetic secrets и loopback; проверять не только status, но DB/filesystem/outbox/remote fake side effects.

## 2–6 недель

### T08 — Economic action ledger для add-ons/renewals/promo

- **Описание:** хранить дельты, atomic lock/increment/extend, action IDs и ordered outbox; reconcile paid-without-entitlement.
- **Зачем:** исключить потерю оплаченных устройств/трафика/дней.
- **Приоритет:** P0 security/finance. **Сложность:** XL.
- **Зависимость:** T07; согласованные money/entitlement invariants; read-only inventory перед repair.
- **Security implications:** exactly-once business effect, idempotent retries, SQLite/MySQL parity; repair production только отдельной процедурой.

### T09 — Webhook state machine и catalog fulfilment

- **Описание:** received/verified/finalized, lease/recovery, body/rate limits, provider revision; unique catalog fulfilment link/outbox.
- **Зачем:** terminal events не должны теряться, а одна оплата — создавать несколько выдач.
- **Приоритет:** P0 security/finance. **Сложность:** L.
- **Зависимость:** T07/T08 и fake gateways.
- **Security implications:** raw-body signature сохраняется; stale takeover conditional; no provider call over budget.

### T10 — Provisioning/revocation leases и reconciliation

- **Описание:** per-subscription/access leases, stable remote idempotency ID, ordered desired versions, `revocation_pending` и durable retry.
- **Зачем:** один access не должен provision-иться дважды, а expired должен реально отзываться на всех nodes.
- **Приоритет:** P0 security/reliability. **Сложность:** XL.
- **Зависимость:** stateful fake 3X-UI, T03 и T07.
- **Security implications:** public access закрывается fail-safe; stale remote response не перетирает new state; no duplicate notify.

### T11 — Signed и recoverable updater

- **Описание:** Ed25519 manifest, anti-rollback, ZIP budgets, symlink-safe builder, OS+DB install lock, staged files и честная DB recovery state.
- **Зачем:** update сейчас не доказывает издателя и может оставить code/schema divergence.
- **Приоритет:** P0 security. **Сложность:** XL.
- **Зависимость:** release key policy, storage-safe manual recovery, backup/restore evidence.
- **Security implications:** pinned keys вне update tree, offline key rotation, no false `rolled_back`, fault points по каждой phase.

### T12 — Telegram inbox, throttling и audit

- **Описание:** UNIQUE `update_id`, callback action keys, per-user/action quotas, attributed audit allow/deny.
- **Зачем:** исключить replay, flood и неатрибутированные support actions.
- **Приоритет:** P1 security. **Сложность:** M.
- **Зависимость:** T04 actor mapping и fake clock/Telegram.
- **Security implications:** payload/body/secrets не писать в audit; failed processing retry-able; quotas race-safe.

### T13 — Backup/import/secret safety

- **Описание:** private temp dirs, 0600 no-follow outputs, unique names, truthful encrypted settings export, bounded import/media quotas и cleanup retry.
- **Зачем:** исключить plaintext leakage, archive collisions, bearer promo exposure и storage exhaustion.
- **Приоритет:** P1 security/operations. **Сложность:** L.
- **Зависимость:** filesystem policy, retention, controlled backup fixtures.
- **Security implications:** password не в TTY/argv/logs; orphan inventory; restore evidence до удаления старого процесса.

### T14 — Единый финансовый register v1

- **Описание:** read model по пяти payable tables, filters/totals/pagination/CSV и links; определить refund/reconciliation rules без немедленной автоматизации денег.
- **Зачем:** dashboard и finance сейчас видят только часть операций.
- **Приоритет:** P1 product/finance. **Сложность:** M–L.
- **Зависимость:** T06 definitions и правила gross/net/currency/refund/referral reversal.
- **Security implications:** export permission/audit, CSV injection protection, PII minimization; financial mutations отдельно от read model.

### T15 — Support queue v1 и bounded history

- **Описание:** priority/assignee/SLA/search/pagination/context snapshot; ticket quotas/cursor pages и optimistic state transitions.
- **Зачем:** снизить ручной сбор контекста и закрыть unbounded history/state races.
- **Приоритет:** P1 product/security. **Сложность:** L.
- **Зависимость:** support roles/SLA и T07 concurrency tests.
- **Security implications:** attachment пока не добавлять; context/PII по permission; close/reply conflict 409; notification outbox.

### T16 — Observability foundation

- **Описание:** cron/job heartbeat, queue age, structured logs/correlation IDs, bounded metrics exporter, alerts и incident links.
- **Зачем:** failures сейчас ищутся вручную в flat file и разрозненных screens.
- **Приоритет:** P1 operations. **Сложность:** L.
- **Зависимость:** T06 heartbeat model, external metrics/log destination и SLO.
- **Security implications:** secrets/PII не в labels/logs; logrotate/disk budgets; exporter scoped/read-only.

## 2–3 месяца

### T17 — Product events и guided activation

- **Описание:** idempotent taxonomy registration→checkout→paid→provisioned→subscription view/import→first connection; guided onboarding и paid-but-not-connected follow-up.
- **Зачем:** измерить и сократить потери между оплатой и первым использованием.
- **Приоритет:** P1 growth. **Сложность:** L.
- **Зависимость:** T08–T10 reliable states; retention/consent taxonomy.
- **Security implications:** минимизация event context, no raw token/IP/HWID; operational help отделить от marketing consent.

### T18 — Multi-format subscriptions и response rules

- **Описание:** 2–3 востребованных generators, versioned templates/golden tests; затем declarative allowlisted rules с preview/audit.
- **Зачем:** закрыть главный subscription gap к Remnawave/3X-UI и снизить support load.
- **Приоритет:** P1 competitive. **Сложность:** L–XL.
- **Зависимость:** client demand data, stable subscription contract, T03 outbound policy.
- **Security implications:** никакого executable template code; guardrails против secret disclosure, header injection и open redirect.

### T19 — Security platform: 2FA, sessions, audit UI, scoped API design

- **Описание:** admin WebAuthn/TOTP/recovery, session inventory/TTL/revoke, audit UI/export; contract-first management API/key model без преждевременной широкой выдачи.
- **Зачем:** закрыть конкурентный security gap и повысить управляемость интеграций.
- **Приоритет:** P1–P2 security/platform. **Сложность:** XL.
- **Зависимость:** T01/T05, high-impact action list, API consumers/use cases.
- **Security implications:** step-up/recovery abuse controls; scoped/expiring keys, rotation/revocation/rate limit/idempotency; audit export permission.

## 3–6 месяцев

### T20 — Recurring billing и dunning pilot

- **Описание:** реализовать ограниченный pilot saved payment method/mandate, consent, renewal attempts, retries, grace period, notifications и self-service disable для одного поддерживаемого провайдера.
- **Зачем:** повысить renewal rate и снизить долю ручных оплат, не смешивая recurring workflow с текущими разовыми orders.
- **Приоритет:** P2 strategic. **Сложность:** XL.
- **Зависимость:** T08–T10 и T14; provider support; утверждённые правила consent, proration, refunds, chargebacks и referral reversal.
- **Security implications:** off-session charge только по доказуемому consent; отдельная mandate/attempt model, idempotent callbacks, reconciliation, limits, audit и безопасное отключение.

# 12. Top-20 конкретных следующих задач для разработки

| № | ID | Конкретный следующий результат | Этап | Definition of Done |
|---:|---|---|---|---|
| 1 | T01 | Canonical path + operator deny-by-default | 0–2 недели | Encoded/canonical matrix единообразна; zero-row operator получает 403; side effects отсутствуют |
| 2 | T02 | Закрытый installer и CLI cron без URL-secret | 0–2 недели | Fresh `/install` без bootstrap — 403; cron secret не виден staff/log URL; old secret revoked |
| 3 | T03 | Централизованный outbound URL/TLS/size policy | 0–2 недели | Private/redirect/rebinding corpus блокируется; authority change очищает credentials; response limit работает |
| 4 | T04 | Telegram staff authorization + composite forum key | 0–2 недели | Member/no-grant fail-closed; `(chat_id,topic_id)` уникален; actor записан |
| 5 | T05 | Безопасный identity/session recovery bundle | 0–2 недели | Pre-hijacking закрыт; limiter работает; reset отзывает sessions/tokens; magic login POST+CSRF |
| 6 | T06 | Правдивый revenue/health dashboard | 0–2 недели | Все payable kinds учтены без смешения валют; unknown/error не показываются green; heartbeat виден |
| 7 | T07 | CI SQLite/MySQL + P0 security harness | 0–2 недели | Именованные jobs, fail-on-skip, HTTP/RBAC/webhook/ZIP/SSRF/concurrency baseline green локально |
| 8 | T08 | Atomic entitlement delta/outbox | 2–6 недель | Parallel device/traffic/renew/promo сохраняют сумму всех дельт и ровно один effect/action |
| 9 | T09 | Recoverable webhook/catalog state machines | 2–6 недель | Pending→terminal не теряется; stale lease recoverable; catalog fulfilment уникален |
| 10 | T10 | Provision/revoke leases и reconciliation | 2–6 недель | Concurrent executors дают один remote effect; revoke retry закрывает все nodes |
| 11 | T11 | Signed, serialized, recoverable updater | 2–6 недель | Signature/anti-rollback/ZIP limits; second install blocked; fault result честно recoverable |
| 12 | T12 | Telegram replay/throttle/audit layer | 2–6 недель | Duplicate update one effect; N+1 action blocked; allowed/denied actor audited без secrets |
| 13 | T13 | Безопасный backup/import filesystem lifecycle | 2–6 недель | Нет plaintext in persistent root; outputs 0600; unique backup paths; safe export без promo markers |
| 14 | T14 | Unified payment register v1 | 2–6 недель | Все пять payable kinds видны с totals/filters/pagination/CSV и permission/audit controls |
| 15 | T15 | Support queue v1 + bounded messages | 2–6 недель | Assignee/SLA/priority/search/context; cursor pages; state conflicts и quotas проверены |
| 16 | T16 | Heartbeat/metrics/log correlation/alerts | 2–6 недель | Cron/job lag и failures дают bounded metrics+alert; secrets/PII отсутствуют в telemetry |
| 17 | T17 | Event funnel и guided first connection | 2–3 месяца | Paid→first-connection измеряется; stuck users получают service follow-up с suppression |
| 18 | T18 | Multi-format templates + response rules v1 | 2–3 месяца | 2–3 formats проходят golden tests; rules declarative, previewable, audited и allowlisted |
| 19 | T19 | Admin 2FA/session/audit platform | 2–3 месяца | 2FA recovery, inventory/TTL/revoke, audit UI; scoped API contract утверждён до реализации |
| 20 | T20 | Recurring billing/dunning pilot для одного провайдера | 3–6 месяцев | Consent/mandate/attempts/retries/grace/disable/reconciliation проходят local fake-provider tests; duplicate charge исключён |

## Итоговое решение для владельца

Функциональная база VPN Cabinet уже достаточна для коммерческой эксплуатации как продукта, но текущую версию нельзя считать готовой к безопасному масштабированию только на основании количества функций и локального happy-path baseline. Ближайший релизный цикл должен быть security/reliability release: access control, identity, outbound 3X-UI boundary, payment/provisioning state machines и signed/recoverable updates. После этого наиболее выгодны достоверные финансы/health, test/observability foundation и лишь затем функции роста.

До выполнения production-equivalent локальной проверки MySQL, multi-worker, reverse proxy, filesystem permissions, backup restore и update recovery следует явно разделять: «реализовано в коде», «прошло локальный тест» и «подтверждено на production».
