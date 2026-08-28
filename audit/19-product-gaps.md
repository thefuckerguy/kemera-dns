# Product gap analysis VPN Cabinet

Дата анализа: 2026-08-26  
Версия локального пакета: `0.3.42` (`VERSION`)  
Формат: статический product gap analysis по `audit/02-functionality.md` и коду текущего пакета.

## Scope и правила доказательности

- Прочитан только явно разрешённый предыдущий материал: `audit/02-functionality.md`. Другие файлы `/audit/` не использовались.
- `README.md` не использован как доказательство реализации. Реализованные возможности подтверждаются исполняемым PHP-кодом, маршрутами, таблицами БД и шаблонами UI.
- Конкуренты не исследовались и сравнительный анализ не проводился.
- Это не security-аудит. Ни один пункт ниже не классифицируется как уязвимость; Severity, CWE и OWASP не назначаются.
- Production и внешние 3X-UI, Telegram, SMTP, Crypto Pay и ЮKassa не проверялись.
- PHP CLI в текущей среде отсутствует, поэтому приложение, тесты и browser flow не запускались. UX-заметки, основанные только на структуре шаблонов и маршрутов, помечены как статические UX-риски, а не как результаты визуального тестирования.

### Классы выводов

- **Подтверждено кодом** — найден полный или существенный исполняемый путь: route → controller/service → DB → UI/Telegram.
- **Подтверждённый product gap** — в полном реестре маршрутов, методов, таблиц и UI не найден пользовательский или операционный путь, либо найдено конкретное несоответствие между слоями.
- **Статический UX-риск** — неудобство следует из структуры страниц/форм, но требует проверки в реальном браузере.
- **Отсутствие информации** — вывод зависит от production-данных, внешнего провайдера, бизнес-процесса или реального поведения пользователей.

## Executive summary

VPN Cabinet уже закрывает основной транзакционный контур: привлечение и регистрация клиента, продажа и продление тарифа, выдача доступов через 3X-UI, управление устройствами и трафиком, поддержку, промокоды, рефералы, рассылки, резервное копирование, обновления и cron. Это подтверждается публичными и административными маршрутами (`public/index.php:107-257`), бизнес-сервисами и специализированными таблицами (`database/schema.sql:23-901`).

Главный продуктовый разрыв находится не в базовой продаже VPN, а в управляемости бизнеса после запуска:

1. **Финансовая картина неполна.** Dashboard считает RUB-выручку только из новых тарифов и продлений (`src/Http/AdminController.php:129-139`), хотя платёжный контур также обрабатывает device upgrades, traffic add-ons и catalog orders (`src/Payment/PaymentService.php:323-365`; `database/schema.sql:731-845`).
2. **Единого реестра денег нет.** `/admin/orders` выводит только `orders` и `subscription_renewal_orders` (`src/Http/AdminController.php:1443-1453`; `views/admin/orders.php:2-3`). Остальные платные операции разбросаны по кабинету клиента и каталогу.
3. **Продуктовая аналитика почти отсутствует.** Controller рассчитывает регистрации и сегменты (`src/Http/AdminController.php:123-161`), но `views/admin/dashboard.php:25-56` эти данные не выводит. Таблицы событий, воронок, UTM, retention/cohort/LTV/MRR в схеме не найдены.
4. **Operational health вводит в заблуждение.** Три статуса сервиса в dashboard захардкожены положительными (`views/admin/dashboard.php:48-56`), а `/health` всегда отвечает `ok` без проверки БД, cron, очереди, 3X-UI и платёжных провайдеров (`src/Http/SubscriptionController.php:171-175`).
5. **Поддержка умеет вести диалог, но не управлять очередью.** В БД есть `tickets.priority` (`database/schema.sql:467-483`), однако список и карточка тикета не используют приоритет, назначение, SLA или метрики (`src/Http/AdminController.php:636-659`; `views/admin/tickets/index.php:11-33`).
6. **Маркетинг умеет отправлять, но почти не измеряет результат.** Есть аудитории `all/active/expired`, delivery status и повторы (`database/schema.sql:601-644`; `src/Domain/BroadcastService.php:23-107`), но нет кликов, конверсий, UTM, поведенческих сегментов и lifecycle-триггеров.
7. **Эксплуатация автоматизирована задачами, но не наблюдаемостью.** Cron запускает девять контуров (`src/Http/CronController.php:31-48`; `bin/cron.php:22-48`), однако нет heartbeat, SLO/метрик, централизованного UI логов и автоматических incident alerts; Logger пишет только в `storage/logs/app.log` (`src/Core/Logger.php:24-34`).

## Ключевая карта реализованных контуров

| Контур | Подтверждённая реализация | Route/API | DB | UI |
|---|---|---|---|---|
| Регистрация и вход | `WebController::register()`, `verifyEmail()`, `emailLogin()`, Telegram magic login | `/register`, `/register/verify`, `/login/email`, `/auth/tg/{token}` (`public/index.php:109-119`) | `users`, `email_accounts`, `email_verification_codes`, `login_tokens` | `views/register.php`, `views/verify-email.php`, `views/login.php` |
| Продажа и продление | `PaymentService`, `SubscriptionRenewalService`, `DeviceUpgradeService`, `TrafficAddonService`, `CatalogService` | `/checkout/*`, `/cabinet/subscriptions/*`, `/cabinet/catalog/*` (`public/index.php:128-134`) | пять order tables: `orders`, `subscription_renewal_orders`, `device_upgrade_orders`, `traffic_addon_orders`, `catalog_orders` | `views/home.php`, `views/cabinet.php`, `views/payment-success.php` |
| Выдача и использование VPN | `ProvisioningService`, `SubscriptionService`, `ConnectionActivityService` | `/s/{token}`, `/s/{token}/view`, device delete (`public/index.php:147-151`) | `subscriptions`, `vpn_accesses`, `device_registrations`, `vpn_connection_activity`, `vpn_connection_ips` | `views/subscription/show.php`, `views/cabinet.php`, `views/admin/user.php` |
| Поддержка | `TicketService`, `SupportFaqService`, Telegram forum sync | `/support*`, `/admin/tickets*` (`public/index.php:135-141`, `179-188`) | `tickets`, `ticket_messages`, `ticket_read_state`, `reply_templates`, FAQ tables | `views/support/*`, `views/admin/tickets/*`, `views/admin/templates.php` |
| Маркетинг | `BroadcastService`, `PromoCodeService`, `ReferralService` | `/admin/broadcasts`, `/admin/promotions`, `/admin/promo-codes` (`public/index.php:216-228`) | `broadcasts`, `broadcast_deliveries`, promo/referral tables | `views/admin/broadcasts.php`, `promotions.php`, `promo-codes.php`, blocks in `views/cabinet.php` |
| Эксплуатация | `CronController`, `JobWorker`, `BackupService`, `UpdateService`, node sync/test | `/internal/cron/{secret}`, `/health`, `/admin/jobs`, `/admin/backups`, `/admin/updates`, `/admin/nodes*` | `jobs`, `backup_records`, `app_updates`, `vpn_nodes`, `vpn_inbounds`, `system_settings` | соответствующие admin views |

