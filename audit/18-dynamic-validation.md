# 18. Dynamic Security Validation

Дата проверки: 2026-08-26  
Проверенная версия: `0.3.42` (`VERSION`)  
Проверенный checkout: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`

## 1. Резюме

Динамическая проверка выполнена только на временной копии приложения с одноразовой SQLite-БД. Реальные Telegram, YooKassa, Crypto Pay, 3X-UI и production-домены не вызывались: все provider-side ответы были подменены in-process fake transport либо loopback-сервисом на `127.0.0.1`.

Локально воспроизведены наиболее существенные гипотезы об authentication pre-hijacking, отсутствии rate limit, fail-open/encoded-path RBAC, state change через `HEAD`, replay/claim webhook, stored SSRF, неограниченном HTTP response, самодекларируемом HWID, Telegram forum authorization, неподписанном update и неполном rollback. Ряд concurrency-гипотез не может быть корректно решён на SQLite: для них сохранён статус `NEEDS EXTERNAL ENVIRONMENT`, где под external environment понимается отдельный локальный MySQL/fault-injection/multi-worker стенд, а не чужой сервер или реальный provider.

Динамический статус не меняет исходную классификацию. Например, `CONFIRMED` у строки класса «потенциальный риск» означает только воспроизведение технической предпосылки; автоматически уязвимостью такая строка не объявляется.

## 2. Scope и достоверность

В качестве источника гипотез прочитаны только:

- `audit/04-authentication-security.md`;
- `audit/05-authorization-idor.md`;
- `audit/06-web-security.md`;
- `audit/07-database-business-logic.md`;
- `audit/08-payment-security.md`;
- `audit/09-3xui-security.md`;
- `audit/10-subscription-device-security.md`;
- `audit/11-telegram-security.md`;
- `audit/12-files-update-backup-security.md`;
- `audit/13-infrastructure-security.md`;
- `audit/14-crypto-secrets-privacy.md`;
- `audit/15-concurrency-reliability.md`;
- `audit/16-code-quality-supply-chain.md`.

`README` не использовался как доказательство реализации. `audit/17-test-gap-analysis.md` не читался. Случайный fuzzing и поиск новых exploit-классов не выполнялись.

### 2.1. Локальный контур

- временная копия: `/private/tmp/vpn-dynval.JSbAdi/app`;
- disposable DB: `/private/tmp/vpn-dynval.JSbAdi/app/storage/dynamic.sqlite`;
- PHP: временный macOS arm64 PHP CLI `8.2.31`, SHA-256 `01524db59cd72caf0ca2027d5e4ea9c9f679c70d3969e61677472f5f30ad60d7`;
- приложение: `127.0.0.1:18742`;
- SMTP sink: `127.0.0.1:18744`;
- отдельный installer-контур: `127.0.0.1:18746`;
- provider URLs в `.env`: loopback/fake values; реальные credentials отсутствовали.

### 2.2. Baseline

- lint: успешно проверены 114 PHP-файлов; единственное предупреждение — не влияющий на исполнение `use ZipArchive` в `bin/decrypt-backup.php:12`;
- штатный локальный runner: `OK: 193 tests`;
- локальный web health: HTTP 200;
- PHP session по умолчанию добавил `Cache-Control: no-store, no-cache, must-revalidate` к HTML-маршрутам с сессией;
- `post_max_size=8M`: запрос 93 641 744 bytes был остановлен PHP до приложения; запрос 2 097 152 bytes дошёл до webhook и получил обычный `404`, а не `413`.

Ограничение runtime: эта статическая сборка PHP фактически открывала `sqlite:` через PDO, но `extension_loaded('pdo_sqlite')` возвращал `false`. Поэтому CLI installer после записи секретов остановился на preflight `Не установлено расширение PHP: pdo_sqlite`. Это отдельное наблюдение для следующего этапа, а не подмена гипотезы `CQSC-01` о `fileinfo`.

### 2.3. Значения статусов

- `CONFIRMED` — ожидаемое небезопасное поведение воспроизведено локально;
- `NOT REPRODUCED` — минимальный локальный тест выполнен, но небезопасный результат не получен;
- `MITIGATED` — кодовая предпосылка есть, но локальный runtime/control фактически пресёк сценарий;
- `NEEDS EXTERNAL ENVIRONMENT` — требуется отдельный локальный MySQL, несколько host/process, fault injection или реалистичная provider semantics. Реальные внешние сервисы не требуются и не вызывались.

## 3. Выполненные динамические сценарии

| Test ID | Ожидаемое безопасное поведение | Минимальный тест | Фактический результат | Статус |
|---|---|---|---|---|
| DV-AUTH-01 | Telegram user не связывается с неподтверждённым email другого аккаунта | Создан email-registration record атакующего, затем Telegram user с тем же email подтвердил регистрацию | `email_accounts.user_id` переключён на Telegram user; attacker account получил привязку | CONFIRMED |
| DV-AUTH-02 | Login имеет общий limiter и 429 | 6 неверных user-login и 6 admin-login с одного loopback IP | Все 12 запросов вернули 302; `429` и `Retry-After` отсутствуют | CONFIRMED |
| DV-AUTH-03 | Reset/login ответы не различают существование аккаунта | Сравнены known/unknown reset и login paths | Reset вернул разные boolean/flash результаты; login timing на двух пробах отличался лишь на 76.1 ms | CONFIRMED для enumeration; NOT REPRODUCED для timing oracle |
| DV-AUTH-04 | OTP issuance имеет cooldown и атомарный throttle | Две регистрации на один email через local SMTP; 10 параллельных password-reset worker | Регистрация отправила 2 письма; password reset отправил 1 письмо и оставил 1 row | CONFIRMED для registration mail abuse; MITIGATED на SQLite для concurrent reset |
| DV-AUTH-05 | Recovery email change требует current password/recent auth | Вызван OTP email-change без current password | Email user изменён на synthetic attacker email | CONFIRMED |
| DV-AUTH-06 | Reset отзывает sessions и login tokens | Созданы session и magic token, затем выполнен reset | Старая session и старый token остались пригодны | CONFIRMED |
| DV-AUTH-07 | GET/HEAD не меняют auth state | `HEAD /auth/tg/{token}`, затем `/cabinet`, затем replay GET | HEAD аутентифицировал сессию и пометил token `used_at`; replay отклонён | CONFIRMED |
| DV-AUTHZ-01 | Operator без permission rows не получает секции | Login operator с пустой `admin_permissions` | `/admin/users/1` и `/admin/settings` вернули 200 | CONFIRMED |
| DV-AUTHZ-02 | Закодированный path не меняет permission mapping | `system`-only operator: canonical и `%2F` path | `/admin/users/1` → 403; `/admin%2Fusers/1` → 200 | CONFIRMED |
| DV-WEB-01 | HEAD не вызывает state-changing GET handler | Минимальный Router handler со счётчиком | `HEAD` вызвал GET handler один раз | CONFIRMED |
| DV-INFRA-01 | Forwarded headers принимаются только от trusted proxy | `TRUST_PROXY=true`, remote IP и synthetic XFF | `Web::ip()` вернул spoofed `203.0.113.77` | CONFIRMED |
| DV-INFRA-02 | Installer закрыт до explicit bootstrap authorization | Anonymous `GET /install` на fresh temp copy | HTTP 200 и установочная форма с CSRF; кнопка была disabled только из-за PHP preflight | CONFIRMED |
| DV-3XUI-01 | Node destination запрещает loopback/private IP | Сохранён synthetic node на `127.0.0.1`, вызван fake client | Fake transport получил loopback URL | CONFIRMED |
| DV-3XUI-02 | При смене endpoint старые credentials очищаются/перепривязываются | Node создан с synthetic token на `:18746`, затем URL сменён на `:18742` с пустым token | Новый `base_url` сохранён, старый token сохранился и расшифровался | CONFIRMED |
| DV-3XUI-03 | HTTP client обрывает oversized response | Loopback вернул 2 097 152 bytes | Body целиком оказался в памяти; delta около 2 113 536 bytes | CONFIRMED |
| DV-PAY-01 | Unknown YooKassa events ограничены до provider lookup | 5 неизвестных event ID через fake gateway | Выполнено 5 provider GET | CONFIRMED |
| DV-PAY-02 | Non-final event не закрывает idempotency key | Сначала synthetic pending event, затем final event того же key | `processed_at` поставлен после первого события; final event подавлен | CONFIRMED |
| DV-PAY-03 | Unfinished claim имеет lease/recovery | Вставлен stale `processed_at IS NULL`, затем повтор события | Повтор не обрабатывался, claim остался | CONFIRMED |
| DV-PAY-04 | Два оплаченных addon суммируются | Два order с `quantity=1` от исходного limit 1 | Итоговый limit 2 вместо 3 | CONFIRMED |
| DV-PAY-05 | Все Crypto Pay flows одинаково принимают documented URL variants | Fake ответ содержит только `mini_app_invoice_url` | Main/renewal code принимает поле; device/catalog пометили order `failed` | CONFIRMED как defect качества `CQSC-06` |
| DV-SUB-01 | Device ID привязан к доверенному client identity | Два произвольных `X-HWID` к одному bearer token | Оба приняты как разные устройства, слот исчерпан | CONFIRMED |
| DV-SUB-02 | Device identifier имеет малый application limit | Отправлен synthetic HWID длиной 8192 bytes | Значение принято; label только обрезан до 190 chars | CONFIRMED |
| DV-SUB-03 | Bearer link не даёт management capability | Anonymous view + CSRF, затем POST удаления device | Device удалён без user authentication | CONFIRMED |
| DV-SUB-04 | Raw keys/token не кешируются browser/proxy | GET `/s/{token}/view`, `/cabinet`, `/admin/settings` | PHP session добавил `no-store`; сценарий локально пресечён | MITIGATED |
| DV-SUB-05 | Saved remote subscription URL проходит destination policy | В DB сохранён loopback URL, fake transport вызвал `visibleLinks()` | Выполнен GET к сохранённому loopback URL | CONFIRMED |
| DV-TG-01 | Forum message требует разрешённого Telegram actor и scoped chat/topic | Один synthetic forum update отправлен дважды; два ticket с одинаковым topic ID | Созданы 2 operator message с `admin_id=NULL`; routing выбрал ticket только по topic ID | CONFIRMED |
| DV-BACKUP-01 | Settings backup не содержит bearer secrets и не сталкивается именами | Promo `DYN-SECRET-PROMO`; два backup в одну секунду | Promo попал в ZIP при `contains_secrets=false`; обе DB-record указывают один path | CONFIRMED |
| DV-BACKUP-02 | Full backup не создаёт plaintext в persistent backup dir | Parent process наблюдал directory во время `createFull()` | Видны `.sqlite`, `.inner.zip`, `.payload` в `storage/backups/system`; после success удалены | CONFIRMED |
| DV-BACKUP-03 | Decrypt CLI скрывает пароль и безопасно создаёт output | Запуск в PTY, затем normal output и symlink output | Пароль отобразился; output mode 0644; symlink target перезаписан ZIP | CONFIRMED |
| DV-UPDATE-01 | Update требует publisher signature | Self-authored unsigned ZIP с корректными hashes | `validateArchive()` принял version `0.3.43` | CONFIRMED |
| DV-UPDATE-02 | Лимит учитывает uncompressed bytes/ratio | ZIP 2432 bytes с entry 2 MiB | Archive принят | CONFIRMED |
| DV-UPDATE-03 | Rollback атомарно возвращает files и DB | Migration создала table, следующая SQL command упала | Files восстановлены, status `rolled_back`, table осталась | CONFIRMED |
| DV-UPDATE-04 | Builder не следует symlink | Symlink в staging указывал на marker вне tree | В ZIP попало содержимое внешнего marker | CONFIRMED |
| DV-CLI-01 | Installer создаёт `.env` owner-only | `.env` mode 0644, запуск installer под `umask 022` | APP_KEY/CRON_SECRET записаны, mode остался 0644 | CONFIRMED |
| DV-CRYPTO-01 | Runtime отвергает слабый APP_KEY | APP_KEY из одного byte, encrypt/decrypt synthetic value | Операция успешна | CONFIRMED как потенциальная предпосылка `PR-01` |
| DV-LOG-01 | Logger сообщает отказ и redacts secrets | Primary path сделан непригодным; затем synthetic secret logged | Ошибка записи подавлена; при доступном path secret записан без redaction | CONFIRMED |
| DV-DB-01 | Fresh и upgraded SQLite schema эквивалентны | Clean schema против последовательности migrations | `user_vpn_settings`: 0 в fresh, 1 после upgrade | CONFIRMED |
| DV-DOS-01 | Ticket history имеет pagination/limit | Вставлено 2000 synthetic messages, вызван `messages()` | Возвращены все 2003 rows одним массивом | CONFIRMED |
| DV-DOS-02 | Webhook body имеет application limit | 2 MiB body и 93.6 MiB body на loopback YooKassa route | 2 MiB дошли до app без 413; 93.6 MiB остановлены только PHP `post_max_size` | CONFIRMED для отсутствия app limit; MITIGATED для >8 MiB этим php.ini |
| DV-CQSC-01 | User-Agent version берётся из `VERSION` | Fake Sber transport сохранил header | Header `0.3.18`, файл `VERSION` — `0.3.42` | CONFIRMED |

## 4. Карточки подтверждённых проблем безопасности

Ниже повторены обязательные security-поля только для исходных security findings, которые динамика действительно подтвердила. Подтверждённые integrity/quality defects без security-классификации остаются в разделе 5.

### 4.1. Authentication и authorization

#### AUTH-01 — pre-hijacking

- **Severity / CWE / OWASP:** High; CWE-287; A07:2021.
- **Файлы и код:** `src/Domain/EmailAuthService.php`, `verifyRegistration()` (`75–116`), включая `email_accounts`; `src/Domain/UserService.php`, Telegram user create/update.
- **Маршруты / БД / UI:** `/register`, Telegram registration flow; `email_verification_codes`, `email_accounts`, `users`.
- **Условия:** атакующий начинает email-registration жертвы; позднее Telegram user предъявляет тот же неподтверждённый email.
- **Последствия:** привязка recovery/login email к другому user и захват account boundary.
- **Доказательство:** DV-AUTH-01: `verifyRegistration=1`, `email_accounts.user_id` стал Telegram user.
- **Безопасная проверка:** только synthetic users/email в disposable SQLite.
- **Исправление:** не связывать аккаунты по self-asserted email; подтверждать possession и обрабатывать collision отдельным authenticated merge flow.
- **Regression test:** pending registration атакующего + victim Telegram flow не должны менять owner `email_accounts`.

#### AUTH-02, AUTH-03, AUTH-04 — brute force, enumeration и OTP abuse

- **Severity / CWE / OWASP:** AUTH-02 Medium/CWE-307/A07; AUTH-03 Low/CWE-204/A07; AUTH-04 Medium/CWE-799/A04.
- **Файлы и код:** `src/Domain/EmailAuthService.php`, `login()` (`130–139`), `beginPasswordReset()` (`143–177`), OTP issuance (`366–400`); `src/Http/AdminController.php`, admin login; `src/Http/WebController.php`, auth forms.
- **Маршруты / БД:** `POST /login`, `POST /admin/login`, registration/reset endpoints; `email_verification_codes`.
- **Условия:** неаутентифицированный клиент повторяет login/registration/reset.
- **Последствия:** online guessing, account enumeration, email delivery abuse.
- **Доказательство:** DV-AUTH-02/03/04: 12 попыток без 429; known/unknown reset различимы; повтор registration отправил два письма. Параллельный password-reset race на SQLite не воспроизведён.
- **Безопасная проверка:** loopback IP и SMTP sink.
- **Исправление:** единый IP+account limiter, одинаковые ответы/работа для known/unknown, атомарный cooldown в БД.
- **Regression test:** N+1 login → 429; known/unknown одинаковы; параллельный OTP batch создаёт/отправляет не больше одного кода.

#### AUTH-05 — email change без re-authentication

- **Severity / CWE / OWASP:** Medium; CWE-620; A07:2021.
- **Файлы и код:** `src/Domain/EmailAuthService.php`, `verifyEmailChange()` (`281–319`); profile email routes/UI.
- **БД:** `email_verification_codes`, `email_accounts`.
- **Условия:** уже получена active user session; current password/recent auth отсутствуют.
- **Последствия:** session theft превращается в стойкую смену recovery credential.
- **Доказательство:** DV-AUTH-05 изменил email synthetic user без current password.
- **Безопасная проверка:** прямой service call с synthetic OTP.
- **Исправление:** current password или недавняя MFA/re-authentication перед issuance и verify.
- **Regression test:** valid OTP без re-auth возвращает отказ и не меняет `email_accounts.email`.

#### AUTH-06 / CSPR-05 — reset не отзывает session/token

- **Severity / CWE / OWASP:** Medium; CWE-613; A07:2021.
- **Файлы и код:** `src/Domain/EmailAuthService.php:208–216`; `src/Core/Auth.php:33–77`; `src/Domain/UserService.php:161–182`.
- **Маршруты / БД:** password reset, `/auth/tg/{token}`; PHP session, `login_tokens`.
- **Условия:** пароль сброшен после компрометации session или magic link.
- **Последствия:** прежний доступ продолжает работать.
- **Доказательство:** DV-AUTH-06 сохранил пригодными старую session и неиспользованный token.
- **Безопасная проверка:** synthetic session/token до reset, replay после reset.
- **Исправление:** session version/revocation timestamp и массовый revoke `login_tokens` в той же транзакции reset.
- **Regression test:** старые session и tokens после reset дают 401/redirect login.

#### AUTH-07 / WEB-02 — auth state меняется по GET/HEAD

- **Severity / CWE / OWASP:** AUTH-07 Medium/CWE-352/A01; WEB-02 Low/CWE-650/A04.
- **Файлы и код:** `src/Core/Router.php:27–33`; `src/Domain/UserService.php:174–180`; `public/index.php`, route `/auth/tg/{token}`.
- **Условия:** browser, crawler или prefetcher выполняет GET/HEAD bearer URL.
- **Последствия:** неожиданное потребление token и смена auth state.
- **Доказательство:** DV-AUTH-07: HEAD поставил auth cookie и `used_at`.
- **Безопасная проверка:** одноразовый synthetic token на loopback.
- **Исправление:** HEAD side-effect free; magic link открывает interstitial, завершение — POST с CSRF/explicit confirmation.
- **Regression test:** HEAD/GET не меняют session/`used_at`; только POST потребляет token.

#### AUTHZ-001 / WEB-01 — encoded slash bypass

- **Severity / CWE / OWASP:** High; CWE-863; A01:2021.
- **Файлы и код:** `public/index.php:22,83–105`; `src/Core/Router.php:27–33`.
- **Маршруты / UI:** `/admin/users/{id}` и `/admin%2Fusers/{id}`; user detail с subscriptions/payments/devices/keys/referrals.
- **Условия:** authenticated operator имеет `system`, но не `users`.
- **Последствия:** чтение/вызов административной секции вне разрешения.
- **Доказательство:** DV-AUTHZ-02: canonical path 403, encoded path 200.
- **Безопасная проверка:** synthetic operator и temp DB.
- **Исправление:** один раз canonicalize path до permission mapping и routing; отвергать encoded separators/double decoding.
- **Regression test:** matrix canonical/encoded/double-encoded paths всегда применяет одну секцию и одинаковый 403.

#### AUTHZ-002 — fail-open operator RBAC

- **Severity / CWE / OWASP:** High; CWE-862; A01:2021.
- **Файлы и код:** `public/index.php`, admin section middleware; `admin_permissions` lookup.
- **Маршруты / UI:** `/admin/users/1`, `/admin/settings`.
- **Условия:** active operator существует без permission rows.
- **Последствия:** доступ к секциям по умолчанию, включая данные клиентов и system UI.
- **Доказательство:** DV-AUTHZ-01 вернул 200 для обеих страниц.
- **Безопасная проверка:** новый operator без rows в disposable DB.
- **Исправление:** fail closed; owner — единственное явное исключение; permission provisioning атомарно с созданием staff.
- **Regression test:** operator без permissions получает 403 на каждую секцию.

### 4.2. Payments, 3X-UI и subscriptions

#### PAY-01 — unauthenticated YooKassa resource amplification

- **Severity / CWE / OWASP:** Medium; CWE-400; API4:2023/A04:2021.
- **Файлы и код:** `src/Payment/PaymentService.php`, YooKassa webhook path и provider lookup; `public/index.php`, webhook route.
- **Маршрут / БД:** `/webhook/yookassa`; `webhook_events`, payment order tables.
- **Условия:** attacker отправляет много неизвестных event IDs.
- **Последствия:** один входящий запрос порождает дорогой outbound provider lookup.
- **Доказательство:** DV-PAY-01: 5 events → 5 fake provider GET.
- **Безопасная проверка:** fake YooKassa gateway, без сети.
- **Исправление:** ingress limiter/body limit, дешёвая schema validation, bounded queue и provider lookup budget.
- **Regression test:** burst unknown IDs ограничивается и не создаёт более допустимого числа fake calls.

#### PAY-02 — non-final event поглощает final webhook

- **Severity / CWE / OWASP:** Medium; CWE-345/CWE-841; A04:2021.
- **Файлы и код:** `src/Payment/PaymentService.php:418–439`.
- **Маршрут / БД:** `/webhook/yookassa`; `webhook_events.processed_at`.
- **Условия:** pending/нефинальное событие приходит раньше финального с тем же key.
- **Последствия:** оплаченный order может не перейти в paid/fulfilled.
- **Доказательство:** DV-PAY-02: `processed_at` выставлен первым событием; final replay подавлен.
- **Безопасная проверка:** два synthetic payload одного event key через fake provider.
- **Исправление:** отделить received/verified/finalized states; завершать idempotency только после terminal handling.
- **Regression test:** pending → succeeded одного key обязательно выполняет final transition один раз.

#### PAY-03 — stale unfinished webhook claim

- **Severity / CWE / OWASP:** Medium; CWE-703; A04:2021.
- **Файлы и код:** `src/Payment/PaymentService.php:418–439`.
- **БД:** `webhook_events`.
- **Условия:** worker падает после claim до `processed_at`/cleanup.
- **Последствия:** последующие valid events постоянно подавляются.
- **Доказательство:** DV-PAY-03: stale row не обработан и не восстановлен.
- **Безопасная проверка:** preinsert unprocessed claim, затем replay.
- **Исправление:** lease owner/expiry, retry count и stale recovery.
- **Regression test:** просроченный claim безопасно перехватывается и завершается один раз.

#### PAY-04 / DB-BL-01 / PAY-01 из этапа 15 — lost update paid device addon

- **Severity / CWE / OWASP:** Medium в этапах 07/08, High в этапе 15; CWE-362; A04:2021.
- **Файлы и код:** `src/Payment/DeviceUpgradeService.php:24–76,97–118`; `src/Vpn/SubscriptionAdminService.php`, `updateLimits()`.
- **БД:** `device_upgrade_orders.target_limit`, `subscriptions.device_limit`.
- **Условия:** два оплаченных addon созданы от одного исходного limit и завершаются оба.
- **Последствия:** одна оплаченная прибавка теряется.
- **Доказательство:** DV-PAY-04: 1 + 1 + 1 завершилось значением 2.
- **Безопасная проверка:** два synthetic paid orders, fake remote sync.
- **Исправление:** атомарное increment/ledger entitlement вместо absolute stale target.
- **Regression test:** два order quantity=1 всегда дают исходный limit +2 при любом порядке.

#### 3XUI-01 / SUB PR-05 — stored SSRF

- **Severity / CWE / OWASP:** High; CWE-918; A10:2021.
- **Файлы и код:** `src/Http/AdminController.php:472–540`; `src/Vpn/ThreeXUiClient.php:725–802`; `src/Vpn/SubscriptionService.php:245–272`.
- **Маршруты / БД:** admin node save/test; public subscription fetch; `vpn_nodes.base_url`, `vpn_accesses.remote_subscription_url`.
- **Условия:** privileged config или ранее сохранённый URL указывает на loopback/private destination.
- **Последствия:** server-side requests во внутреннюю сеть/metadata/local services.
- **Доказательство:** DV-3XUI-01 и DV-SUB-05 доставили loopback URLs fake transport.
- **Безопасная проверка:** только `127.0.0.1` marker endpoint.
- **Исправление:** scheme/port allowlist, DNS+resolved-IP denylist до соединения и после redirect, revalidation при каждом connect.
- **Regression test:** loopback, RFC1918, link-local, IPv6-local, redirect и rebinding corpus блокируются.

#### 3XUI-02 — credentials retained after endpoint change

- **Severity / CWE / OWASP:** High; CWE-522/CWE-319/CWE-295; A02:2021.
- **Файлы и код:** `src/Http/AdminController.php:496–527`; `src/Vpn/ThreeXUiClient.php:745–802`.
- **Маршрут / БД:** `POST /admin/nodes/{id}`; encrypted credential columns `vpn_nodes`.
- **Условия:** endpoint меняется, credential fields отправлены пустыми.
- **Последствия:** старый secret будет использоваться против нового endpoint; при HTTP/TLS downgrade возможна утечка.
- **Доказательство:** DV-3XUI-02: `base_url` изменён, `synthetic-3xui-token` сохранён и расшифровался.
- **Безопасная проверка:** оба endpoint — loopback, token synthetic.
- **Исправление:** при смене authority очищать credentials либо требовать явное повторное подтверждение; запрещать downgrade.
- **Regression test:** смена host/scheme без re-entry оставляет node disabled и credential columns NULL.

#### 3XUI-03 / DOS-02 — unbounded HTTP response

- **Severity / CWE / OWASP:** Medium; CWE-400; A04:2021/API4:2023.
- **Файлы и код:** `src/Core/HttpClient.php:15–77`.
- **Условия:** configured/upstream endpoint возвращает большой body.
- **Последствия:** memory exhaustion worker/cron.
- **Доказательство:** DV-3XUI-03 полностью буферизовал 2 MiB.
- **Безопасная проверка:** local response generator.
- **Исправление:** streaming write callback, hard byte cap per use case и abort после cap.
- **Regression test:** response cap+1 прекращается с controlled exception и bounded memory.

#### SUB-01 — self-declared HWID

- **Severity / CWE / OWASP:** Medium; CWE-290/CWE-345; A04:2021.
- **Файлы и код:** `src/Http/SubscriptionController.php`; `src/Vpn/SubscriptionService.php`, device registration/lookup.
- **Маршруты / БД:** `GET /s/{token}` с `X-HWID`; `subscription_devices`.
- **Условия:** bearer holder выбирает произвольный header value.
- **Последствия:** обход идентичности устройства и искусственное исчерпание limit.
- **Доказательство:** DV-SUB-01 создал два устройства произвольными IDs.
- **Безопасная проверка:** synthetic bearer и headers.
- **Исправление:** не считать self-asserted header доказательством устройства; использовать signed client credential/activation.
- **Regression test:** произвольная смена header не создаёт новый trusted slot.

#### SUB-02 — bearer token управляет устройствами

- **Severity / CWE / OWASP:** Medium; CWE-863; A01:2021.
- **Файлы и код:** `src/Http/SubscriptionController.php:71–168`; public routes in `public/index.php`.
- **Маршруты / БД / UI:** `/s/{token}/view`, `POST /s/{token}/devices/{id}/delete`; `subscription_devices`.
- **Условия:** известен subscription bearer token; user login не требуется.
- **Последствия:** удаление device records и нарушение доступа владельца.
- **Доказательство:** DV-SUB-03 удалил device с bearer+CSRF, без user auth.
- **Безопасная проверка:** disposable device.
- **Исправление:** отдельный management credential или authenticated owner session; raw config token read-only.
- **Regression test:** anonymous bearer POST получает 401/403 и не меняет row.

#### SUB-03 / PRIV-01 — plaintext subscription credentials и raw HWID

- **Severity / CWE / OWASP:** SUB-03 Medium/CWE-312/A02; PRIV-01 Low/CWE-312/A02.
- **Файлы и код:** `src/Vpn/SubscriptionService.php:168–233,245–272`; subscription cache and device persistence.
- **БД / cache / UI:** `subscriptions.subscription_token`, `vpn_accesses.raw_links`, `subscription_devices.device_label`; `storage/cache/subscription-*.txt`, `/view`.
- **Условия:** read access к DB/cache/admin UI либо backup.
- **Последствия:** повторное использование bearer/raw VPN keys и раскрытие client identifier.
- **Доказательство:** DV-SUB-01 подтвердил raw link в DB/cache и raw synthetic HWID в label.
- **Безопасная проверка:** synthetic VLESS-like marker и device ID.
- **Исправление:** hash lookup token, encrypt raw keys at rest, не кешировать bearer payload plaintext; хранить только keyed hash HWID и masked label.
- **Regression test:** DB/cache dump не содержит raw token/key/HWID marker.

### 4.3. Telegram, files, update, backup и infrastructure

#### TG-01, TG-02, TG-03, TG-04, TG-05 — forum trust boundary

- **Severity / CWE / OWASP:** TG-01 Medium/CWE-862/A01; TG-02 High/CWE-639/A01; TG-03 Low/CWE-294/A04; TG-04 Medium/CWE-770/A04; TG-05 Low/CWE-778/A09.
- **Файлы и код:** `src/Telegram/BotService.php:76–122,490–508`; `src/Domain/TicketService.php:129–173,247–251`.
- **Маршрут / БД:** Telegram webhook; `tickets.forum_topic_id`, `ticket_messages.admin_id`; application audit table.
- **Условия:** update выглядит как сообщение forum topic; actor role не проверяется; topic ID совпадает.
- **Последствия:** неавторизованный ответ пользователю, cross-chat routing, replay duplication, отсутствие actor attribution и дешёвый flood.
- **Доказательство:** DV-TG-01: один update дважды создал два operator messages, `admin_id=NULL`, audit rows 0; одинаковый topic ID выбрал ticket без chat scope.
- **Безопасная проверка:** fake Telegram transport и synthetic update JSON.
- **Исправление:** allowlist actor IDs/roles, `(chat_id, topic_id)` key, durable `update_id` idempotency, rate limit, audit actor.
- **Regression test:** wrong actor/chat/replayed update не меняет ticket; valid update создаёт одну attributed audit row.

#### FUB-01 — unsigned update

- **Severity / CWE / OWASP:** High; CWE-345/CWE-494; A08:2021.
- **Файлы и код:** `src/Update/UpdateService.php:81–121`; upload/install routes; `bin/make-update.php`.
- **БД/UI:** `system_updates`; owner update UI.
- **Условия:** attacker/compromised channel может передать self-authored ZIP owner/operator workflow.
- **Последствия:** произвольная запись files и выполнение migration SQL от неподтверждённого publisher.
- **Доказательство:** DV-UPDATE-01 принял unsigned archive с самостоятельно пересчитанными SHA-256.
- **Безопасная проверка:** harmless temp file/migration only.
- **Исправление:** detached signature над canonical manifest+file hashes с pinned public key и anti-rollback version policy.
- **Regression test:** unsigned/wrong-key/modified/replayed archive отклоняется до extraction.

#### FUB-02 — decompression/resource exhaustion

- **Severity / CWE / OWASP:** Medium; CWE-409/CWE-400; A04:2021.
- **Файлы и код:** `src/Update/UpdateService.php:20–121`; compressed upload limit/config.
- **Условия:** privileged upload содержит entries с высоким compression ratio/uncompressed sum.
- **Последствия:** disk/memory/time exhaustion и orphan archives.
- **Доказательство:** DV-UPDATE-02: 2432-byte ZIP с 2 MiB entry принят.
- **Безопасная проверка:** 2 MiB repeated `A`, ниже опасного объёма.
- **Исправление:** cap entry count, per-entry size, total uncompressed bytes и ratio до extraction; cleanup on every path.
- **Regression test:** cap+1/ratio+1 corpus отклоняется без orphan file.

#### FUB-03 — DB migration не откатывается

- **Severity / CWE / OWASP:** Medium; CWE-703; A08:2021.
- **Файлы и код:** `src/Update/UpdateService.php:124–212`.
- **БД:** arbitrary migration objects + `system_updates`.
- **Условия:** ранняя migration проходит, поздняя падает.
- **Последствия:** files и DB расходятся, хотя UI/status сообщает rollback.
- **Доказательство:** DV-UPDATE-03: probe table осталась после `rolled_back`.
- **Безопасная проверка:** temp copy, harmless table.
- **Исправление:** transactional migrations где возможно; down/restore DB snapshot; status `partial_failure` при неполном rollback.
- **Regression test:** fail migration N возвращает files и schema к точному pre-update state.

#### FUB-05 — promo bearer в settings backup

- **Severity / CWE / OWASP:** Medium; CWE-200/CWE-312; A02:2021.
- **Файлы и код:** `src/Backup/BackupService.php:98–124`, `SAFE_TABLES`, `safeSettings()`.
- **БД/archive:** `promo_codes`; settings ZIP manifest.
- **Условия:** admin создаёт/скачивает/пересылает «безопасный» settings backup.
- **Последствия:** раскрытие redeemable bearer promo codes при неверном `contains_secrets=false`.
- **Доказательство:** DV-BACKUP-01 нашёл `DYN-SECRET-PROMO` внутри ZIP.
- **Безопасная проверка:** synthetic promo only.
- **Исправление:** исключить/hash bearer codes; manifest формировать по фактической sensitivity inventory.
- **Regression test:** unique promo marker отсутствует во всех entries safe backup.

#### FUB-06 — cleanup failure скрывается

- **Severity / CWE / OWASP:** Low; CWE-459; A04:2021.
- **Файлы и код:** `src/Backup/BackupService.php:222–240`; аналогичные cleanup paths import/update.
- **Условия:** storage artifact нельзя безопасно удалить/валидировать.
- **Последствия:** sensitive/orphan artifact остаётся, а caller не получает actionable error.
- **Доказательство:** synthetic leftover сохранился; `removed=0`, record не объяснил причину; exception поглощён.
- **Безопасная проверка:** temp directory marker внутри backup root.
- **Исправление:** explicit failed cleanup status/error, retry queue и operator alert.
- **Regression test:** injected unlink/validation failure сохраняет record `cleanup_failed` и диагностируемую причину.

#### FUB-08 — update builder следует symlink

- **Severity / CWE / OWASP:** Medium; CWE-59; A01:2021.
- **Файлы и код:** `bin/make-update.php:25–49`.
- **Условия:** staging tree содержит symlink на readable file вне tree.
- **Последствия:** непреднамеренная упаковка local secret/content.
- **Доказательство:** DV-UPDATE-04 включил `OUTSIDE-STAGING-CONTENT-7f5a`.
- **Безопасная проверка:** harmless marker в `/private/tmp`.
- **Исправление:** не follow symlink; каждый `realpath` обязан иметь source-root prefix.
- **Regression test:** symlink file/dir outside root отклоняется; marker отсутствует в ZIP.

#### FUB-09 / CSPR-04 — backup password visible in TTY

- **Severity / CWE / OWASP:** Low; CWE-522; A02:2021.
- **Файлы и код:** `bin/decrypt-backup.php:16–21`.
- **Условия:** operator запускает CLI в terminal/recorded session.
- **Последствия:** password виден на экране, transcript или shoulder-surfing.
- **Доказательство:** DV-BACKUP-03 PTY вернул введённый synthetic password в output.
- **Безопасная проверка:** synthetic encrypted backup.
- **Исправление:** `stty -echo` с `finally` restoration или secure prompt helper.
- **Regression test:** PTY transcript не содержит password, echo восстанавливается после success/error.

#### INFRA-01 — unauthenticated web installer

- **Severity / CWE / OWASP:** High; CWE-306; A01:2021.
- **Файлы и код:** `public/index.php`, install branch; `src/Http/InstallerController.php`.
- **Маршрут/UI:** anonymous `GET/POST /install` при `APP_INSTALLED=false`.
- **Условия:** новая инсталляция опубликована до завершения bootstrap.
- **Последствия:** первый посетитель может выбрать domains/owner/bootstrap state.
- **Доказательство:** DV-INFRA-02 получил установочную форму HTTP 200 без auth.
- **Безопасная проверка:** отдельная temp copy; POST installation не выполнялся.
- **Исправление:** CLI-only bootstrap либо one-time out-of-band token/local allowlist; installer route удаляется/блокируется после setup.
- **Regression test:** anonymous fresh `/install` без bootstrap token получает 403.

#### INFRA-02 / CSPR-07 — cron secret capability URL раскрывается staff

- **Severity / CWE / OWASP:** Medium; CWE-598/CWE-200; A02/A01:2021.
- **Файлы и код:** `public/index.php`, `/internal/cron/{secret}`; settings view/controller.
- **Маршрут/UI:** `/admin/settings`; cron GET URL.
- **Условия:** non-owner получает `system` либо попадает под fail-open.
- **Последствия:** раскрытие bearer capability через UI, logs/history/referrer; запуск cron при утечке.
- **Доказательство:** system-only/fail-open operator увидел synthetic full cron URL.
- **Безопасная проверка:** secret synthetic; сам cron не запускался, чтобы исключить provider side effects.
- **Исправление:** owner-only reveal, masked UI, CLI cron предпочтительно, rotation и POST/internal auth where applicable.
- **Regression test:** non-owner HTML не содержит secret; rotated old secret не работает.

#### INFRA-03 / CSPR-01 — unsafe `.env` mode

- **Severity / CWE / OWASP:** Medium; CWE-732; A05:2021.
- **Файлы и код:** `bin/install.php:21–30,152`; web installer env writer.
- **Условия:** `.env` создан/распакован с mode 0644 или permissive umask.
- **Последствия:** local same-host users/processes могут читать APP_KEY/provider/cron secrets.
- **Доказательство:** DV-CLI-01: secrets сгенерированы, mode остался 0644.
- **Безопасная проверка:** temp copy и synthetic secrets.
- **Исправление:** create 0600 atomically, verify owner/mode before and after every rewrite, abort on failure.
- **Regression test:** under `umask 022`, resulting `.env` всегда 0600.

#### INFRA-04 — spoofed forwarding headers

- **Severity / CWE / OWASP:** Low; CWE-345; A05:2021.
- **Файлы и код:** `src/Core/Web.php:101–110`; secure-cookie detection `15–24`.
- **Условия:** `TRUST_PROXY=true`, приложение доступно напрямую/через untrusted hop.
- **Последствия:** spoofed client IP влияет на logging, limiter и scheme/security decisions.
- **Доказательство:** DV-INFRA-01 выбрал attacker-controlled XFF.
- **Безопасная проверка:** прямой function call с synthetic server variables.
- **Исправление:** trusted proxy CIDR allowlist и canonical remote IP processing.
- **Regression test:** XFF от untrusted `REMOTE_ADDR` игнорируется.

#### CSPR-02 — plaintext backup intermediates

- **Severity / CWE / OWASP:** Medium; CWE-459/CWE-312; A02:2021.
- **Файлы и код:** `src/Backup/BackupService.php:49–96,263–302`.
- **Условия:** full backup выполняется; local reader/watch/backup agent имеет доступ к persistent backup directory.
- **Последствия:** plaintext SQLite, `.env` и inner ZIP доступны до cleanup/crash.
- **Доказательство:** DV-BACKUP-02 наблюдал `.sqlite` 831488 bytes и `.inner.zip` до шифрования.
- **Безопасная проверка:** child process и directory polling в temp copy.
- **Исправление:** private `0700` temp dir outside published/persistent backup root, files 0600, open-unlink/guaranteed startup cleanup.
- **Regression test:** watcher backup root никогда не видит plaintext extensions; crash cleanup removes private temp files.

#### CSPR-03 — unsafe decrypted output

- **Severity / CWE / OWASP:** Medium; CWE-732/CWE-377; A02:2021.
- **Файлы и код:** `bin/decrypt-backup.php:42`.
- **Условия:** permissive umask либо attacker-controlled pre-existing symlink.
- **Последствия:** plaintext full backup world-readable для local users или перезаписывает link target.
- **Доказательство:** DV-BACKUP-03: mode 0644 и symlink target перезаписан ZIP.
- **Безопасная проверка:** harmless temp target.
- **Исправление:** `O_CREAT|O_EXCL|O_NOFOLLOW` equivalent, 0600, regular-file validation, refuse existing path.
- **Regression test:** mode 0600; symlink/existing path rejected without target change.

#### CSPR-06 — OTP persists in `_old_input`

- **Severity / CWE / OWASP:** Low; CWE-312; A02:2021.
- **Файлы и код:** `src/Core/Web.php:47–73,117–132`; auth controllers using `back()`.
- **Условия:** OTP verification fails and POST input is flashed to session.
- **Последствия:** OTP remains server-side/session storage longer than necessary and may reappear in UI.
- **Доказательство:** DV-AUTH-06 retained fields `code` and nested `verification_code`; password was filtered.
- **Безопасная проверка:** synthetic session array.
- **Исправление:** recursive denylist for OTP/token/secret fields; never flash verification codes.
- **Regression test:** nested and top-level OTP names absent from `_old_input` after error.

### 4.4. Concurrency/DoS security findings, подтверждённые локально

#### DOS-01 — unbounded ticket history

- **Severity / CWE / OWASP:** Medium; CWE-400; API4:2023.
- **Файлы и код:** `src/Domain/TicketService.php:254–265`; ticket views/API.
- **БД:** `ticket_messages`.
- **Условия:** ticket накопил большую историю, затем открыт целиком.
- **Последствия:** memory/response/DB amplification.
- **Доказательство:** DV-DOS-01 вернул все 2003 rows без limit.
- **Безопасная проверка:** 2000 коротких local rows.
- **Исправление:** cursor pagination, bounded page size, archival/retention.
- **Regression test:** 2000 rows → первая страница не более configured limit.

#### BACKUP-01 — same-second backup collision

- **Severity / CWE / OWASP:** Medium; CWE-362; A04:2021.
- **Файлы и код:** `src/Backup/BackupService.php:49–58,98–104`.
- **БД/files:** `backup_records.storage_path`, timestamp-based names.
- **Условия:** два backup одного типа создаются в одну секунду.
- **Последствия:** overwrite/mismatched metadata и потеря одного snapshot.
- **Доказательство:** DV-BACKUP-01: две records, один path.
- **Безопасная проверка:** два последовательных вызова в одной секунде уже достаточны.
- **Исправление:** UUID/random suffix и atomic exclusive create.
- **Regression test:** N parallel/serial same-second backups имеют N разных paths/hashes.

## 5. Подтверждённые integrity/quality defects, не переименованные в уязвимости

| ID | Динамический результат | Кодовое доказательство | Классификация |
|---|---|---|---|
| DB-INT-01 / CQSC-04 | Fresh SQLite не содержит `user_vpn_settings`, upgraded schema содержит | `database/schema.sqlite.sql`, migrations; DV-DB-01 | Подтверждённый defect целостности |
| DB-INT-02 / CQSC-02 | File rollback прошёл, SQL table осталась | `src/Update/UpdateService.php:124–212`; DV-UPDATE-03 | Подтверждённый defect целостности/качества; security metadata остаётся у FUB-03 |
| CQSC-03 | Logger отказался молча из-за `@file_put_contents` | `src/Core/Logger.php:24–33`; DV-LOG-01 | Подтверждённый observability defect |
| CQSC-06 | `mini_app_invoice_url` принят не всеми orchestration services | `PaymentService.php:80`, `SubscriptionRenewalService.php:97` против `DeviceUpgradeService.php:76`, `CatalogService.php:105` | Подтверждённый defect качества |
| CQSC-07 | Runtime header содержит `0.3.18`, `VERSION=0.3.42` | `src/Payment/SberUsdtPricingService.php:55`; также SubscriptionService literals | Подтверждённый defect качества |

## 6. Полная матрица гипотез 04–16

В колонке «тест/результат» зафиксирован минимальный выполненный локальный тест либо конкретная причина, почему корректный тест требует другого локального стенда. Hardening-списки, положительные controls и разделы «отсутствие информации» не являются гипотезами и не получают искусственный security status.

### 6.1. `04-authentication-security.md`

| ID / исходный класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| AUTH-01 / уязвимость | Email ownership не переносится по self-asserted Telegram email | DV-AUTH-01 перенёс ownership | CONFIRMED |
| AUTH-02 / уязвимость | Bounded attempts и 429 | DV-AUTH-02: 12/12 без 429 | CONFIRMED |
| AUTH-03 / уязвимость | Uniform observable response | Known/unknown reset различимы | CONFIRMED |
| AUTH-04 / уязвимость | Atomic cooldown | Registration отправила 2 письма; concurrent reset дал одно | CONFIRMED |
| AUTH-05 / уязвимость | Re-auth before recovery email change | Email изменён без re-auth | CONFIRMED |
| AUTH-06 / уязвимость | Reset/revoke завершает старые sessions/tokens | Session/token пережили reset | CONFIRMED |
| AUTH-07 / уязвимость | GET/HEAD side-effect free | HEAD consumed magic token | CONFIRMED |
| RISK-01 / потенциальный риск | Equal password work/timing | 2-sample delta 76.1 ms; устойчивый oracle не показан | NOT REPRODUCED |
| RISK-02 / потенциальный риск | Unified bounded password input | 4096-char password принят registration | CONFIRMED |
| RISK-03 / потенциальный риск | Один active login link либо managed revoke | В DB одновременно 2 unused tokens | CONFIRMED |
| RISK-04 / потенциальный риск | Secure cookie независимо от spoofable scheme | На локальном HTTP cookie без `Secure`; conditional deployment risk сохраняется | CONFIRMED |

### 6.2. `05-authorization-idor.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| AUTHZ-001 / уязвимость | Canonical и encoded path имеют одинаковую секцию | 403 против 200 | CONFIRMED |
| AUTHZ-002 / уязвимость | Missing permission rows deny | Empty rows дали users/system | CONFIRMED |
| RISK-001 / потенциальный риск | `users` не открывает payment/VPN/marketing data без соответствующих grants | Encoded users detail показал все связанные tabs/data | CONFIRMED |
| RISK-002 / потенциальный риск | Read bearer не управляет devices | Anonymous delete выполнен | CONFIRMED |
| RISK-003 / потенциальный риск | Read/write/destructive grants разделены | Runtime schema/permission lookup содержит только boolean section grant | CONFIRMED |
| RISK-004 / потенциальный риск | System staff не видит cron capability | Synthetic URL присутствовал в settings HTML | CONFIRMED |

