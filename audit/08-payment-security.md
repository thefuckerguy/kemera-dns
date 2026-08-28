# 08. Финансовый security audit

Дата: 2026-08-26  
Пакет: `vpn-cabinet-aaPanel-v0.3.42`, версия из `VERSION`: `0.3.42`  
Область: `src/Payment/*`, связанные HTTP/Telegram-контроллеры, provisioning, promo/referral и платежные таблицы MySQL/SQLite.

## 1. Ограничения и методика

- README не использовался как доказательство реализации. Версия взята из `VERSION`; выводы получены из кода, маршрутов, схемы БД и UI.
- Файлы предыдущих этапов `/audit/01–07` не читались.
- Production-код и данные не изменялись. Создан только этот отчёт.
- Внешние платежные API и 3X-UI не тестировались. Проверялась официальная документация провайдеров, но запросы к merchant API не выполнялись.
- В среде отсутствует PHP: `zsh:1: command not found: php`. Поэтому `tests/run.php`, HTTP-тесты, реальные многопроцессные гонки и PHP lint не запускались.
- SQLite-схема загружена в `:memory:` через SQLite 3.51.0: `PRAGMA integrity_check = ok`; найдены все 11 ожидаемых платежных/связанных таблиц.
- Статически подтверждены маршруты, HMAC Crypto Pay, повторная проверка YooKassa, ownership-фильтры, уникальность webhook-событий и общий `client_max_body_size 52m` в поставляемом nginx-фрагменте.
- В `tests/run.php` есть проверки создания платежа, periods, referral ledger, traffic addon/reset, renew, promo и free flows (`tests/run.php:477–501,667–725,1017–1054,1137–1157,2298–2338`), но вызовов `acceptCryptoWebhook()`/`acceptYooKassaWebhook()` и тестов webhook concurrency/crash не найдено.

Классификация в отчёте:

- **Подтверждённая уязвимость** — есть конкретный достижимый кодовый путь и воздействие на доступность или финансовую целостность.
- **Потенциальный риск** — опасный кодовый путь есть, но итог зависит от не проверенного здесь внешнего сбоя, конфигурации или бизнес-правила.
- **Hardening** — усиление уже работающего контроля без доказанного обхода.
- **Отсутствие информации** — вывод нельзя сделать по текущему checkout.

## 2. Итог

Подтверждено 5 проблем:

| ID | Severity | Кратко |
|---|---|---|
| PAY-01 | Medium | Публичный YooKassa webhook позволяет неаутентифицированно инициировать дорогие GET-запросы к провайдеру и обработку тела до 52 МБ |
| PAY-02 | Medium | Преждевременное YooKassa-событие может навсегда поглотить будущий легитимный `payment.succeeded`/`payment.canceled` |
| PAY-03 | Medium | Аварийное завершение процесса оставляет вечный `webhook_events` claim и блокирует все повторы события |
| PAY-04 | Medium | Два оплаченных device addon могут дать только одно увеличение либо понизить уже увеличенный лимит |
| PAY-05 | Medium | Параллельная обработка двух оплаченных renew может начислить только один период |

Critical/High не подтверждены. Подмена клиентом суммы, валюты, провайдера или чужого заказа не подтверждена: основной checkout получает цену с сервера, ownership проверяется по `user_id`, Crypto Pay использует HMAC raw body, а YooKassa повторно запрашивает объект платежа.

## 3. Карта trust boundary и входов

| Граница | Недоверенные данные | Контроль и доказательство |
|---|---|---|
| Браузер → приложение | `planId`, `provider`, `period_key`, `subscriptionId`, `quantity`, `code` | POST-маршруты: `public/index.php:128–134`; сессия и CSRF: `WebController::checkout*`, `src/Http/WebController.php:485–575`; CSRF: `src/Core/Web.php:37–44` |
| Telegram → приложение | callback data с теми же ID/quantity/provider | Telegram webhook проверяет секрет до `BotService::handle()`: `src/Http/WebhookController.php:22–38`; payment callbacks: `src/Telegram/BotService.php:332–415` |
| Приложение → Crypto Pay | серверные amount/asset/payload/return URL, API token | `CryptoPayGateway::createInvoice()`, `src/Payment/CryptoPayGateway.php:17–46`; TLS включён по умолчанию: `src/Core/HttpClient.php:41–49` |
| Crypto Pay → публичный webhook | raw JSON и HMAC header | `/webhooks/cryptopay`: `public/index.php:143`; raw body/header: `WebhookController::cryptoPay()`, `src/Http/WebhookController.php:41–51`; HMAC: `CryptoPayGateway::verifyWebhook()`, `src/Payment/CryptoPayGateway.php:49–57` |
| Приложение → YooKassa | серверные amount/RUB/metadata/receipt, Basic Auth, idempotency key | `YooKassaGateway::createPayment()`, `src/Payment/YooKassaGateway.php:19–83` |
| YooKassa → публичный webhook | JSON без прикладной подписи | `/webhooks/yookassa`: `public/index.php:144`; handler: `src/Http/WebhookController.php:54–66`; server-side GET: `PaymentService::acceptYooKassaWebhook()`, `src/Payment/PaymentService.php:269–299` |
| Приложение → БД | заказы, event claims, ledger, entitlement state | `orders`: `database/schema.sql:256–279`; `webhook_events`: `576–584`; add-on/renew/catalog: `731–846`; referral ledger: `290–342` |
| Приложение → 3X-UI | создание/изменение доступа после оплаты | `ProvisioningService::provisionOrder()`, `src/Vpn/ProvisioningService.php:31–84`; лимиты/renew/reset: `SubscriptionAdminService`, `src/Vpn/SubscriptionAdminService.php:46–109` |
| Приложение → публичный курс СберБанка | JSON курса USD → массовое обновление crypto prices | `SberUsdtPricingService::refresh()/applyRate()`, `src/Payment/SberUsdtPricingService.php:27–101,158–190` |