## User journeys

## 1. Конечный клиент

### Journey C1 — узнать о сервисе → зарегистрироваться → купить первый тариф

**Что уже можно сделать**

- Открыть публичную страницу с активными тарифами через `WebController::home()` и GET `/` (`src/Http/WebController.php:52-73`; `public/index.php:108`).
- Зарегистрироваться по email с кодом либо войти по email/Telegram (`public/index.php:109-119`; таблицы `email_accounts`, `email_verification_codes`, `login_tokens` в `database/schema.sql:699-719`, `540-559`).
- Получить auto-demo, выбрать период и оплатить через ЮKassa, Crypto Pay, реферальный баланс или бесплатный период (`src/Payment/PaymentService.php:32-228`; `views/home.php`; POST `/checkout/{planId}/{provider}`).
- После успешной оплаты автоматически получить подписку через `ProvisioningService::provisionOrder()` (`src/Vpn/ProvisioningService.php:31-84`) и увидеть её в кабинете (`src/Http/WebController.php:238-336`).

**Чего не хватает**

- Не найден self-service путь смены тарифа, upgrade/downgrade с перерасчётом, паузы или отмены подписки. Публичные routes ограничены покупкой, продлением и add-ons (`public/index.php:122-150`); смена плана существует только как admin bulk action через `SubscriptionAdminService::changePlan()` (`src/Queue/JobWorker.php:79-92`; `src/Vpn/SubscriptionAdminService.php:112`).
- Не найдены recurring payment, сохранённый способ оплаты или auto-renewal: создание платежа — разовый redirect/capture (`src/Payment/YooKassaGateway.php:19-83`; `src/Payment/CryptoPayGateway.php:17-61`).
- Не найдено сравнение тарифов по сценарию использования или onboarding, который доводит пользователя от оплаты до проверенного подключения на конкретной платформе.

**Где UX неудобен**

- Статический UX-риск: кабинет собран в одну длинную anchor-page с подписками, add-ons, промокодом, профилем, рефералами, новостями, каталогом и операциями (`views/cabinet.php:41-190`). При нескольких подписках повторяющиеся формы продления/трафика/устройств увеличивают длину страницы.
- После медленного webhook экран `/payment/success` только сообщает текущий статус и предлагает вернуться в кабинет; polling или детальный прогресс выдачи не найден (`src/Http/WebController.php:577-587`; `views/payment-success.php:1-2`).
- Метрика «операций» — сумма уже ограниченных выборок, а не `COUNT(*)`: controller получает по 10/20 записей из разных таблиц (`src/Http/WebController.php:278-290`), затем view складывает длины массивов (`views/cabinet.php:28-31`, `47`). Для активного клиента число перестаёт быть полным.

**Какие операции требуют ручных действий**

- Каждое продление требует повторного выбора периода и создания разового платежа.
- При смене потребности в тарифе клиент должен обращаться в поддержку или к администратору; автоматизирован только admin-side `change_plan`.
- При ошибке provisioning клиент видит `last_error` в карточке (`views/cabinet.php:104`), но retry/check/rotate доступны только администратору (`public/index.php:205-212`).

**Где отсутствует аналитика**

- Не найдены события `landing_view → registration_started → verified → checkout_started → paid → provisioned → first_connection`.
- Не фиксируются источник трафика/UTM и причина отказа от checkout; единственный явный attribution-контур — referral code (`ReferralService::attribute()`, `database/schema.sql:212-231`).

**Где отсутствует автоматизация**

- Нет auto-renewal, dunning для неуспешной оплаты и предложения альтернативного провайдера.
- Нет lifecycle-сценария для клиента, который зарегистрировался, но не купил/не подключился.

### Journey C2 — подключить приложение → контролировать устройства и трафик → продлить доступ

**Что уже можно сделать**

- Открыть персональную HTML-страницу, скопировать subscription URL, показать QR и использовать deeplink приложений (`SubscriptionController::view()` в `src/Http/SubscriptionController.php:71-155`; `views/subscription/show.php:28-184`; GET `/s/{token}/view`).
- Видеть дни до окончания, лимит устройств, серверную активность, трафик, IP и риск передачи ключа (`views/subscription/show.php:55-63`, `105-135`; `ConnectionActivityService::summary()` в `src/Vpn/ConnectionActivityService.php:106-213`).
- Удалять HWID-устройства и освобождать слот через POST `/s/{token}/devices/{deviceId}/delete` (`src/Http/SubscriptionController.php:157-169`).
- Покупать устройства, трафик, reset и продление из кабинета (`views/cabinet.php:76-103`; routes `public/index.php:129-132`).

**Чего не хватает**

- Не найден клиентский self-test: проверить доступность subscription URL, увидеть результаты по каждому узлу, перезапустить provisioning или безопасно перевыпустить доступ. Диагностика и rotate существуют только в admin (`src/Http/AdminController.php:1378-1439`, `1969-1984`).
- Не найдено отображение «использовано / осталось» относительно лимита тарифа. UI отдельно показывает лимит плана и накопленный серверный трафик (`views/subscription/show.php:58-60`, `117-127`), но не рассчитывает остаток и прогноз исчерпания.
- Не найден выбор preferred server/region или автоматическая рекомендация узла по доступности/latency.

**Где UX неудобен**

- Статический UX-риск: клиенту одновременно показываются IP activity и HWID registry, хотя они имеют разные источники и ограничения (`views/subscription/show.php:105-135`). Пояснения есть, но модель всё равно сложна для неподготовленного пользователя.
- При отсутствии cron страница показывает «Ожидается серверная статистика» без времени следующей попытки и без кнопки запроса обновления (`views/subscription/show.php:129-130`).

**Какие операции требуют ручных действий**

- Копирование/import подписки и проверка подключения выполняются пользователем.
- При несовместимом приложении/HWID или ошибке узла нужен контакт с поддержкой/администратором.
- Удаление лишнего HWID делается по одному устройству.

**Где отсутствует аналитика**

- Не измеряются успешный deeplink/import, первая реальная активность после оплаты, время до первого подключения и доля пользователей, остановившихся на инструкции.
- Нет продуктовой метрики «подписка оплачена, но ни разу не использована» как отдельного сегмента, хотя данные активности уже хранятся в `vpn_connection_activity`.