### 6.3. `06-web-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| RISK-01 / потенциальный риск | Upstream headers reject CR/LF across real transports | Fake transport не моделирует SMTP/proxy normalization; реальный сервис запрещён | NEEDS EXTERNAL ENVIRONMENT |
| RISK-02 / потенциальный риск | Redirect URL validated against provider allowlist | Реалистичная provider-origin semantics не проверялась | NEEDS EXTERNAL ENVIRONMENT |
| RISK-03 / потенциальный риск | Explicit no-store on sensitive routes | Local PHP session добавил no-store | MITIGATED |
| WEB-01 / уязвимость | Encoded slash не меняет authz | DV-AUTHZ-02 | CONFIRMED |
| WEB-02 / уязвимость | HEAD не исполняет state-changing GET | DV-WEB-01/DV-AUTH-07 | CONFIRMED |

### 6.4. `07-database-business-logic.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| DB-BL-01 / уязвимость | Paid increments не теряются | Два device addon дали +1 вместо +2 | CONFIRMED |
| DB-BL-02 / уязвимость | Parallel renew суммируется | Нужны synchronized workers с fake provisioning; SQLite serialization не эквивалентна MySQL | NEEDS EXTERNAL ENVIRONMENT |
| DB-BL-03 / уязвимость | Catalog fulfilment exactly once across crash window | Нужен deterministic fault point между ticket create и order link | NEEDS EXTERNAL ENVIRONMENT |
| DB-INT-01 / integrity defect | Fresh=upgrade schema | Таблица различается | CONFIRMED |
| DB-INT-02 / integrity defect | DB rollback равен file rollback | Table осталась после rollback | CONFIRMED |
| DB-INT-03 / integrity defect | Commission error retryable | Требуется injected transient DB/provider failure | NEEDS EXTERNAL ENVIRONMENT |
| DB-INT-04 / integrity defect | Defaults/precision/CHECK едины | Fresh/upgrade schema diff подтверждён; весь money corpus не исчерпан | CONFIRMED |
| RISK-DB-01 / потенциальный риск | Retry не повторяет remote reset | Нужен stateful fake node с crash after side effect | NEEDS EXTERNAL ENVIRONMENT |
| RISK-DB-02 / потенциальный риск | Multi-host reset exactly once | Нужен multi-host local стенд | NEEDS EXTERNAL ENVIRONMENT |
| RISK-DB-03 / потенциальный риск | Provider provisioning idempotent | Реальная 3X-UI semantics запрещена; stateful contract fake отсутствует | NEEDS EXTERNAL ENVIRONMENT |
| RISK-DB-04 / потенциальный риск | DB constraint гарантирует one pending withdrawal | MySQL-only query/locking | NEEDS EXTERNAL ENVIRONMENT |
| RISK-DB-05 / потенциальный риск | Money uses exact decimal | Базовый price corpus не показал observable invariant violation | NOT REPRODUCED |