Поставляемый nginx-фрагмент применяет общий `client_max_body_size 52m` ко всему `location /` и не содержит `limit_req` или отдельного allowlist для платежных webhook: `deploy/nginx-vpn-cabinet.conf:4–7`.

## 4. Фактические платежные потоки

### 4.1. Покупка тарифа

1. `POST /checkout/{planId}/{provider}` → `WebController::checkout()` (`public/index.php:128`, `src/Http/WebController.php:485–500`).
2. `PaymentService::createOrder()` допускает только `cryptopay`, `yookassa`, `referral_balance`, `free`; активный тариф загружается по `plans.id` и `is_active=1`, срок — из активного `plan_periods`: `src/Payment/PaymentService.php:32–52,309–314`; `PlanPeriodService::resolve()`, `src/Payment/PlanPeriodService.php:31–48`.
3. Сервер сохраняет snapshot `user_id`, `plan_id`, `amount`, `currency`, `provider`, `idempotency_key` в `orders`, а выбранный срок — в `order_plan_periods`: `src/Payment/PaymentService.php:54–67`; схема `database/schema.sql:256–288`.
4. Crypto Pay получает `asset`, `amount`, `payload=orders.public_id`; YooKassa получает `amount=RUB`, `metadata.order_id/user_id/plan_id/payment_type` и `Idempotence-Key`: `src/Payment/CryptoPayGateway.php:23–40`; `src/Payment/YooKassaGateway.php:22–38,72–79`.
5. `external_id`, redirect URL и ответ провайдера сохраняются, заказ становится `pending`: `src/Payment/PaymentService.php:76–96`.
6. Redirect сам ничего не выдаёт. `/payment/success` только читает принадлежащий текущему пользователю `orders` и рендерит статус: `src/Http/WebController.php:577–587`; UI — `views/payment-success.php`.
7. После валидного webhook `markPaid()` блокирует заказ, разрешает переход только из `creating|pending`, ставит `paid`, идемпотентно пытается начислить referral commission и вызывает `ProvisioningService::provisionOrder()`: `src/Payment/PaymentService.php:388–416`.
8. Provisioning повторно требует `orders.status=paid`, под блокировкой заказа находит или создаёт единственную `subscriptions` по `source_order_id UNIQUE`, затем создаёт/проверяет `vpn_accesses`: `src/Vpn/ProvisioningService.php:31–84,423–469`; схема `database/schema.sql:345–366,400–418`.

### 4.2. Device addon

- Маршрут: `POST /cabinet/subscriptions/{subscriptionId}/devices/{provider}` → `WebController::checkoutDeviceUpgrade()`: `public/index.php:130`, `src/Http/WebController.php:503–514`.
- Ownership и активность: `WHERE s.id=? AND s.user_id=? AND s.status="active" AND s.expires_at>?`: `DeviceUpgradeService::create()`, `src/Payment/DeviceUpgradeService.php:30–36`.
- Цена берётся из `plans.device_price_*`, количество ограничивается 1–50, итоговый лимит — до 100; заказ хранится в `device_upgrade_orders`: `src/Payment/DeviceUpgradeService.php:24–60`; `database/schema.sql:731–750`.
- Оплаченный заказ вызывает `SubscriptionAdminService::updateLimits()`: `src/Payment/DeviceUpgradeService.php:97–118`.

### 4.3. Traffic addon и traffic reset

- Маршруты: `POST .../traffic/{provider}` и `POST .../traffic-reset/{provider}`: `public/index.php:131–132`; `src/Http/WebController.php:516–546`.
- Ownership, активность, feature flags и серверные цены проверяются в `TrafficAddonService::create()`: `src/Payment/TrafficAddonService.php:27–68`.
- `traffic_addon_orders` сохраняет `addon_type`, `quantity`, `unit_gb`, amount/currency; при первом complete подписка блокируется и локальный `traffic_gb` увеличивается атомарно, а `target_traffic_gb` сохраняется для повторов: `src/Payment/TrafficAddonService.php:70–112,122–171`; `database/schema.sql:752–776`.
- Reset вызывает `SubscriptionAdminService::resetTraffic()` на всех доступах; заказ становится `paid` только после успеха: `src/Payment/TrafficAddonService.php:155–171`; `src/Vpn/SubscriptionAdminService.php:80–109`.
- Автоматический reset — отдельный cron-контур с `subscription_traffic_reset_state`, не платеж: `src/Vpn/TrafficResetService.php:18–89`; `database/schema.sql:778–786`.

### 4.4. Renew

- Маршрут: `POST /cabinet/subscriptions/{subscriptionId}/renew/{provider}`: `public/index.php:129`; `src/Http/WebController.php:548–562`.
- Сервис разрешает только принадлежащую пользователю `active|expired` подписку активного тарифа; срок и цена берутся из `plan_periods(period_type=renewal)`: `src/Payment/SubscriptionRenewalService.php:25–57`.
- Snapshot хранится в `subscription_renewal_orders`: `duration_days`, amount/currency/provider, позже `target_expires_at`: `src/Payment/SubscriptionRenewalService.php:59–111,198–252`; `database/schema.sql:788–811`.

### 4.5. Catalog