**Где отсутствует автоматизация**

- Нет автоматического follow-up, если после оплаты не появилось подключение.
- Нет автоматической реакции на длительный node error или миграции клиента на резервный target; provisioning проходит по статически настроенному набору целей (`src/Vpn/ProvisioningService.php:49-77`, `215-308`).

### Journey C3 — получить помощь → управлять профилем → использовать реферальную программу

**Что уже можно сделать**

- Создать тикет, вести web-диалог с unread/polling/reply-to и читать FAQ (`public/index.php:135-141`; `TicketService` в `src/Domain/TicketService.php:24-318`; `views/support/*`).
- Менять email/пароль и привязывать Telegram (`public/index.php:123-125`; `views/cabinet.php:128-160`).
- Получить referral links, видеть привлечённых/баланс/заработок и платить с баланса (`views/cabinet.php:162`; `ReferralService::summary()` в `src/Domain/ReferralService.php:249-270`).

**Чего не хватает**

- Не найдены вложения в web-ticket, выбор категории/приоритета и повторное открытие закрытого обращения. Закрытый диалог предлагает создать новый (`views/support/show.php:44-60`).
- Запрос вывода реферального баланса доступен только через Telegram bot; кабинет прямо сообщает об этом (`views/cabinet.php:162`).
- Не найдены настройки каналов и типов уведомлений, account data export или self-service удаление профиля.

**Где UX неудобен**

- Пользователь вынужден переключаться из web-кабинета в Telegram для выплаты по СБП.
- Тема тикета автоматически берётся из первых 100 символов сообщения (`TicketService::create()` в `src/Domain/TicketService.php:24-38`), поэтому пользователь не может отдельно сформулировать тему и категорию.

**Какие операции требуют ручных действий**

- Новый вопрос после закрытия создаётся отдельным тикетом.
- Изменение email требует отдельного code flow, а привязка Telegram — перехода в бот (`views/cabinet.php:136-159`).
- Выплата referral balance проходит через запрос в боте и ручное подтверждение администратором.

**Где отсутствует аналитика**

- Нет CSAT/NPS, причин обращения, self-service deflection FAQ, повторных обращений и связи поддержки с churn.
- В referral cabinet есть агрегаты, но нет временного графика кликов/регистраций/оплат по ссылке.

**Где отсутствует автоматизация**

- Нет предложения релевантной FAQ/инструкции до создания тикета.
- Нет автоматической категоризации и маршрутизации обращения.

## 2. Администратор

### Journey A1 — настроить тарифы, узлы, платежи и контент

**Что уже можно сделать**

- Создавать и сортировать тарифы/периоды, настраивать targets и add-ons (`AdminController::planForm/savePlan/movePlan()` в `src/Http/AdminController.php:174-385`; `/admin/plans*`).
- Добавлять, тестировать и синхронизировать 3X-UI узлы/inbounds (`src/Http/AdminController.php:386-631`; routes `public/index.php:164-173`; таблицы `vpn_nodes`, `vpn_inbounds`, `plan_targets`).
- Настраивать платежи, SMTP, Telegram, тексты, FAQ, инструкции и subscription notices (`public/index.php:174-190`, `229-252`).

**Чего не хватает**

- Не найдены clone/versioning/draft для тарифа и безопасный preview влияния изменения плана на существующие подписки.
- Нет единой страницы readiness всех интеграций. Node test существует, но payment/SMTP/cron/DNS/TLS не сведены в проверяемый checklist.
- Не найден config diff или approval перед массово влияющим изменением.

**Где UX неудобен**

- Настройки распределены между `plans`, `servers`, `nodes`, `subscription-notices`, `bot-settings` и общей `settings`; общая навигация это показывает (`views/layouts/admin.php:80-135`), но сквозного мастера запуска нет.
- Статический UX-риск: jobs page зарегистрирована (`public/index.php:214-215`), но ссылки на `/admin/jobs` в sidebar нет (`views/layouts/admin.php:80-87`, `126-135`).

**Какие операции требуют ручных действий**

- После изменения узла администратор вручную test/sync-ит его и отдельно проверяет планы.
- DNS/TLS, PHP-FPM, webhook registration и system cron остаются внешними deployment-операциями.

**Где отсутствует аналитика**

- Нет истории эффективности тарифа: views, checkout conversion, активные клиенты, renewal rate, ARPU и churn по plan/version.
- Нет отчёта, какие административные изменения вызвали provisioning errors или рост тикетов.

**Где отсутствует автоматизация**

- Нет автоматического validation suite после сохранения критических settings.
- Нет staged rollout настроек/тарифа на ограниченную группу клиентов.

### Journey A2 — найти клиента → изменить подписку → проверить оплату и результат

**Что уже можно сделать**

- Искать клиентов по Telegram ID, username, email, имени и tag; фильтровать по статусу/тарифу; выполнять bulk block/unblock/device limit/change plan/extend (`src/Http/AdminController.php:794-988`; `views/admin/users.php`).
- Открыть карточку клиента с tabs по подпискам, платежам, устройствам, ключам и referral (`src/Http/AdminController.php:1072-1149`; `views/admin/user.php`).
- Диагностировать, rotate/retry/delete подписку и вручную менять срок/лимиты (`public/index.php:205-212`).

**Чего не хватает**

- Список клиентов ограничен `LIMIT 500` без pagination (`src/Http/AdminController.php:836-849`).
- Карточка клиента выводит в payments только основную таблицу `orders` (`src/Http/AdminController.php:1091-1093`; `views/admin/user.php:123`), не показывая renewals, device upgrades, traffic add-ons и catalog orders.
- Нет единой customer timeline: регистрация, оплаты всех видов, уведомления, тикеты, admin changes и connection incidents.

**Где UX неудобен**

- Для полного разбора клиента оператор должен переходить между profile, `/admin/orders`, catalog orders, tickets и jobs.
- Список из 500 строк и bulk form не поддерживает saved views, pagination и явный export.

**Какие операции требуют ручных действий**

- Сверка результата массовой операции выполняется через jobs/карточки отдельных клиентов.
- Полная история денег собирается вручную из нескольких разделов и таблиц.

**Где отсутствует аналитика**

- Нет показателей времени выполнения admin action, частоты retry/rotate, ошибок по оператору и причин ручных корректировок.
- Нет сегмента клиентов с оплатой без подключения, повторными ошибками или высоким support load.

**Где отсутствует автоматизация**

- Нет rule engine: например, автоматически tag клиента после N ошибок, создать тикет после failed provisioning или отправить follow-up после ручного исправления.