### 6.5. `08-payment-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| PAY-01 / уязвимость | Unknown events bounded | 5 → 5 lookups | CONFIRMED |
| PAY-02 / уязвимость | Non-final не закрывает final | Final подавлен | CONFIRMED |
| PAY-03 / уязвимость | Stale claim recoverable | Повтор подавлен | CONFIRMED |
| PAY-04 / уязвимость | Device increments additive | Итог 2 вместо 3 | CONFIRMED |
| PAY-05 / уязвимость | Concurrent renew additive | Требуется synchronized MySQL/fake provisioning | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-01 / потенциальный риск | Ambiguous create remains reconcileable | Нужен timeout-after-provider-commit fake | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-02 / потенциальный риск | Cron cancels only after provider check | Нужен stateful provider fake/time travel | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-03 / потенциальный риск | Free/referral/promo provisioning retryable | Нужен injected provisioning failure/recovery worker | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-04 / потенциальный риск | Commission failure durable/retryable | Нужен injected DB exception | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-05 / потенциальный риск | Fulfilment uses immutable product snapshot | Нужен create→catalog mutation→complete scenario с full domain fake | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-06 / потенциальный риск | Catalog ticket exactly once after crash | Нужен deterministic crash hook | NEEDS EXTERNAL ENVIRONMENT |
| RISK-PAY-07 / потенциальный риск | Automatic rate имеет independent integrity guard | Реальный rate source не вызывался; fake проверил только stale User-Agent | NEEDS EXTERNAL ENVIRONMENT |