- Маршрут: `POST /cabinet/catalog/{code}/{provider}`: `public/index.php:133`; `src/Http/WebController.php:564–575`.
- Активный product и цена выбираются сервером из `catalog_products`; заказ — `catalog_orders`: `CatalogService::createOrder()`, `src/Payment/CatalogService.php:69–116`; `database/schema.sql:813–846`.
- После оплаты создаётся support ticket, затем `catalog_orders.ticket_id/status=paid`: `CatalogService::complete()`, `src/Payment/CatalogService.php:131–164`. UI сообщает этот контракт: `views/cabinet.php:179–181`.

### 4.6. Бесплатные периоды и promo

- `is_free` является серверным флагом `plan_periods`; при free prices нормализуются в ноль: `PlanPeriodService::normalizePosted()`, `src/Payment/PlanPeriodService.php:67–126`; схема `database/schema.sql:145–160`.
- Free purchase требует `is_free=1`, блокирует пользователя, запрещает повторный paid/free заказ того же плана, создаёт synthetic paid `orders` и запускает provisioning: `PaymentService::createFreeOrder()`, `src/Payment/PaymentService.php:99–154`.
- Free renew блокирует подписку, проверяет прошлое/текущее бесплатное продление и применяет абсолютный `target_expires_at`: `SubscriptionRenewalService::createFree()`, `src/Payment/SubscriptionRenewalService.php:114–188`.
- Promo не уменьшает цену checkout. Это отдельная бесплатная выдача/продление: код и целевая подписка блокируются, ownership/plan проверяются, создаются synthetic paid `orders` и `promo_redemptions`: `PromoCodeService::redeem()`, `src/Domain/PromoCodeService.php:103–199`; таблицы `database/schema.sql:670–697`.

### 4.7. Referral balance и commission

- Оплата с баланса доступна только для обычного purchase и рублёвой цены. Профиль блокируется; amount списывается и ledger-запись `purchase` создаётся в той же транзакции: `PaymentService::createReferralBalanceOrder()`, `src/Payment/PaymentService.php:157–229`; `referral_balance_transactions`: `database/schema.sql:330–342`.
- Commission вызывается только для основной таблицы `orders`, только для RUB, не для `referral_balance`; сумма — `orders.amount × текущий commission_percent`, идемпотентность обеспечена `referral_commissions.order_id PRIMARY KEY`: `ReferralService::creditPaidOrder()`, `src/Domain/ReferralService.php:66–135`; `database/schema.sql:290–304`.
- Renew, device/traffic addon и catalog не вызывают `creditPaidOrder()`. Crypto-order исключается условием `currency=RUB`. Явного требования начислять комиссию на эти типы покупок в коде нет — это отмечено как отсутствие информации, а не уязвимость.

## 5. Положительные security controls