### Journey A3 — управлять сотрудниками, изменениями и контролем действий

**Что уже можно сделать**

- Создавать owner/operator и назначать секционные permissions (`AdminController::staff/saveStaff()` в `src/Http/AdminController.php:2572-2654`; `admins`, `admin_permissions`; `views/admin/staff.php`).
- Записывать многие административные mutations в `audit_log` через `AdminController::audit()` (`src/Http/AdminController.php:2744-2755`; `database/schema.sql:586-599`).
- Управлять backup/update через owner/system routes (`public/index.php:236-256`).

**Чего не хватает**

- Нет route/controller/view для просмотра, фильтрации и экспорта `audit_log`; в `public/index.php:153-257` такой маршрут отсутствует.
- Permissions секционные, а не action-level; нет approval flow для выплат, удаления, update, изменения цен и массовых операций.
- Нет change request/draft/second-person approval.

**Где UX неудобен**

- Чтобы расследовать изменение, владелец должен идти напрямую в БД/логи: данные аудита записываются, но UI отсутствует.
- Статусы выполнения системных действий распределены между update, backup, jobs и app.log.

**Какие операции требуют ручных действий**

- Владелец вручную отслеживает действия сотрудников и сверяет context аудита.
- Критические операции подтверждаются только локальными confirm/формами, без операционного workflow.

**Где отсутствует аналитика**

- Нет отчётов по действиям операторов, ошибкам после изменений, частоте ручных вмешательств и throughput команды.

**Где отсутствует автоматизация**

- Нет уведомлений владельцу о критических изменениях и аномально массовых операциях.
- Нет approval/rollback orchestration на уровне бизнес-операций.

## 3. Поддержка

### Journey S1 — принять обращение → понять контекст → ответить → закрыть

**Что уже можно сделать**

- Получать web/Telegram обращения в едином ticket flow, видеть unread, отвечать с quote и шаблоном, синхронизировать Telegram forum topic (`TicketService` в `src/Domain/TicketService.php:24-238`; routes `public/index.php:179-185`; `views/admin/tickets/*`).
- Из тикета перейти в профиль клиента (`views/admin/tickets/show.php:7-16`).
- Закрыть обращение и уведомить пользователя (`TicketService::close()` в `src/Domain/TicketService.php:200-238`).

**Чего не хватает**

- В таблице `tickets` есть `priority` (`database/schema.sql:467-483`), но admin list/controller/view не позволяют задать или отфильтровать его (`src/Http/AdminController.php:636-659`; `views/admin/tickets/index.php:11-33`).
- Не найдены assignee/queue/team, SLA deadline, first response, resolution reason, tags/categories, attachment metadata или CSAT.
- Не найден reopen: закрытый тикет перестаёт принимать сообщения (`TicketService::addUserMessage()` в `src/Domain/TicketService.php:80-92`), а UI предлагает создать новый (`views/support/show.php:58-60`).

**Где UX неудобен**

- Список берёт последние 300 тикетов без поиска, фильтров и pagination (`src/Http/AdminController.php:639-645`).
- В карточке есть профиль клиента, но нет inline summary подписки, последних платежей, node errors и предыдущих обращений.

**Какие операции требуют ручных действий**

- Операторы сами выбирают следующий тикет без назначения и SLA-сортировки.
- Контекст проблемы собирается переходами в профиль/подписки/jobs/logs.
- При закрытии по ошибке создаётся новый тикет.

**Где отсутствует аналитика**

- Нет first response time, resolution time, backlog age, reopen rate, tickets per active user, load by agent/topic, template effectiveness и CSAT.

**Где отсутствует автоматизация**

- Нет auto-assignment, escalation, SLA alerts, авто-тегов и закрытия неактивных диалогов.
- Нет автоматического прикрепления диагностики подписки к новому обращению.

### Journey S2 — управлять знаниями и повторяемыми ответами

**Что уже можно сделать**

- Управлять FAQ, инструкциями и reply templates (`SupportFaqService`; `AdminController::templates/supportFaq/instructions()`; routes `public/index.php:184-190`).
- Использовать один FAQ в web и Telegram (`views/support/index.php:37`; `BotService::sendFaqCategory/sendFaqItem()` в `src/Telegram/BotService.php:1182-1208`).

**Чего не хватает**

- Нет поиска по базе знаний, версий/авторов, review status, связей FAQ с категориями тикетов и анализа устаревших материалов.
- Не найдено предложение статьи по тексту вопроса и отметка «ответ помог/не помог».

**Где UX неудобен**

- FAQ на support page раскрывается списком `details`; при большом объёме без поиска и deep link нужный ответ трудно найти (`views/support/index.php:37`).

**Какие операции требуют ручных действий**

- Поддержка вручную выбирает шаблон и обновляет FAQ после повторяющихся вопросов.

**Где отсутствует аналитика**

- Не измеряются просмотры статей, helpfulness, deflection и темы, по которым статья не предотвратила тикет.

**Где отсутствует автоматизация**

- Нет recommendation engine и автоматического формирования backlog статей из повторяющихся обращений.

## 4. Маркетолог

### Journey M1 — выбрать аудиторию → создать сообщение → отправить → измерить результат

**Что уже можно сделать**

- Создать Telegram/cabinet broadcast с текстом, photo/video, ссылками, promo/renew CTA и повторениями (`src/Domain/BroadcastService.php:23-115`; `views/admin/broadcasts.php:20-83`).
- Выбрать `all`, `active` или `expired`; видеть sent/failed/total и channel status (`database/schema.sql:601-644`; `views/admin/broadcasts.php:70-83`).

**Чего не хватает**

- Сегментация ограничена тремя состояниями (`BroadcastService::createAndQueue()` в `src/Domain/BroadcastService.php:27-50`). Не найдены plan, tenure, purchase history, location, source, connection activity, referral status или custom segments.
- Первая отправка всегда ставится на текущее время и сразу queue-ится (`src/Domain/BroadcastService.php:80-107`); UI не даёт сохранить draft, согласовать или запланировать первый запуск, хотя schema допускает `draft` и `scheduled_at` (`database/schema.sql:617-623`).
- Не найдены click/open/conversion events и связь broadcast → order/renewal.

**Где UX неудобен**

- Форма прямо предупреждает, что уже доставленные сообщения отозвать нельзя, но preview/тестовая аудитория/approval перед запуском отсутствуют (`views/admin/broadcasts.php:20-66`).
- История показывает delivery counts, но не позволяет открыть ошибки по получателям, сделать retry failed-only или клонировать кампанию.

**Какие операции требуют ручных действий**