### 6.6. `09-3xui-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| 3XUI-01 / уязвимость | Private/loopback destination denied | Loopback вызван | CONFIRMED |
| 3XUI-02 / уязвимость | Endpoint change clears/rebinds credentials | Старый token сохранён | CONFIRMED |
| 3XUI-03 / уязвимость | Response byte cap | 2 MiB buffered | CONFIRMED |
| 3XUI-04 / уязвимость | Expiry revocation durable/retryable | Нужен stateful fake node с first-fail/second-success | NEEDS EXTERNAL ENVIRONMENT |
| PR-3XUI-01 / потенциальный риск | Inbound ID validated to synced node catalog | Нужен provider-contract fixture | NEEDS EXTERNAL ENVIRONMENT |
| PR-3XUI-02 / потенциальный риск | Partial provisioning compensated | Нужен multi-inbound fake с partial failure | NEEDS EXTERNAL ENVIRONMENT |
| PR-3XUI-03 / потенциальный риск | Flow change rollback/retry | Нужен multi-client stateful fake | NEEDS EXTERNAL ENVIRONMENT |
| PR-3XUI-04 / потенциальный риск | Per-node reset idempotency | Нужен multi-node stateful fake | NEEDS EXTERNAL ENVIRONMENT |
| PR-3XUI-05 / потенциальный риск | Telemetry schema/identity validated | Нужен hostile but contract-shaped fake node | NEEDS EXTERNAL ENVIRONMENT |