1. **Клиент не задаёт цену или валюту.** Все суммы вычисляются из `plans`, `plan_periods`, `catalog_products` и server-side quantity: `PaymentService.php:37–52`; `DeviceUpgradeService.php:29–54`; `TrafficAddonService.php:35–75`; `SubscriptionRenewalService.php:30–57`; `CatalogService.php:69–85`.
2. **Provider allowlist.** Неизвестные значения отклоняются во всех create-сервисах: `PaymentService.php:34–35`; `DeviceUpgradeService.php:26–27`; `TrafficAddonService.php:29–33`; `SubscriptionRenewalService.php:27–28`; `CatalogService.php:71–72`.
3. **Ownership.** Device/traffic/renew ищут `subscription_id` вместе с `user_id`; catalog/base order всегда создаются для `Auth::requireUser()`/Telegram user. Web redirect status также фильтрует `o.user_id`: `WebController.php:485–587`.
4. **Crypto Pay HMAC.** Подпись вычисляется по исходному raw body, ключ — бинарный SHA-256 API token, сравнение — `hash_equals`: `CryptoPayGateway.php:49–57`. Это соответствует [официальному алгоритму Crypto Pay](https://help.send.tg/en/articles/10279948-crypto-pay-api).
5. **Crypto Pay binding.** Проверяются provider external ID, `status=paid`, asset (когда поле присутствует), amount и payload (когда непустой): `PaymentService.php:232–267`.
6. **YooKassa server-side verification.** После notification выполняется авторизованный GET `/payments/{id}`, затем проверяются `metadata.order_id`, RUB, amount, `status=succeeded` и `paid=true`: `YooKassaGateway.php:86–93`; `PaymentService.php:269–299`. Это соответствует рекомендации [проверять актуальный статус объекта](https://yookassa.ru/developers/using-api/webhooks).
7. **YooKassa creation idempotency.** Уникальный server-side key передаётся в `Idempotence-Key`: `PaymentService.php:54–62`; `YooKassaGateway.php:72–79`.
8. **Return URL не является доказательством оплаты.** Он только отображает локальный order status: `WebController.php:577–587`.
9. **Защита от обычного duplicate webhook.** `webhook_events(provider,event_key)` уникален; доменные строки блокируются, `paid` повторно не применяется: `PaymentService.php:388–439`; `database/schema.sql:576–584`.
10. **Traffic addon реализован лучше остальных add-on.** Локальный entitlement и `target_traffic_gb` фиксируются под блокировкой подписки, поэтому повтор того же заказа не добавляет трафик дважды: `TrafficAddonService.php:122–171`.
11. **Referral ledger идемпотентен.** Комиссия, баланс и ledger находятся в одной транзакции, а duplicate ограничен PK `order_id`: `ReferralService.php:102–135`; `database/schema.sql:290–304`.

## 6. Подтверждённые уязвимости

### PAY-01 — Неаутентифицированная ресурсная нагрузка через YooKassa webhook

- **Severity:** Medium
- **CWE:** CWE-400 — Uncontrolled Resource Consumption
- **OWASP:** OWASP API Security Top 10 2023 — API4: Unrestricted Resource Consumption; OWASP Top 10 2021 — A04: Insecure Design
- **Затронутые файлы:**
  - `public/index.php:144` — публичный маршрут;
  - `src/Http/WebhookController.php:54–66` — чтение и JSON decode всего body без лимита/аутентификации;
  - `src/Payment/PaymentService.php:269–299` — любой допустимый event и непустой external ID запускают claim и provider GET;
  - `src/Payment/YooKassaGateway.php:86–93` — синхронный Basic-auth GET к YooKassa;
  - `src/Core/HttpClient.php:41–49,73–80` — блокирующий HTTP timeout до 20 секунд;
  - `deploy/nginx-vpn-cabinet.conf:4–7` — до 52 МБ на любой запрос, без `limit_req`/allowlist.
- **Условия эксплуатации:** атакующий имеет сетевой доступ к `/webhooks/yookassa`. Знание настоящего payment ID не требуется: достаточно отправлять уникальные `object.id` длины, помещающейся в `event_key`, и `event=payment.succeeded|payment.canceled`. Для memory pressure можно дополнить JSON крупными полями до nginx-лимита.
- **Последствия:** расход PHP workers, памяти и DB insert/delete; большое число авторизованных GET к YooKassa; исчерпание provider/API rate limits; задержка или недоступность легитимных webhook и checkout.
- **Доказательство из кода:** `acceptYooKassaWebhook()` сначала принимает ID из недоверенного body (`PaymentService.php:271–278`), затем без проверки источника вызывает `$this->yooKassa->getPayment($externalId)` (`282`) и только после этого ищет локальный заказ (`283`). Для случайного ID дорогой внешний запрос всё равно выполняется.
- **Безопасная проверка:** только на локальном экземпляре внедрить fake `HttpClient`, считающий вызовы и сразу возвращающий 404. Отправить, например, 100 небольших notification с уникальными fake UUID на локальный `/webhooks/yookassa`; подтвердить 100 outbound-attempts в fake и отсутствие необходимости иметь локальный order. Отдельно проверить локальный reverse proxy с телом чуть выше целевого лимита, не обращаясь к YooKassa.
- **Исправление:**
  1. На edge выделить exact location `/webhooks/yookassa`: небольшой body limit (например, 64 КБ), rate limit, timeout и актуальный allowlist сетей YooKassa с корректной обработкой trusted proxy.
  2. До provider GET проверять `type=notification`, UUID/длину ID, допустимую структуру и наличие локального `(provider,external_id)` заказа. Server-side GET выполнять только для известного заказа.
  3. Сохранить server-side GET как основной контроль подлинности; IP allowlist использовать как ранний фильтр, а не замену проверки статуса.
- **Regression test:** локальный integration test с fake YooKassa должен доказать, что random/unknown ID, oversized body и превышение rate limit не вызывают `getPayment()`, а известный ID вызывает ровно один GET и проходит обычную validation.

### PAY-02 — Преждевременное YooKassa-событие поглощает будущий финальный webhook

- **Severity:** Medium
- **CWE:** CWE-345 — Insufficient Verification of Data Authenticity; дополнительно CWE-841 — Improper Enforcement of Behavioral Workflow
- **OWASP:** OWASP Top 10 2021 — A04: Insecure Design
- **Затронутые файлы:**
  - `src/Payment/PaymentService.php:269–299,418–439`;
  - `database/schema.sql:576–584` и зеркальная `database/schema.sqlite.sql:576–584`;
  - `src/Http/WebhookController.php:54–66`.
- **Условия эксплуатации:** атакующий знает YooKassa payment ID существующего `pending` заказа и раньше провайдера отправляет `event=payment.succeeded` либо `payment.canceled`. ID может быть известен самому плательщику из provider-side payment flow либо утечь из логов/URL/поддержки; перебор UUID не считается реалистичным условием.
- **Последствия:** valid server-side GET возвращает текущий `pending`/другой не соответствующий event статус, доменная операция не выполняется, но event навсегда помечается `processed_at`. Поздний настоящий webhook с тем же ключом игнорируется. Результат — оплаченный, но не выданный тариф/add-on/renew/catalog либо незафиксированная отмена.
- **Доказательство из кода:** event claim создаётся по `event:externalId` до GET (`PaymentService.php:277–282`). Complete/cancel выполняются только при совпавшем финальном статусе (`290–294`), однако `completeWebhook()` вызывается безусловно (`295`). Повтор возвращает `false` из `claimWebhook()` на unique violation (`418–427`).
- **Безопасная проверка:** в локальной SQLite БД создать pending order с fake external ID. Fake YooKassa на первый GET возвращает `status=pending`, затем `status=succeeded, paid=true`. Первый forged `payment.succeeded` должен оставить order pending, но текущий код поставит `webhook_events.processed_at`; второй легитимный event будет проигнорирован. Внешний API не использовать.
- **Исправление:** считать event обработанным только когда remote object подтверждает именно заявленный финальный переход. Для `payment.succeeded` требовать `status=succeeded && paid=true`; для `payment.canceled` — `status=canceled`. Любое несовпадение должно завершаться ошибкой/удалением claim либо отдельным retryable state, но не `processed_at`. Дополнительно сверять remote `id` и локальный provider.
- **Regression test:** четыре пары `notification event × remote status` должны доказать: совпавшие final states завершаются один раз; `succeeded/pending`, `succeeded/canceled`, `canceled/pending`, `canceled/succeeded` не закрывают event key и не мешают последующему корректному webhook.

### PAY-03 — Незавершённый webhook claim не имеет lease/recovery

- **Severity:** Medium
- **CWE:** CWE-703 — Improper Check or Handling of Exceptional Conditions
- **OWASP:** OWASP Top 10 2021 — A04: Insecure Design
- **Затронутые файлы:**
  - `src/Payment/PaymentService.php:418–439`;
  - `database/schema.sql:576–584` и `database/schema.sqlite.sql:576–584`;
  - все downstream complete: `PaymentService.php:349–416`, `DeviceUpgradeService.php:97–118`, `TrafficAddonService.php:122–171`, `SubscriptionRenewalService.php:198–252`, `CatalogService.php:131–164`.
- **Условия эксплуатации:** PHP worker завершается между autocommit INSERT в `webhook_events` и `completeWebhook()`/catch `releaseWebhook()` — timeout, OOM, SIGKILL, restart, crash процесса или потеря соединения. PAY-01 увеличивает практическую вероятность resource exhaustion для YooKassa.
- **Последствия:** строка остаётся с `processed_at IS NULL`, но любой повтор получает duplicate `23000` и возвращает `false`. Оплата/выдача может остаться незавершённой навсегда без ручного вмешательства; provider retries не помогают.
- **Доказательство из кода:** `claimWebhook()` различает только успешный INSERT и любой unique conflict (`PaymentService.php:418–429`), но не проверяет `processed_at`, возраст или владельца claim. `releaseWebhook()` вызывается только из catch PHP (`263–265`, `296–298`) и не сработает при аварийном завершении процесса. Схема хранит только `processed_at/created_at`, без lease, attempts или status (`database/schema.sql:576–584`).
- **Безопасная проверка:** локально заранее вставить `webhook_events(provider,event_key,payload,processed_at=NULL)`, затем повторить соответствующий event через сервис с fake provider. Текущий код должен вернуть без provider/domain обработки. Дополнительный subprocess test может завершить локальный worker после claim и подтвердить тот же результат после перезапуска.
- **Исправление:** реализовать state machine `processing|processed|failed` с `locked_at`, attempts и lease. Duplicate с `processed` игнорировать; свежий `processing` не выполнять параллельно; просроченный `processing` атомарно reclaim. Альтернатива — транзакционный inbox/outbox: durable event сохраняется, отдельный worker идемпотентно выполняет domain action и имеет retry/dead-letter.
- **Regression test:** crash-after-claim → повтор после lease должен завершить payment ровно один раз; одновременный повтор до истечения lease не должен запускать вторую обработку; `processed` event всегда no-op.

### PAY-04 — Lost update для оплаченных device addon

- **Severity:** Medium
- **CWE:** CWE-362 — Concurrent Execution Using Shared Resource with Improper Synchronization
- **OWASP:** OWASP Top 10 2021 — A04: Insecure Design
- **Затронутые файлы:**
  - `src/Payment/DeviceUpgradeService.php:24–60,97–118`;
  - `src/Vpn/SubscriptionAdminService.php:63–71`;
  - `database/schema.sql:731–750` и `database/schema.sqlite.sql:731–750`.
- **Условия эксплуатации:** один пользователь создаёт два заказа расширения одной подписки до завершения первого и оплачивает оба; либо после создания pending заказа лимит увеличивается другой оплаченной/административной операцией.
- **Последствия:** два платежа могут дать одно увеличение. Старый pending order способен понизить более новый лимит до сохранённого `target_limit`. Возникают переплата, потеря оплаченного entitlement и расхождение локального/3X-UI состояния.
- **Доказательство из кода:** target вычисляется при создании как `current device_limit + quantity` и сохраняется абсолютным (`DeviceUpgradeService.php:40–60`). Complete блокирует только строку конкретного заказа (`99–112`), затем без блокировки подписки устанавливает абсолютный `target_limit` (`116`) через обычный `UPDATE subscriptions SET device_limit=?` (`SubscriptionAdminService.php:63–70`). Два заказа, созданных при limit=3 и quantity=1, оба сохранят target=4; после двух complete итог останется 4, а не 5.
- **Безопасная проверка:** локальная SQLite БД и fake 3X-UI. При limit=3 создать два pending device orders `quantity=1`, завершить оба в разных соединениях либо последовательно. Ожидаемый безопасный итог — 5; текущий алгоритм даст 4. Второй тест: создать target=4, административно поставить 6, завершить старый заказ — текущий код даст 4.
- **Исправление:** при первом применении оплаченного заказа блокировать subscription row и вычислять `applied_target = min(100,current_limit + order.quantity)` внутри одной транзакции; сохранить этот applied target в заказе. Retry статуса `processing` должен повторять только remote sync к уже сохранённому target, не прибавлять quantity второй раз. Не применять target меньше текущего.
- **Regression test:** два разных оплаченных заказа суммируются; повтор одного заказа не суммируется; старый заказ не уменьшает текущий лимит; два concurrent complete дают тот же результат, что последовательные.

### PAY-05 — Lost update для параллельных оплаченных renew

- **Severity:** Medium
- **CWE:** CWE-362 — Concurrent Execution Using Shared Resource with Improper Synchronization
- **OWASP:** OWASP Top 10 2021 — A04: Insecure Design
- **Затронутые файлы:**
  - `src/Payment/SubscriptionRenewalService.php:198–252`;
  - `src/Vpn/SubscriptionAdminService.php:46–60,288–325`;
  - `database/schema.sql:788–811` и `database/schema.sqlite.sql:788–811`.
- **Условия эксплуатации:** два разных оплаченных renewal order одной подписки обрабатываются параллельно. Обычный duplicate одного external ID защищён event key; проблема относится к двум легитимным заказам.
- **Последствия:** оба заказа могут получить одинаковый `target_expires_at`, после чего оба станут `paid`, но срок увеличится только на один период. Клиент теряет часть оплаченного срока; локальный статус и бухгалтерия показывают два успешных платежа.
- **Доказательство из кода:** каждый complete под блокировкой подписки читает текущий expiry и рассчитывает target (`SubscriptionRenewalService.php:218–229`), но в транзакции обновляет только renewal order (`230–235`). Блокировка снимается до фактического `UPDATE subscriptions`, который позднее выполняет `SubscriptionAdminService::setExpiration()` (`240–252`; `SubscriptionAdminService.php:46–60`). Второй поток может прочитать старый expiry после commit первого потока, но до его `setExpiration()`, и рассчитать тот же target.
- **Безопасная проверка:** локальный test с двумя DB connections и barrier после commit `status=processing,target_expires_at` первого заказа, но до `setExpiration()`. В этот момент обработать второй заказ, затем разрешить оба sync. Оба orders станут paid, а expiry увеличится только на один `duration_days`.
- **Исправление:** изменение локального `subscriptions.expires_at` и расчёт target выполнять в той же транзакции и под той же subscription lock, что переводит конкретный renewal order в `processing`. Remote 3X-UI sync вынести в идемпотентный outbox/retry; при повторе использовать сохранённый target без повторного начисления.
- **Regression test:** два concurrent renewal по 30 дней увеличивают срок на 60 дней; duplicate одного заказа — только на 30; remote failure после локального commit повторяет sync, но не меняет target ещё раз.

## 7. Разбор обязательных атакующих сценариев

| Сценарий | Результат аудита | Доказательство/оговорка |
|---|---|---|
| Клиент передаёт другую стоимость | **Отклонено архитектурой.** В POST/callback нет доверенного amount; сервер берёт цену из БД | `PaymentService.php:37–52`; add-on/catalog services, раздел 5.1 |
| Клиент меняет `planId` | Можно выбрать другой активный публичный тариф до создания заказа, но нельзя перепривязать уже созданный payment к другому plan | `activePlan()` и snapshot `orders.plan_id`: `PaymentService.php:37–67`; Yoo metadata / Crypto payload проверяются |
| Клиент меняет `provider` | Неизвестный provider отклоняется; webhook ищет `(provider,external_id)` | allowlists во всех create; `PaymentService.php:324–346` |
| Webhook приходит дважды | Обычный повтор no-op через unique event и paid/status locks | `PaymentService.php:388–439`; исключение — PAY-03 crash claim |
| Webhook приходит одновременно | Один и тот же event key блокируется unique constraint; разные оплаченные orders могут конфликтовать на общем entitlement | PAY-04 и PAY-05; traffic addon использует subscription lock корректнее |
| Webhook для другого заказа | External ID сначала сопоставляется локальному order; Yoo требует exact `metadata.order_id`; Crypto сверяет payload, если он непустой | `PaymentService.php:248–261,282–289,324–346`; hardening: Crypto payload надо требовать всегда |
| Неправильная валюта/asset | Yoo требует RUB; Crypto сравнивает asset, если поле присутствует | `PaymentService.php:252–256,287–289` |
| Сумма отличается на округление | Crypto принимает разницу `<= 0.00000001`; Yoo — `<= 0.001`, сравнение сделано через float | `PaymentService.php:255–256,287–288`; для провайдерских 8/2 decimals обход не подтверждён, но рекомендованы decimal strings |
| Order уже canceled | Complete разрешает только `creating|pending`; canceled/failed/refunded не становятся paid | `PaymentService.php:390–403`; риск локальной преждевременной отмены — раздел 8 |
| Order уже paid | Повтор initial purchase не меняет статус; provisioning проверяет существующую subscription | `PaymentService.php:394–415`; `ProvisioningService.php:37–56` |
| API провайдера недоступен при создании | Order переводится в `failed`; неизвестный результат не reconciled | `PaymentService.php:76–94` и аналогичные add-on create; потенциальный риск RISK-PAY-01 |
| YooKassa API недоступен при webhook | Exception → event claim удаляется → provider retry может повторить | `PaymentService.php:281–299,437–439`; crash без catch — PAY-03 |
| Provisioning падает после оплаты | Gateway order остаётся paid; webhook получает 400 и claim удаляется, поэтому provider retry может повторить. Subscription имеет idempotent `source_order_id` | `PaymentService.php:388–439`; `ProvisioningService.php:31–84`; free/referral/promo отличаются — RISK-PAY-03 |
| Traffic addon повторён | Same order не увеличивает трафик повторно благодаря `target_traffic_gb` | `TrafficAddonService.php:124–171` |
| Device addon повторён | Same paid order no-op, но два разных orders теряют увеличение | `DeviceUpgradeService.php:97–118`; PAY-04 |
| Traffic reset повторён | Paid order no-op; при processing remote reset может быть повторён после failure, что допустимо как идемпотентная операция | `TrafficAddonService.php:122–171`; фактическая идемпотентность каждого 3X-UI API не проверена |
| Catalog webhook повторён | Paid/ticket-linked order no-op; crash между ticket create и link update может создать duplicate — потенциальный риск | `CatalogService.php:131–164` |
| Referral commission повторена | PK `order_id` и транзакция не дают двойного начисления | `ReferralService.php:102–135`; `database/schema.sql:290–304` |

## 8. Потенциальные риски

### RISK-PAY-01 — Неизвестный результат create-payment ошибочно считается окончательным failure

При любом exception после запроса к провайдеру заказ переводится в `failed`: `PaymentService.php:76–94`; `DeviceUpgradeService.php:70–85`; `TrafficAddonService.php:94–110`; `SubscriptionRenewalService.php:91–109`; `CatalogService.php:99–114`. Если провайдер принял запрос, но ответ потерян/вернулся HTTP 500, local `external_id` остаётся пустым, а будущий webhook не находится.

Для YooKassa это противоречит [официальной рекомендации для HTTP 500](https://yookassa.ru/developers/using-api/response-handling/recommendations): результат неизвестен, запрос следует повторять с теми же данными и тем же idempotency key либо сверять GET. Риск не отмечен подтверждённой уязвимостью, потому что реальный unknown-outcome не воспроизводился.

Рекомендация: состояние `creating_unknown`, retry тем же key/payload, reconciliation job; для Crypto Pay — поиск invoice по сохранённому `public_id`/payload через provider API до создания нового счёта.

### RISK-PAY-02 — Локальный cron отменяет pending initial order без provider-side проверки

`CronController::run()` ставит `orders.status=canceled` только по локальному `expires_at`: `src/Http/CronController.php:46–48`. Поздний валидный paid webhook будет отклонён `markPaid()` как недопустимый переход: `PaymentService.php:394–399`. При задержке webhook или оплате на границе срока возможен captured payment без provisioning.

Рекомендация: перед локальной отменой сверять final provider state; pending/unknown отправлять в reconciliation; не считать локальный TTL доказательством provider cancellation.

### RISK-PAY-03 — Для free/referral balance/promo нет автоматического retry после provisioning failure

- Free и referral balance ловят exception provisioning и только логируют: `PaymentService.php:147–151,219–225`.
- Free purchase уже `paid` и повтор запрещён; referral balance уже списан транзакционно.
- Promo сначала увеличивает `used_count`/создаёт redemption, а при failure ставит `status=error`; повтор блокируется существующим redemption: `PromoCodeService.php:112–199,257–272`.
- `JobWorker` умеет `provision_order` (`src/Queue/JobWorker.php:69–78`), но insert этого типа в production-коде не найден. Тест даже ожидает отсутствие job: `tests/run.php:1006`.
- Есть ручной admin retry по существующей subscription: `src/Http/AdminController.php:1969–1983`, но он не является автоматической компенсацией.

Рекомендация: durable outbox/job для каждого synthetic paid order и отдельный retry/reconcile UI; refund/restore referral balance только по явно определённой политике.

### RISK-PAY-04 — Ошибка referral commission поглощается без retry

`markPaid()` вызывает commission только когда сам впервые изменил order на paid; любой `Throwable` логируется и игнорируется: `PaymentService.php:405–410`. Следующий duplicate webhook получает `$changed=false`, поэтому commission больше не вызывается. Сам `ReferralService::creditPaidOrder()` идемпотентен и готов к retry (`ReferralService.php:102–135`), но retry/outbox отсутствует.

Последствие при DB deadlock/temporary failure — оплата и provisioning завершены, партнёрский баланс не начислен. Рекомендация: transactional outbox `credit_referral_order:{id}` с retries либо безопасно вызывать идемпотентное credit для каждого уже-paid event/reconciliation.

### RISK-PAY-05 — Неполный snapshot купленного продукта

- Initial order сохраняет plan ID/price/duration, но provisioning читает текущие `plans.device_limit`, `traffic_gb`, `show_keys` и текущие targets: `ProvisioningService.php:452–480`.
- Catalog order сохраняет только `product_code`/amount; webhook join читает текущее name/description/item_type: `CatalogService.php:119–128`.

Изменение тарифа или catalog product между созданием invoice и оплатой может изменить фактически выданный entitlement/товар при неизменной оплаченной сумме. Клиентский обход не доказан: условие требует административного/операционного изменения. Рекомендация: immutable order item snapshot (название, limits, traffic, targets/sku/description/version) и явная политика миграции pending orders.

### RISK-PAY-06 — Catalog ticket имеет crash-window дублирования

`CatalogService::complete()` допускает `status=processing`, затем вне транзакции создаёт ticket и только потом связывает его с order: `CatalogService.php:131–164`. Если ticket создан, а финальный UPDATE не выполнен, retry создаст второй ticket. Рекомендация: idempotency key/order ID в `tickets`, unique link или outbox с upsert.

### RISK-PAY-07 — Автоматический курс является единственной точкой ценовой целостности

`SberUsdtPricingService` принимает любой распознанный sell rate в широком диапазоне 10–1000 и сразу переписывает все plan/period/catalog crypto prices: `src/Payment/SberUsdtPricingService.php:47–90,158–190`. TLS включён, URL по умолчанию официальный (`config/app.php:72–80`), поэтому прямой обход не подтверждён. Однако нет лимита относительного изменения, second source или approval для аномального, но формально допустимого значения.

Кроме того, settings нового rate сохраняются до `applyRate()`. Если массовая DB-транзакция упадёт, settings уже содержат новый rate, а цены откатятся; следующий fresh-cache path может не повторить apply: `SberUsdtPricingService.php:76–101`. Рекомендация: anomaly threshold, two-phase apply/settings, alert и reconciliation hash/count.

## 9. Hardening-рекомендации

1. **Crypto Pay freshness:** проверять `request_date` в небольшом допустимом окне. Официальная документация называет это дополнительной защитой от устаревших данных: [Crypto Pay API](https://help.send.tg/en/articles/10279948-crypto-pay-api). Сейчас replay безопасен в основном за счёт domain idempotency, но freshness уменьшит нагрузку от утёкшего signed event.
2. **Crypto Pay fields:** требовать наличие и exact equality `asset` и `payload`, а не проверять их только когда они присутствуют/непусты: `PaymentService.php:252–260`.
3. **Crypto server-side reconciliation:** HMAC является достаточным доказательством целостности notification по модели провайдера; отдельный GET не обязателен для каждого webhook. Но scheduled `getInvoices` reconciliation полезен для потерянных response/webhook и не должен заменять HMAC.
4. **Decimal arithmetic:** сравнивать нормализованные decimal strings/minor units, не `(float)` и `abs()`. YooKassa — 2 decimal minor units, Crypto — scale конкретного asset/order. Текущие допуски (`1e-8`, `0.001`) не дали подтверждённого обхода, но усложняют формальную гарантию.
5. **Provider response validation:** при create проверять returned provider ID/status/amount/currency/metadata до сохранения redirect; payment URL разрешать только ожидаемым HTTPS-host провайдера либо не редиректить произвольный URL напрямую.
6. **Webhook inbox:** хранить status, attempts, locked_at, last_error, payload hash и ограниченный/redacted payload; добавить cleanup/retention и alert по stale processing.
7. **Reconciliation:** cron должен сверять `creating_unknown`, long `pending`, `processing`, paid-without-active-subscription, commission-without-ledger и paid catalog-without-ticket.
8. **Metrics/alerts:** количество signature failures, unknown IDs, Yoo GET failures, stale claims, mismatched amount/currency/metadata, paid/error subscriptions, processing add-ons/renewals и referral credit errors.
9. **Global external ID invariant:** provider IDs считаются глобально уникальными у провайдера, но они разнесены по пяти таблицам. Центральная `payment_attempts(provider,external_id UNIQUE,kind,local_id)` упростит binding и устранит неоднозначность межтабличного поиска.
10. **State transition constraints:** оформить допустимые переходы явной state machine и conditional update с проверкой affected rows; canceled/failed/refunded должны иметь отдельные reconciliation/refund правила.

## 10. Отсутствие информации

1. Неизвестно, установлен ли перед production nginx внешний CDN/WAF/rate limit/allowlist YooKassa. Поставляемый `deploy/nginx-vpn-cabinet.conf` таких controls не содержит; фактический production не проверялся.
2. Не проверены настройки webhook в кабинетах Crypto Pay/YooKassa, test/live mode, набор подписанных событий и история доставок.
3. Не проверены provider credentials, их ротация и scope. Секреты намеренно не читались и не выводились.
4. Не подтверждены runtime transaction isolation, PHP-FPM timeout/worker count, MySQL `max_allowed_packet` и поведение production proxy при 52 МБ body.
5. Не проверена реальная идемпотентность используемой версии 3X-UI для repeated provision/update/reset после частичного успеха.
6. В коде нет формализованной политики скидок. Promo реализован как бесплатная выдача/продление, а не изменение суммы checkout. Нельзя заключить, требуются ли процентные/фиксированные скидки.
7. Не определена бизнес-политика referral commission: только первый/каждый purchase, Crypto, renew, add-ons, catalog, refunded/chargeback. Код начисляет на каждый подходящий RUB order основной таблицы `orders`, но не на остальные типы.
8. Refund/chargeback/dispute reconciliation не обнаружен в текущем payment flow; `orders.status=refunded` есть в схеме, но scoped обработчик provider refund не найден. Требования и ручной процесс неизвестны.
9. Из-за отсутствия PHP не подтверждены реальные timing/concurrency характеристики и итог существующего `tests/run.php` в этом checkout.

## 11. Приоритет исправлений

1. **P0:** PAY-01 — ранний local-order filter, маленький body limit, rate limit и edge allowlist для YooKassa.
2. **P0:** PAY-02 — не закрывать event при несовпадении notification и server-side final state.
3. **P1:** PAY-03 — durable inbox/lease/retry вместо вечного unique claim.
4. **P1:** PAY-04 и PAY-05 — атомарное применение entitlement под subscription lock с idempotent remote outbox.
5. **P1:** reconciliation неизвестных create outcomes, pending/canceled и post-payment provisioning.
6. **P2:** retry referral commission, immutable product snapshots, catalog ticket idempotency, Sber rate anomaly controls.
7. **P2:** decimal/minor-unit hardening, Crypto freshness и строгие required fields.

## 12. Передать следующему этапу

Новых проблем вне платежного/финансового контура, требующих параллельного полного аудита другой области, не зафиксировано. Для отдельного этапа эксплуатации следует проверить production edge-конфигурацию и provider dashboards, но активное тестирование внешних серверов в этом этапе не выполнялось.

## 13. Проверки после исправления

Минимальный regression suite:

1. Crypto HMAC: valid raw body, altered body, wrong/missing signature, stale `request_date`, missing asset/payload.
2. Yoo auth: unknown ID не вызывает provider GET; oversized/rate-limited request отклоняется; known ID проходит GET.
3. Yoo event/state matrix и PAY-02 poison sequence.
4. Duplicate, concurrent duplicate, crash-after-claim и lease reclaim для обоих провайдеров.
5. Exact amount/currency/asset/metadata для каждой из пяти таблиц payable orders.
6. Два device orders и два renewal orders одной subscription — последовательный и concurrent варианты.
7. Traffic addon/reset duplicate и remote failure after local commit.
8. Provider create timeout/HTTP 500 → retry тем же idempotency key/reconciliation без второго invoice.
9. Payment succeeded сразу до/после local expiry/cron cancellation.
10. Provisioning failure для gateway/free/referral balance/promo → durable retry; отсутствие двойной выдачи/двойного списания.
11. Referral DB failure → eventual single commission и single ledger row.
12. Catalog crash после ticket create → один ticket.
13. Plan/catalog edit после invoice create → fulfillment по immutable snapshot или явно проверенная migration policy.

После появления PHP 8.2 тесты следует запускать только на локальной SQLite/MySQL БД и fake provider/3X-UI transports. Production и сторонние серверы для regression suite не использовать.