- Маркетолог вручную подбирает аудиторию из трёх вариантов, проверяет текст и после отправки сопоставляет продажи в других разделах.
- Тестовая отправка требует обходного процесса, отдельной аудитории нет.

**Где отсутствует аналитика**

- Нет CTR, conversion rate, revenue per campaign, unsubscribe/complaint proxy, holdout и A/B test.
- `broadcast_deliveries` хранит только delivery status/message ID (`database/schema.sql:630-644`).

**Где отсутствует автоматизация**

- Есть повторы по времени, но нет event-triggered lifecycle: welcome, demo ending, paid-but-not-connected, traffic threshold, failed payment, win-back.

### Journey M2 — выпустить промо/реферальную кампанию → начислить комиссию → выплатить партнёру

**Что уже можно сделать**

- Выпускать batch promo codes с тарифом, сроком, лимитом и expiration; видеть активации (`database/schema.sql:670-697`; `views/admin/promo-codes.php:6-37`).
- Создавать referral campaigns, считать attracted/paid/revenue, начислять commissions и резервировать withdrawals (`src/Http/AdminController.php:1554-1680`; `ReferralService`; `views/admin/promotions.php`).

**Чего не хватает**

- Promo code не связан с campaign/source/creative: `promo_codes` хранит только code, plan, duration, uses, expiry, creator (`database/schema.sql:670-682`).
- Referral campaign хранит owner/name/code, но не channel, cost, UTM, creative или target (`database/schema.sql:212-231`).
- Не найден партнёрский onboarding без знания Telegram ID и web self-service создания кампаний.

**Где UX неудобен**

- Для создания партнёрской кампании надо вручную ввести Telegram ID существующего клиента (`src/Http/AdminController.php:1609-1625`; `views/admin/promotions.php:6`, `13-20`).
- Заявку на выплату клиент создаёт только в Telegram, а администратор вручную ставит «Выплачено/Отклонить» (`views/cabinet.php:162`; `views/admin/promotions.php:22-37`).

**Какие операции требуют ручных действий**

- Платёж по СБП выполняется вне Cabinet; система только резервирует баланс и фиксирует решение.
- Campaign ROI требует ручного учёта стоимости канала и creative.

**Где отсутствует аналитика**

- Нет click-to-registration conversion, multi-touch attribution, CAC/ROI, промокодной маржинальности и retention привлечённых cohorts.
- Campaign revenue query считает оплаченные base orders в RUB (`src/Http/AdminController.php:1557-1569`), но не весь downstream revenue клиента.

**Где отсутствует автоматизация**

- Нет автоматических выплат, payout reconciliation, лимитов/графика выплат и partner statements.
- Нет автоматического отключения неэффективной кампании или promo после достижения бюджета.

## 5. Владелец VPN-сервиса

### Journey O1 — открыть dashboard → понять здоровье бизнеса → принять решение

**Что уже можно сделать**

- Видеть число клиентов, активных подписок, открытых тикетов, новых сегодня, failed jobs и часть RUB revenue (`src/Http/AdminController.php:119-170`; `views/admin/dashboard.php:25-45`).
- Видеть последние base orders и перейти к клиентам/платежам.

**Чего не хватает**

- `paid_month` включает только RUB из `orders` и `subscription_renewal_orders` (`src/Http/AdminController.php:129-139`). Не учитываются device upgrades, traffic add-ons, catalog и crypto revenue, поэтому это не полная выручка.
- Controller рассчитывает registrations/daily/average/peak/active/without/expired (`src/Http/AdminController.php:143-161`), но view их не использует (`views/admin/dashboard.php:25-56`).
- Не найдены MRR/ARR, gross/net revenue, ARPU, renewal rate, churn, cohort retention, LTV, conversion, failed-payment rate, referral liability и provider fees.

**Где UX неудобен**

- Карточки «Узлы доступны» и «Платёжные шлюзы подключены» выглядят как факты, хотя не зависят от health data (`views/admin/dashboard.php:48-56`).
- Нельзя выбрать период, хотя controller читает `?period=1/7/30/60` (`src/Http/AdminController.php:123-125`); selector/график в dashboard view отсутствует.

**Какие операции требуют ручных действий**

- Владелец вручную объединяет финансы, support backlog, node state и marketing performance из разных экранов/внешних кабинетов.

**Где отсутствует аналитика**

- Нет единой управленческой модели от регистрации до оплаты, подключения, продления и churn.
- Нет unit economics и прогноза cash/revenue/capacity.

**Где отсутствует автоматизация**

- Нет ежедневного/недельного owner digest и alerts по отклонению KPI.
- Нет автоматических действий по churn-risk, платежным сбоям или перегрузке узла.

### Journey O2 — управлять командой, рисками эксплуатации и масштабированием

**Что уже можно сделать**

- Управлять staff/permissions, тарифами, узлами, backup/update, cleanup и audit records (`public/index.php:153-257`; `views/layouts/admin.php:72-135`).
- Видеть node/inbound status и connection activity отдельных клиентов (`views/admin/servers.php`; `views/admin/user.php:127-136`).

**Чего не хватает**

- Нет UI audit trail, approvals, incident history, SLO и capacity/cost model.
- `vpn_nodes` хранит endpoint, auth, active и last check, но не capacity, cost, region, weight, latency или saturation (`database/schema.sql:163-179`).
- `plan_targets` задаёт статические node/inbound lists (`database/schema.sql:244-254`); auto-placement/failover policy не найден.

**Где UX неудобен**

- Для ответа «можно ли безопасно расти?» недостаточно текущих экранов: node availability есть, но загрузки, запаса мощности и стоимости нет.

**Какие операции требуют ручных действий**

- Решения о добавлении узла, переносе клиентов и цене тарифа принимаются по внешним данным.
- Проверка backup restore, cron и реальной доступности провайдеров проводится вне dashboard.

**Где отсутствует аналитика**

- Нет margin по тарифу/узлу, себестоимости активного пользователя, capacity forecast, reliability trend и доли ручных вмешательств.

**Где отсутствует автоматизация**

- Нет failover/rebalancing, autoscaling сигналов и change approval.
- Нет автоматического создания incident/task при падении узла, cron или провайдера.

## 6. DevOps

### Journey D1 — установить → настроить cron/webhooks → обновлять и восстанавливать

**Что уже можно сделать**

- Установить приложение через web/CLI для SQLite/MySQL (`public/index.php:22-33`; `InstallerController`; `bin/install.php`).
- Запускать cron через CLI или secret-protected HTTP endpoint (`bin/cron.php:1-48`; `CronController::run()`; `/internal/cron/{secret}`).
- Загружать update ZIP с manifest/hash/migrations/file rollback (`UpdateService`; `/admin/updates`).
- Делать full/settings backup, отправлять в Telegram, хранить по retention и скачивать (`BackupService`; routes `public/index.php:238-247`; `views/admin/backups.php`).