Hardening `HR-3XUI-01…05` не является набором самостоятельных гипотез; ему статус не присваивается.

### 6.7. `10-subscription-device-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| SUB-01 / уязвимость | Device identity не self-asserted | Два arbitrary HWID заняли slots | CONFIRMED |
| SUB-02 / уязвимость | Bearer read-only | Anonymous delete выполнен | CONFIRMED |
| SUB-03 / уязвимость | Credentials protected at rest/cache | Raw marker найден в DB/cache | CONFIRMED |
| SUB-04 / уязвимость | Explicit no-store | Local session headers содержали no-store | MITIGATED |
| PR-01 / потенциальный риск | Token absent from access log/Referer | Нужен реальный reverse-proxy/browser logging policy | NEEDS EXTERNAL ENVIRONMENT |
| PR-02 / потенциальный риск | limitIp/Hwid реально enforced provider-side | Реальная 3X-UI/network path запрещена | NEEDS EXTERNAL ENVIRONMENT |
| PR-03 / потенциальный риск | Expiry consistent local+remote+cron | Нужен stateful fake node/time travel | NEEDS EXTERNAL ENVIRONMENT |
| PR-04 / потенциальный риск | Device ID length bounded | 8192 bytes accepted | CONFIRMED |
| PR-05 / потенциальный риск | Saved remote URL destination validated | Loopback fake вызван | CONFIRMED |

Hardening `H-01…05` не переименован в findings и не получает статус.

### 6.8. `11-telegram-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| TG-01 / уязвимость | Actor role checked | Arbitrary actor accepted | CONFIRMED |
| TG-02 / уязвимость | Topic scoped by chat | Lookup только по topic | CONFIRMED |
| TG-03 / уязвимость | update_id exactly once | Replay создал 2 messages | CONFIRMED |
| TG-04 / уязвимость | Global action throttle | Replay accepted без throttle | CONFIRMED |
| TG-05 / уязвимость | Audit actor attached | `admin_id=NULL`, audit=0 | CONFIRMED |
| RISK-01 / потенциальный риск | CAPTCHA claim atomic | Нужны synchronized callback workers | NEEDS EXTERNAL ENVIRONMENT |
| RISK-02 / потенциальный риск | Login capability не течёт через URL | Magic token в URI и multiple active links подтверждены | CONFIRMED |
| RISK-03 / потенциальный риск | Webhook secret minimum/rotation enforced | Проверен только сильный synthetic secret | NOT REPRODUCED |
| RISK-04 / потенциальный риск | `/forumid` candidate cannot arbitrary overwrite | Нужен отдельный command/actor fixture | NEEDS EXTERNAL ENVIRONMENT |
| RISK-05 / потенциальный риск | `bot_state` TTL/nonce enforced | Нужен time-travel callback fixture | NEEDS EXTERNAL ENVIRONMENT |
| RISK-06 / потенциальный риск | Telegram failure retryable, not 200-final | Нужен fake 500/timeout at exact webhook point | NEEDS EXTERNAL ENVIRONMENT |
| RISK-07 / потенциальный риск | Membership revoke immediate/bounded by policy | Нужен fake clock/cache transition | NEEDS EXTERNAL ENVIRONMENT |