**Чего не хватает**

- `/health` проверяет только обработку запроса и возвращает `ok` (`src/Http/SubscriptionController.php:171-175`); readiness БД, storage, cron, queue, 3X-UI, Telegram и payments не проверяются.
- Не найден общий cron heartbeat/last successful run; `backups.last_run_at` относится только к backup (`src/Backup/BackupService.php:171-200`).
- Нет встроенного restore UI полного backup. Update rollback восстанавливает файлы, но не откатывает DB migrations — это уже зафиксировано в `audit/02-functionality.md` и видно в update lifecycle.
- Не найдены migration dry-run/compatibility report и отдельное preflight состояние перед update.

**Где UX неудобен**

- Readiness разбросана по nodes, jobs, backups, updates, settings и plain-text health.
- Нет единого operational dashboard с timestamp последней успешной задачи и ссылкой на ошибку.

**Какие операции требуют ручных действий**

- Настройка DNS/TLS/PHP-FPM/system cron/webhook registration выполняется снаружи приложения.
- Restore и проверка восстанавливаемости backup требуют ручной процедуры.
- При update/migration failure необходима ручная оценка состояния БД.

**Где отсутствует аналитика**

- Нет deploy success rate, migration duration/failure, backup RPO/RTO, cron runtime и webhook latency/error trends.

**Где отсутствует автоматизация**

- Нет post-deploy smoke suite, автоматического restore drill и alerts при пропуске cron/backup.
- Нет автоматической остановки rollout по health regression.

### Journey D2 — наблюдать систему → локализовать сбой → восстановить работу

**Что уже можно сделать**

- Проверять и синхронизировать nodes/inbounds, видеть `last_check_status` (`views/admin/nodes/index.php`; `views/admin/servers.php`).
- Смотреть последние 300 jobs и вручную повторять failed job (`src/Http/AdminController.php:1456-1469`; `views/admin/jobs.php:15-36`).
- Получать текстовый CLI summary cron (`bin/cron.php:28-44`) и читать `storage/logs/app.log` (`src/Core/Logger.php:24-34`).

**Чего не хватает**

- Не найдены structured metrics, log levels/rotation UI, trace/correlation ID, alert rules, incident objects или external observability integration.
- Jobs page не имеет filters, details payload, cancel, retry selected/all и trend; worker branch `provision_order` не имеет producer согласно `audit/02-functionality.md`.
- Нет capacity/latency/load view и автоматического failover.

**Где UX неудобен**

- `/admin/jobs` не виден в navigation, несмотря на route (`public/index.php:214-215`; `views/layouts/admin.php:80-87`).
- `last_error` показывается строкой без grouping, correlation и перехода к связанному user/subscription (`views/admin/jobs.php:17-35`).

**Какие операции требуют ручных действий**

- DevOps вручную читает flat file log, сопоставляет IDs и повторяет jobs по одному.
- Проверка Telegram/payment/SMTP выполняется внешними средствами или косвенно.

**Где отсутствует аналитика**

- Нет error budget, MTTR, failure rate по task/node/provider, queue age, retry success и saturation.

**Где отсутствует автоматизация**

- Нет alerting/escalation, auto-retry policy по типу ошибки, quarantine/DLQ, self-healing node и failover.

## 7. Финансовый специалист

### Journey F1 — увидеть все операции → сверить провайдера → оформить возврат → выгрузить отчёт

**Что уже можно сделать**

- Хранить base orders с provider/external ID/amount/currency/status/payload и paid timestamp (`database/schema.sql:256-279`).
- Принимать проверенные webhooks для пяти payable kinds (`PaymentService::findPayableByExternal/completePayable()` в `src/Payment/PaymentService.php:323-367`).
- Формировать данные чека ЮKassa с email, НДС и tax system (`YooKassaGateway::createPayment()` в `src/Payment/YooKassaGateway.php:19-83`).
- Смотреть base payments и renewals в `/admin/orders` (`src/Http/AdminController.php:1443-1453`; `views/admin/orders.php:2-3`).

**Чего не хватает**

- Единого ledger по `orders`, `subscription_renewal_orders`, `device_upgrade_orders`, `traffic_addon_orders`, `catalog_orders` нет. Все пять таблиц подтверждены в `database/schema.sql:256-279`, `731-845`, но admin payment page читает только две.
- Не найдены фильтры по датам/status/provider/currency/kind, итоги, pagination и CSV/XLSX export.
- В `orders.status` предусмотрено `refunded` (`database/schema.sql:264`), но route/controller/service возврата или chargeback handling не найден; единственное совпадение `withdrawal_refund` относится к возврату реферального баланса.
- Не найдены settlement/reconciliation, provider fee, net amount, refund amount/reason и accounting period.

**Где UX неудобен**

- Финансист видит часть операций в «Платежах», catalog отдельно, а add-ons — только в клиентском кабинете/таблицах.
- Таблица не даёт открыть карточку транзакции, provider payload, receipt status или связанный provisioning outcome.

**Какие операции требуют ручных действий**

- Сверка с ЮKassa/Crypto Pay и бухгалтерией выполняется вне системы.
- Возврат и chargeback требуют внешней операции и ручного отражения в БД/учёте.
- Месячный отчёт собирается вручную из нескольких таблиц.

**Где отсутствует аналитика**

- Dashboard undercounts revenue: только base+renewal RUB (`src/Http/AdminController.php:129-139`).
- Нет gross/net, fees, refunds, success rate, failed/canceled aging, provider/currency split, receipts status и deferred/referral liabilities.

**Где отсутствует автоматизация**

- Нет ежедневной reconciliation, автоматической фиксации refunds/chargebacks, выгрузки в бухгалтерию и отчёта расхождений.

### Journey F2 — контролировать комиссии и выплаты партнёрам

**Что уже можно сделать**

- Хранить commission ledger, balance transactions, payout account и withdrawals (`database/schema.sql:290-343`).
- Резервировать сумму при запросе и вручную отмечать выплату/отклонение (`ReferralService::requestWithdrawal/processWithdrawal()`; `views/admin/promotions.php:22-37`).

**Чего не хватает**

- Не найдены payout provider transaction ID, bank status, fee, payment purpose, statement period и документ партнёра.
- Нет общего отчёта «начислено / зарезервировано / выплачено / отклонено / доступное обязательство» по периоду.

**Где UX неудобен**

- Статус «Выплачено» устанавливается кнопкой после внешней операции и не подтверждается банковским событием (`src/Http/AdminController.php:1646-1679`).

**Какие операции требуют ручных действий**

- СБП-перевод, сверка телефона и факта выплаты выполняются вручную.

**Где отсутствует аналитика**

- Нет payout aging, partner profitability, outstanding liability, доли отклонений и стоимости привлечения с учётом выплат.

**Где отсутствует автоматизация**

- Нет payout batch, provider confirmation, statement и автоматического уведомления финансовой команды о просрочке.

## Приоритетные product gaps

Приоритеты ниже продуктовые, а не security severity:

- **P0** — текущий интерфейс может давать неверную управленческую картину или скрывать операционный сбой.
- **P1** — заметно ограничивает рост, выручку или масштабирование команды.
- **P2** — снижает эффективность и UX, но имеет рабочий обходной путь.
- **P3** — улучшение качества/полировки.

| ID | Приоритет | Gap | Роли | Доказательство | Результат закрытия |
|---|---|---|---|---|---|
| PG-001 | P0 | Неполная выручка dashboard | Владелец, финансы | `AdminController::dashboard()` суммирует только base+renewal RUB (`src/Http/AdminController.php:129-139`) | Точная gross revenue по всем payable kinds/currencies |
| PG-002 | P0 | Статические service health карточки и поверхностный `/health` | Владелец, DevOps | `views/admin/dashboard.php:48-56`; `SubscriptionController::health()` (`src/Http/SubscriptionController.php:171-175`) | Разделение `ok/warn/error/unknown`, timestamp и причина |
| PG-003 | P1 | Нет единого финансового ledger/reconciliation/export/refund flow | Финансы, admin, owner | `/admin/orders` читает 2 из 5 order tables (`src/Http/AdminController.php:1443-1453`) | Одна проверяемая финансовая картина и меньше ручной сверки |
| PG-004 | P1 | Рассчитанная dashboard analytics не отображается, product events отсутствуют | Owner, marketing, product | `src/Http/AdminController.php:143-161` против `views/admin/dashboard.php:25-56`; event tables не найдены | Воронка, retention, churn и решения по данным |
| PG-005 | P1 | Support queue без assignment/SLA/priority usage/CSAT | Support, owner | `tickets.priority` есть (`database/schema.sql:473`), но workflow не использует (`views/admin/tickets/*`) | Управляемая очередь и измеримый service level |
| PG-006 | P1 | Нет cron heartbeat, alerting и operational overview | DevOps, owner | cron выполняет задачи (`src/Http/CronController.php:31-48`), Logger только file (`src/Core/Logger.php:24-34`) | Быстрое обнаружение сбоев и снижение MTTR |
| PG-007 | P1 | Нет lifecycle automation, поведенческой сегментации и campaign conversion | Marketing, owner | audiences только `all/active/expired` (`src/Domain/BroadcastService.php:27-50`), deliveries без click/conversion (`database/schema.sql:630-644`) | Автоматизация роста и измеримый ROI |
| PG-008 | P1 | Нет recurring billing/auto-renewal/dunning | Client, owner, finance | payment gateways создают разовые платежи; recurring сущности/routes не найдены | Рост renewal rate и меньше ручных оплат |
| PG-009 | P1 | Нет capacity model, auto-placement и failover | DevOps, owner, client | `vpn_nodes` без capacity/region/weight (`database/schema.sql:163-179`), plan targets статические (`244-254`) | Предсказуемое масштабирование и устойчивость |
| PG-010 | P2 | Нет self-service change/pause/cancel plan | Client, support, admin | публичного route нет (`public/index.php:107-151`), changePlan только admin (`SubscriptionAdminService`) | Меньше обращений и прозрачный lifecycle тарифа |
| PG-011 | P2 | Audit log записывается, но недоступен в UI | Owner, admin | `AdminController::audit()` и `audit_log` есть; route/view отсутствуют | Контроль изменений без прямого доступа к БД |
| PG-012 | P2 | Ограниченные списки без pagination/saved filters | Admin, support, finance | users `LIMIT 500` (`src/Http/AdminController.php:836-849`), tickets `LIMIT 300` (`639-645`), orders `LIMIT 500` (`1446-1452`) | Масштабируемая ежедневная работа |
| PG-013 | P2 | Telegram-only expiry reminders и нет notification preferences | Client, marketing, support | `SubscriptionReminderService` выбирает только `telegram_id>0` и вызывает Telegram API (`src/Domain/SubscriptionReminderService.php:37-83`, `117-145`) | Доставка по email/Telegram и управление consent/preferences |
| PG-014 | P2 | Нет client activation analytics и paid-but-not-connected automation | Client, marketing, support | activity data есть (`vpn_connection_activity`), product event/funnel layer не найден | Снижение потерь после оплаты |
| PG-015 | P3 | Jobs page не видна в admin navigation | Admin, DevOps | route `public/index.php:214-215`; ссылки нет в `views/layouts/admin.php:80-135` | Быстрый доступ к сбоям очереди |

## Quick wins

### QW-01 — исправить достоверность dashboard

- Объединить RUB-выручку из пяти payable tables; отдельно показывать crypto amount по asset, не смешивая валюты.
- Вывести уже рассчитанные `analytics.period/registrations/average/peak/active_users/without_subscription/expired_users`.
- Заменить статические health labels на `unknown` до реальной проверки.
- Acceptance: итог dashboard за период совпадает с агрегатом unified ledger; отключённый provider/node никогда не отображается как `ok`.

### QW-02 — единый admin payment register v1

- Сделать SQL/DTO union пяти order tables с полями `kind`, `public_id`, `user`, `provider`, `amount`, `currency`, `status`, `paid_at`, `error`.
- Добавить фильтры date/provider/status/kind/currency, pagination и CSV export.
- Добавить переходы к client/subscription/ticket.
- Acceptance: каждая операция, видимая клиенту в `views/cabinet.php:183-189`, видна финансисту в одном admin register.

### QW-03 — operational truth

- Расширить `/health` до liveness/readiness: app, DB, writable storage, cron heartbeat, queue age; внешние зависимости возвращать отдельными `unknown/error` с timeout.
- Записывать `cron.last_started_at`, `cron.last_succeeded_at`, duration и last_error.
- Вывести failed jobs link в navigation и dashboard.
- Acceptance: остановленный cron и failed queue видны без чтения `app.log`.

### QW-04 — support queue v1

- Активировать существующий `priority`; добавить assignee, filters `status/priority/assignee/unread/age`, поиск и pagination.
- Показать в карточке краткий subscription/payment/connection context.
- Acceptance: оператор может получить «мои waiting_support, сначала high, затем oldest» одним URL.