### 6.9. `12-files-update-backup-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| FUB-01 / уязвимость | Publisher signature required | Unsigned ZIP accepted | CONFIRMED |
| FUB-02 / уязвимость | Uncompressed/ratio cap | 2 MiB highly compressed entry accepted | CONFIRMED |
| FUB-03 / уязвимость | File+DB rollback atomic | SQL table осталась | CONFIRMED |
| FUB-04 / уязвимость | Update/admin mutually excluded | Нужен deterministic parallel barrier around maintenance marker | NEEDS EXTERNAL ENVIRONMENT |
| FUB-05 / уязвимость | Safe backup excludes bearer promo | Marker найден | CONFIRMED |
| FUB-06 / уязвимость | Cleanup failure visible/retryable | Leftover остался, причина скрыта | CONFIRMED |
| FUB-07 / уязвимость | Legacy SQLite bounded by pages/rows/time | Нужен большой валидный adversarial SQLite corpus | NEEDS EXTERNAL ENVIRONMENT |
| FUB-08 / уязвимость | Builder confines source root | Outside marker включён | CONFIRMED |
| FUB-09 / уязвимость | Password echo off | PTY показал password | CONFIRMED |
| FUB-10 / уязвимость | News media quota/retention | Нужен repeated upload/time-retention corpus | NEEDS EXTERNAL ENVIRONMENT |

### 6.10. `13-infrastructure-security.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| INFRA-01 / уязвимость | Fresh installer gated | Anonymous GET 200 | CONFIRMED |
| INFRA-02 / уязвимость | Cron secret вне GET URL/staff UI | URL показан operator | CONFIRMED |
| INFRA-03 / уязвимость | `.env` 0600 | Остался 0644 | CONFIRMED |
| INFRA-04 / уязвимость | Only trusted proxy headers | Arbitrary XFF accepted | CONFIRMED |
| INFRA-05 / уязвимость | Sensitive HTML no-store | Local PHP session добавил no-store | MITIGATED |
| PR-01 / потенциальный риск | Wrong docroot still denies source/config | Нужна отдельная reverse-proxy/docroot configuration | NEEDS EXTERNAL ENVIRONMENT |
| PR-02 / потенциальный риск | Update publisher authenticated | Unsigned ZIP accepted | CONFIRMED |
| PR-03 / потенциальный риск | Invalid host config fails closed | Нужен multi-host local web-server setup | NEEDS EXTERNAL ENVIRONMENT |
| PR-04 / потенциальный риск | Proxy/access-log redacts bearer URLs | Нужна реальная web-server log policy; URI capability подтверждена, leak не доказан | NEEDS EXTERNAL ENVIRONMENT |
| PR-05 / потенциальный риск | Shared-user artifacts owner-only | `.env` и decrypted output 0644; shared Unix-user topology не моделировалась | CONFIRMED |
| PR-06 / потенциальный риск | Crash lock has lease/recovery | Нужен kill-at-marker fault injection | NEEDS EXTERNAL ENVIRONMENT |