### QW-05 — campaign safety и измеримость v1

- Добавить draft, preview/test-recipient, scheduled first send и clone.
- Для link buttons сохранять click redirect/event с `broadcast_id/button_id/user_id` там, где это допустимо продуктовой моделью.
- Acceptance: массовая отправка не начинается до явного подтверждения; campaign history показывает delivery и click counts.

### QW-06 — убрать мелкие масштабные UX-ловушки

- Исправить client operation count на реальные `COUNT(*)`, добавить «Показать ещё».
- Добавить jobs link и audit-log read-only page.
- Добавить pagination users/tickets/orders и сохранение filters в URL.
- Acceptance: ни одна подпись «всего» не строится из `LIMIT`-выборки.

## Medium features

### MF-01 — product events и базовая воронка

- Ввести `product_events` с минимизированным контекстом и идемпотентным event ID.
- Этапы: landing, registration start/verify, checkout, payment, provision, subscription view/import CTA, first connection, renewal, support.
- Построить funnel, time-to-first-connection, paid-but-unused и renewal cohorts.

### MF-02 — lifecycle notifications и preferences

- Email + Telegram templates для welcome, incomplete onboarding, expiry, payment failure и reactivation.
- Клиентские channel/topic preferences, quiet hours и history.
- Не отправлять маркетинговые сообщения по operational consent автоматически: бизнес-правила должны быть заданы отдельно.

### MF-03 — self-service subscription lifecycle

- Change plan, upgrade/downgrade preview, proration policy, pause/cancel-at-expiry и понятное последствие для add-ons.
- Guardrails для multi-node reprovisioning и rollback.

### MF-04 — support operations

- Assignment, SLA, category, priority, internal note, attachments, reopen reason и CSAT.
- Auto-context snapshot при создании тикета и escalation rules.

### MF-05 — finance operations

- Refund/partial refund/chargeback state machine, provider reference, reason и связь с provisioning/referral commission.
- Daily reconciliation, discrepancy queue и export profile для бухгалтерии.

### MF-06 — marketing segmentation и conversion

- Saved dynamic segments по plan/status/tenure/last activity/purchase/referral/source.
- Campaign → click → checkout → paid attribution и A/B variants.
- Triggered flows вместо только interval repeats.

### MF-07 — observability и incident workflow

- Structured logs, correlation IDs для order/webhook/job/subscription, metrics и alert destinations.
- Incident timeline, acknowledgement и runbook link в admin.

## Major features

### MAJ-01 — recurring billing и dunning

- Provider-supported saved payment method, consent, auto-renewal schedule, retries, grace period, уведомления и self-service disable.
- Отдельная финансовая модель recurring attempt/mandate/refund; не пытаться моделировать это только текущей таблицей `orders`.

### MAJ-02 — управленческая аналитика и unit economics

- Единая semantic layer/warehouse по acquisition, payments, subscription lifecycle, node cost, support и referrals.
- MRR/ARR, gross/net, ARPU, LTV, CAC, churn, cohort retention, margin по plan/node и forecast.

### MAJ-03 — node orchestration

- Region/capacity/weight/cost/health model, placement policy, drain, controlled migration, failover и capacity forecast.
- Сохранить предсказуемость multi-target: автоматизация должна иметь preview, audit и rollback.

### MAJ-04 — CRM/lifecycle automation

- Event-triggered journeys, multi-channel orchestration, holdout/A-B, suppression rules, consent и campaign attribution.

### MAJ-05 — release/restore reliability platform

- Preflight environment report, migration plan/dry-run, post-deploy smoke, DB-aware recovery strategy, scheduled restore drills и recovery evidence.

### MAJ-06 — payout/accounting integrations

- Payout batches с provider confirmation, partner statements, fee/tax fields и бухгалтерские integrations.

## Рекомендуемая последовательность

1. **Сначала достоверность:** PG-001, PG-002, PG-003, PG-006. Пока dashboard и финансы неполны, остальные продуктовые решения трудно измерять.
2. **Затем операционная масштабируемость:** PG-005, PG-011, PG-012, support/finance/DevOps quick wins.
3. **Затем instrumentation:** MF-01 и campaign conversion. События должны появиться до запуска сложной lifecycle automation.
4. **После данных — рост:** notifications, segmentation, self-service lifecycle, recurring billing.
5. **При росте нагрузки — orchestration:** capacity/failover и release/restore platform.

## Отсутствие информации

Для количественной приоритизации не хватает:

- фактических MAU/paid users, количества подписок на клиента и объёма order tables;
- доли оплат по RUB/crypto и по каждому payable kind;
- refund/chargeback и failed-payment статистики из провайдеров;
- conversion landing → registration → payment → first connection;
- renewal/churn и причины прекращения использования;
- объёма тикетов, состава support-команды и целевого SLA;
- числа узлов, capacity/cost/region и фактических incidents;
- требований бухгалтерии к формату выгрузки и payout-процессу;
- бизнес-решения о recurring payments, pause/cancel и proration;
- runtime/browser проверки responsive UI и accessibility.

Эти данные могут изменить порядок P1/P2, но не отменяют подтверждённые gaps достоверности dashboard, fragmented ledger, static health, отсутствующего support workflow и operational observability.

## Безопасная проверка следующего этапа

Только на локальном экземпляре с fake providers:

1. Запустить PHP 8.2 и `php tests/run.php`; зафиксировать фактический результат отдельно от статического анализа.
2. Поднять локальную SQLite test DB с seed/demo data для всех пяти payable kinds.
3. Пройти и снять screenshots основных flows: registration/first purchase, subscription connect, renewal, support, admin customer lookup, finance register, node failure, failed job.
4. Проверить mobile/desktop reflow, keyboard/focus, ошибки форм и empty/loading states. До этого accessibility и визуальная адаптивность остаются непроверенными.
5. Использовать только fake SMTP/Telegram/3X-UI/Crypto Pay/ЮKassa endpoints; не направлять активные тесты на внешние чужие серверы.

## Передать следующему этапу

1. Спроектировать unified payment DTO/ledger и проверить, какие типы операций должны входить в gross/net revenue.
2. Определить минимальный event taxonomy до разработки dashboards и lifecycle automation.
3. Согласовать бизнес-правила refunds, plan change, pause/cancel, recurring payments и referral commission reversal.
4. Определить support SLA/roles, чтобы поля assignment/priority/escalation не стали формальным UI без процесса.
5. Определить liveness/readiness/SLO и alert destinations для production, затем проектировать operational dashboard.
6. После появления PHP runtime провести отдельный visual UX/accessibility audit; текущий документ не заменяет browser evidence.