### 6.11. `14-crypto-secrets-privacy.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| CSPR-01 / уязвимость | `.env` 0600 | 0644 | CONFIRMED |
| CSPR-02 / уязвимость | No persistent plaintext intermediates | `.sqlite`/`.inner.zip` наблюдались | CONFIRMED |
| CSPR-03 / уязвимость | Output 0600/no symlink follow | 0644 + target overwritten | CONFIRMED |
| CSPR-04 / уязвимость | Terminal echo disabled | Password echoed | CONFIRMED |
| CSPR-05 / уязвимость | Reset revokes access | Session/token valid | CONFIRMED |
| CSPR-06 / уязвимость | OTP never flashed | OTP in `_old_input` | CONFIRMED |
| CSPR-07 / уязвимость | Cron secret owner-only/masked | Operator saw full URL | CONFIRMED |
| PRIV-01 / уязвимость | Only hash/masked device label | Raw synthetic HWID persisted | CONFIRMED |
| PR-01 / потенциальный риск | Weak APP_KEY rejected at runtime | 1-byte key worked | CONFIRMED |
| PR-02 / потенциальный риск | Key version/keyring supports rotation | Rotation requires multi-key fixture not present | NEEDS EXTERNAL ENVIRONMENT |
| PR-03 / потенциальный риск | Domain-separated root keys | Нужен instrumented key-derivation contract test | NEEDS EXTERNAL ENVIRONMENT |
| PR-04 / потенциальный риск | Ciphertext bound to purpose/record | Текущий encrypt/decrypt API не принимает context; cross-context application test не выполнен | NEEDS EXTERNAL ENVIRONMENT |
| PR-05 / потенциальный риск | Screen decrypts least data | Нужен instrumented settings access/UI trace | NEEDS EXTERNAL ENVIRONMENT |
| PR-06 / потенциальный риск | Central redaction | Synthetic token записан verbatim | CONFIRMED |
| PR-07 / потенциальный риск | 3X-UI username absent from old input | Нужен failing node-form POST/session inspection | NEEDS EXTERNAL ENVIRONMENT |
| PR-08 / потенциальный риск | Backup password/KDF policy independently validated | PBKDF2 flow выполнен; operator password reuse policy неизвестна | NEEDS EXTERNAL ENVIRONMENT |
| PR-09 / потенциальный риск | `subId` entropy/provider constraints verified | Реальный provider contract запрещён | NEEDS EXTERNAL ENVIRONMENT |
| PR-10 / потенциальный риск | Provider/webhook payload has retention/size cap | 2 MiB ingress дошёл до app, но валидный retained payload corpus не создавался | NEEDS EXTERNAL ENVIRONMENT |

### 6.12. `15-concurrency-reliability.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| REL-01 / проблема | Import claim atomic и transaction bounded | Нужны two-worker import + large SQLite fixture | NEEDS EXTERNAL ENVIRONMENT |
| PAY-01 / проблема | Paid entitlement additive | Device addon lost update воспроизведён | CONFIRMED |
| VPN-01 / проблема | Provisioning one executor | Нужны synchronized cron/web worker и stateful fake node | NEEDS EXTERNAL ENVIRONMENT |
| UPD-01 / проблема | Update serialized и files+DB atomic | Неатомарный DB rollback воспроизведён; parallel часть не проверена | CONFIRMED |
| BCAST-01 / проблема | Delivery atomic claim | Нужны two workers + fake Telegram barrier | NEEDS EXTERNAL ENVIRONMENT |
| TICKET-01 / проблема | Ticket transition uses current locked state | Нужны two synchronized close/reply workers | NEEDS EXTERNAL ENVIRONMENT |
| DOS-01 / проблема | Ticket pagination | 2003 rows returned | CONFIRMED |
| DOS-02 / проблема | Response cap | 2 MiB buffered | CONFIRMED |
| CRON-01 / проблема | Wall-clock budget/cancellation | Нужен injected slow fake across cron jobs | NEEDS EXTERNAL ENVIRONMENT |
| ADMIN-01 / проблема | Version/CAS and ordered remote sync | Нужны parallel admin workers/stateful node | NEEDS EXTERNAL ENVIRONMENT |
| BACKUP-01 / проблема | Unique atomic filename | Две records, один path | CONFIRMED |
| DOS-03 / проблема | Log quota/rotation | Короткий run подтвердил append, но не long-running rotation behavior | NEEDS EXTERNAL ENVIRONMENT |
| RISK-01 / потенциальный риск | Multi-host single cron | Нужен multi-host local setup | NEEDS EXTERNAL ENVIRONMENT |
| RISK-02 / потенциальный риск | Stale recovery does not repeat side effect | Нужен stateful fake + crash point | NEEDS EXTERNAL ENVIRONMENT |
| RISK-03 / потенциальный риск | Payment crash window reconciled | Нужен kill/fault hook | NEEDS EXTERNAL ENVIRONMENT |
| RISK-04 / потенциальный риск | Timeout order reconciled | Нужен timeout-after-commit fake | NEEDS EXTERNAL ENVIRONMENT |
| RISK-05 / потенциальный риск | Traffic reset claim atomic | Нужны two workers/stateful fake | NEEDS EXTERNAL ENVIRONMENT |
| RISK-06 / потенциальный риск | Backup bounded disk/memory | Plain intermediates наблюдались, но exhaustion threshold не достигался | NEEDS EXTERNAL ENVIRONMENT |
| RISK-07 / потенциальный риск | Update memory bounded by uncompressed bytes | Highly compressed entry принят | CONFIRMED |
| RISK-08 / потенциальный риск | App rejects body over explicit cap | 2 MiB дошли без 413; >8 MiB остановил PHP | CONFIRMED |
| RISK-09 / потенциальный риск | Operational/media retention bounded | Ticket history без limit подтверждена; полный media/retention corpus не выполнен | CONFIRMED |

### 6.13. `16-code-quality-supply-chain.md`

| ID / класс | Ожидаемое безопасное поведение | Тест / результат | Статус |
|---|---|---|---|
| CQSC-01 / quality defect | Missing `fileinfo` fails preflight before use | Runtime уже содержит fileinfo; PHP без fileinfo не доступен | NEEDS EXTERNAL ENVIRONMENT |
| CQSC-02 / quality defect | Rollback claim matches actual rollback | Status `rolled_back`, DB table осталась | CONFIRMED |
| CQSC-03 / quality defect | Logger failure observable | Ошибка подавлена | CONFIRMED |
| CQSC-04 / quality defect | Fresh=upgrade schema | Schema различается | CONFIRMED |
| CQSC-05 / quality defect | Supported PHP range emits no deprecation | Доступен только PHP 8.2, не 8.5 | NEEDS EXTERNAL ENVIRONMENT |
| CQSC-06 / quality defect | Payment flows share URL contract | Device/catalog отвергли mini-only | CONFIRMED |
| CQSC-07 / quality defect | Runtime version single-source | Header 0.3.18 vs VERSION 0.3.42 | CONFIRMED |
| CQSC-08 / quality defect | ZIP add/close failures checked | Нужен injectable failing ZipArchive/filesystem | NEEDS EXTERNAL ENVIRONMENT |
| PR-SC-01 / потенциальный supply-chain риск | Publisher signature | Unsigned ZIP accepted | CONFIRMED |
| PR-SC-02 / потенциальный supply-chain риск | Uncompressed cap | Highly compressed entry accepted | CONFIRMED |
| PR-SC-03 / потенциальный supply-chain риск | Builder rejects symlink | Outside marker included | CONFIRMED |

## 7. Передать следующему этапу

Новые наблюдения записаны кратко и не развёрнуты в параллельный аудит:

1. **PHP preflight/runtime naming mismatch.** В использованной static PHP 8.2.31 `PDO('sqlite:…')` работал, но `extension_loaded('pdo_sqlite')` был `false`; CLI/web installer блокировались. Нужна проверка preflight через `PDO::getAvailableDrivers()` и официальную target PHP-FPM сборку aaPanel.
2. **Error response без явного cache control.** После удаления synthetic access raw subscription endpoint вернул 503 без explicit `Cache-Control`; успешные HTML routes были прикрыты session cache limiter. Нужен общий no-store policy для sensitive error branches.
3. **Self-request deadlock в PHP dev server.** После смены 3X-UI endpoint на адрес самого single-thread dev server admin save завис до HTTP timeout, хотя DB update уже commit. Это лабораторная особенность single-thread server, но она дополнительно показывает, что save сначала сохраняет endpoint/credentials, а затем синхронно вызывает remote sync.
4. **Installer записывает секреты до завершения extension preflight.** APP_KEY и CRON_SECRET уже появились в `.env` 0644, после чего установка остановилась. При failed install sensitive partially-initialized state остаётся на диске.

## 8. Cleanup и воспроизводимость

Все тестовые email, tokens, promo codes, provider payloads, backup/update archives и DB rows были synthetic. Production-код checkout не изменялся; добавлен только этот отчёт. Временные test runners не копировались в проект.

После фиксации результатов все loopback HTTP/SMTP процессы остановлены. Каталоги `/private/tmp/vpn-dynval.JSbAdi` и `/private/tmp/vpn-php82.p0cco8`, включая disposable SQLite, временные `.env`, cookies, synthetic secrets и тестовые archives, удалены.

Для повторения проверки достаточно:

1. скопировать checkout в новый `/private/tmp`;
2. создать `.env` только с loopback/fake values;
3. применить `database/schema.sqlite.sql` и `database/seed.sqlite.sql`;
4. запускать provider scenarios только через fake `HttpClient`/fake gateways;
5. проверять HTTP только на `127.0.0.1`.

Удаление temporary copy не является удалением пользовательских/production данных.
