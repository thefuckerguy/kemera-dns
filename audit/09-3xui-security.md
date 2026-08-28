# Security review интеграции с 3X-UI

Дата: 2026-08-26  
Проверенный снимок: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`  
Метод: статический code-grounded review и анализ существующих локальных fake-тестов. README не использовался как доказательство реализации. Файлы прежних этапов в `/audit/` не читались.

## 1. Итог

В проверенном коде подтверждены четыре проблемы безопасности:

| ID | Severity | Кратко |
|---|---|---|
| 3XUI-01 | High | оператор с секцией `vpn` может превратить `base_url` или URL подписки в SSRF к localhost/private network; защиты от DNS rebinding нет |
| 3XUI-02 | High | при смене адреса существующего узла сохранённые API token или login/password автоматически отправляются новому адресу; также разрешены HTTP и полное отключение TLS verification |
| 3XUI-03 | Medium | ответы 3X-UI и subscription endpoint полностью загружаются в память без лимита размера |
| 3XUI-04 | High | административное истечение подписки фиксируется локально до подтверждения отключения на всех узлах; при ошибке удалённый ключ может остаться действующим без автоматического retry |

Ключевой ответ на отдельный вопрос задачи: **да, администратор с ограниченными правами и доступом только к секции `vpn` технически может использовать настройки узла для SSRF во внутреннюю сеть**. Отдельного owner-only контроля на создание, изменение, проверку и синхронизацию узла нет. Более того, изменение существующего узла позволяет сохранить старые зашифрованные credentials и направить их на новый host.

Активные проверки внешних серверов не выполнялись. Production-код не изменялся.

## 2. Границы и карта реализации

### 2.1. Маршруты, права и UI

- Все `/admin/nodes*`, `/admin/plans*`, `/admin/servers*` и `/admin/subscriptions*` отнесены к одной секции `vpn`: `public/index.php:81-104`, особенно `public/index.php:87`.
- Маршруты управления узлами: `GET/POST /admin/nodes`, `/admin/nodes/new`, `/admin/nodes/{id}`, `/test`, `/sync-inbounds`, `/inbound-names`: `public/index.php:166-173`.
- Для оператора проверяется только строковый `section_key`; owner проходит всегда: `Auth::canAdmin()` в `src/Core/Auth.php:61-77`; таблицы `admins` и `admin_permissions`: `database/schema.sql:3-21`.
- Настройки `base_url`, API mode, token, login/password, `subscription_url_template`, Flow, `verify_tls`, `is_active` доступны в UI: `views/admin/nodes/form.php:12-51`.
- Действия изменения узла защищены admin session и CSRF: `AdminController::saveNode()` в `src/Http/AdminController.php:472-475`; POST-формы содержат `_csrf`: `views/admin/nodes/form.php:12-13,62-68,85-86`.
- Method-level owner check для этих операций отсутствует: `AdminController::nodeForm()`, `saveNode()`, `testNode()`, `syncNodeInbounds()` используют `Auth::requireAdmin()`, но не `requireOwner()`: `src/Http/AdminController.php:454-593`.

### 2.2. Данные

- `vpn_nodes`: URL панели, режим API, зашифрованные token/login/password, шаблон подписки, `verify_tls`, статус проверки: `database/schema.sql:163-179`.
- `vpn_node_settings.vpn_flow`: `database/schema.sql:181-186`.
- `vpn_inbounds` и составной ключ `(node_id,inbound_id)`: `database/schema.sql:188-210`.
- `plan_targets.inbound_ids` хранится как JSON, но внешнего ключа на `vpn_inbounds` нет: `database/schema.sql:244-254`.
- `vpn_accesses` имеет уникальность `(subscription_id,node_id)`, хранит UUID, `sub_id`, inbound IDs, URL и raw links: `database/schema.sql:399-418`.
- Телеметрия подключений и IP: `vpn_connection_activity`, `vpn_connection_ips`: `database/schema.sql:434-465`.
- Состояние автоматического сброса трафика: `subscription_traffic_reset_state`: `database/schema.sql:778-786`.

### 2.3. Основные вызовы 3X-UI

- `ThreeXUiClient`: global clients API, legacy inbound fallback, login/session/CSRF, activity и subscription discovery: `src/Vpn/ThreeXUiClient.php:12-906`.
- `ProvisioningService`: заказ -> подписка -> `plan_targets` -> `vpn_accesses` -> provision каждого узла: `src/Vpn/ProvisioningService.php:31-84,215-398,471-506`.
- `InboundSyncService`: `/panel/api/inbounds/list` и сохранение каталога: `src/Vpn/InboundSyncService.php:15-120`.
- `SubscriptionAdminService`: срок, лимиты, reset, смена тарифа, rotate/delete: `src/Vpn/SubscriptionAdminService.php:27-349`.
- `ConnectionActivityService`: группировка активных access по node, доверие snapshot и сохранение телеметрии: `src/Vpn/ConnectionActivityService.php:25-100,220-300`.
- `TrafficResetService`: cron schedule и вызов `SubscriptionAdminService::resetTraffic()`: `src/Vpn/TrafficResetService.php:19-89`.
- Cron запускает inbound sync, activity sync и traffic reset под серверными полномочиями: `bin/cron.php:28-40`; web-cron делает то же после проверки секрета: `src/Http/CronController.php:24-51`.

## 3. Подтверждённые проблемы

### 3XUI-01 — Stored SSRF через настройки узла, включая localhost/private networks

- **Severity:** High
- **CWE:** CWE-918 — Server-Side Request Forgery (SSRF)
- **OWASP:** OWASP Top 10 2021 A10 — Server-Side Request Forgery
- **Затронутые файлы:**
  - `public/index.php:81-104,166-173,208-212`
  - `src/Core/Auth.php:61-77`
  - `src/Http/AdminController.php:472-559,562-593`
  - `views/admin/nodes/form.php:25-50`
  - `src/Vpn/InboundSyncService.php:15-40,45-67,101-110`
  - `src/Vpn/ThreeXUiClient.php:617-737,740-772,896-904`
  - `src/Core/HttpClient.php:15-91`
  - downstream fetch сохранённого URL: `src/Vpn/SubscriptionService.php:153-213,245-284,339-375`

#### Условия эксплуатации

1. Атакующий имеет действующую admin session и секцию `vpn`. Owner не требуется.
2. Для POST нужен штатный CSRF token из административной формы.
3. Атакующий сохраняет узел с `base_url`, указывающим на loopback, link-local, RFC1918, ULA или иной адрес, доступный серверу; либо задаёт `subscription_url_template` на такой адрес.
4. Запрос возникает сразу при сохранении/проверке/синхронизации узла либо позже при provisioning, cron или проверке подписки.

#### Последствия

- Запросы от имени серверного процесса к `127.0.0.1`, `::1`, private/link-local/metadata networks и внутренним DNS-именам.
- Возможность сканировать доступность внутренних HTTP-сервисов по статусу, времени и тексту ошибки.
- Для API-запроса к `base_url` первые 500 символов не-JSON ответа могут попасть в exception (`ThreeXUiClient::assertSuccess()`), затем в `vpn_nodes.last_check_message` и административный UI (`views/admin/nodes/form.php:59`). Это делает часть SSRF не только blind.
- `subscription_url_template` и обнаруженный у 3X-UI `subURI` порождают дополнительные server-side GET без Authorization header.
- Автоматические cron-вызовы делают вредоносную конфигурацию персистентной.

#### Доказательство из кода

1. `AdminController::saveNode()` принимает URL через `FILTER_VALIDATE_URL`, но не ограничивает scheme, host, port или resolved IP и не запрещает userinfo/query/fragment: `src/Http/AdminController.php:477-486`.
2. Сохранение сразу вызывает `InboundSyncService::sync()`: `src/Http/AdminController.php:535-547`.
3. `InboundSyncService::sync()` создаёт `ThreeXUiClient` и вызывает `listInbounds()`: `src/Vpn/InboundSyncService.php:15-24`.
4. `ThreeXUiClient::request()` строит URL простой конкатенацией `base_url` и API path: `src/Vpn/ThreeXUiClient.php:759-765`.
5. `HttpClient::request()` передаёт полученный URL в `curl_init()`; разрешённые IP-диапазоны не проверяются, DNS не резолвится и не pin-ится приложением: `src/Core/HttpClient.php:15-25,41-65`.
6. Redirect-following выключен (`CURLOPT_FOLLOWLOCATION => false`), но это не защищает исходный запрос к запрещённому адресу: `src/Core/HttpClient.php:41-49`.
7. Шаблон подписки проверяется только на наличие `{subId}` и префикс `http`: `src/Http/AdminController.php:478,485-487`; затем `ThreeXUiClient::subscriptionUrl()` делает подстановку и `fetchPublicSubscription()` выполняет GET: `src/Vpn/ThreeXUiClient.php:617-689`.
8. URL из доверенного ответа 3X-UI (`subURI`, `subDomain`, `subPort`, `subPath`) также строится без SSRF-фильтра: `src/Vpn/ThreeXUiClient.php:692-737`.

#### DNS rebinding

Защита отсутствует. В коде нет проверки всех A/AAAA, запрета non-global IP и привязки проверенного адреса к конкретному cURL-запросу. Даже в случае будущей проверки hostname только при сохранении повторные login/API/subscription запросы смогут получить другой DNS-ответ. `CURLOPT_FOLLOWLOCATION=false` закрывает redirect-hop, но не rebinding между отдельными запросами.

#### Безопасный способ проверки

Только на локальном экземпляре:

1. Запустить loopback HTTP stub на случайном порту, который логирует path/headers и возвращает короткий уникальный marker.
2. Создать тестового оператора только с `vpn` и CSRF-authenticated session.
3. Попытаться сохранить `base_url=http://127.0.0.1:<port>/marker` и отдельный `subscription_url_template=http://127.0.0.1:<port>/sub/{subId}`.
4. На текущем коде зафиксировать входящий запрос. После исправления ожидать отказ до сетевого I/O и отсутствие записей у stub.
5. Повторить для `::1`, RFC1918, `169.254.0.0/16`, ULA IPv6 и hostname, который в локальной тестовой DNS-зоне меняет public IP на private IP.

Не использовать cloud metadata или чужие внутренние сервисы даже в качестве тестовой цели.

#### Исправление

1. Ввести единый `OutboundUrlPolicy` и применять его **в момент каждого запроса**, а не только при сохранении:
   - только `https` в production;
   - запрет userinfo, fragment и неожиданных query;
   - allowlist портов либо явное owner-approved исключение;
   - резолв всех A/AAAA и запрет loopback, unspecified, multicast, link-local, private, carrier-grade NAT, documentation/reserved и ULA;
   - pin проверенного IP к hostname на конкретный запрос (`CURLOPT_RESOLVE` либо эквивалент), сохраняя hostname для SNI/certificate validation;
   - повторная проверка каждого нового запроса и каждого redirect, если redirects когда-либо будут включены.
2. Применить ту же политику к `base_url`, `subscription_url_template`, обнаруженному `subURI` и сохранённому `remote_subscription_url`.
3. Для реальных private 3X-UI узлов использовать явный owner-managed allowlist конкретных CIDR/host:port, а не глобальное разрешение private networks.
4. Ограничить создание/смену endpoint отдельным owner-only или узким permission, отделив его от просмотра серверов, тарифов и обычных операций подписки.
5. Добавить egress firewall как второй слой: PHP/worker должен иметь доступ только к зарегистрированным 3X-UI endpoints и необходимым provider API.

#### Regression test

- Табличный тест URL: public HTTPS разрешён; `localhost`, IPv4/IPv6 loopback, RFC1918, link-local, CGNAT, ULA, decimal/hex/octal IPv4, IPv4-mapped IPv6, userinfo и non-HTTP(S) запрещены.
- Fake resolver: hostname сначала public, затем private; второй запрос также должен быть отклонён.
- Убедиться, что rejected URL не вызывает transport closure ни одного раза.
- Убедиться, что разрешённый hostname pin-ится к проверенному IP, а TLS по-прежнему проверяет исходный hostname.

### 3XUI-02 — Утечка сохранённых 3X-UI credentials при смене endpoint и transport downgrade

- **Severity:** High
- **CWE:** CWE-522 — Insufficiently Protected Credentials; CWE-319 — Cleartext Transmission of Sensitive Information; CWE-295 — Improper Certificate Validation
- **OWASP:** OWASP Top 10 2021 A02 — Cryptographic Failures
- **Затронутые файлы:**
  - `src/Http/AdminController.php:472-528`
  - `views/admin/nodes/form.php:25-50`
  - `src/Vpn/ThreeXUiClient.php:741-813`
  - `src/Core/HttpClient.php:41-49,65-71`
  - `src/Core/Crypto.php:11-60`
  - `database/schema.sql:163-179`

#### Условия эксплуатации

Вариант A — endpoint substitution:

1. Оператор с секцией `vpn` открывает существующий узел.
2. Меняет только `base_url` на контролируемый им HTTPS/HTTP endpoint.
3. Оставляет поля token/login/password пустыми, как предлагает UI «оставьте пустым, чтобы не менять».
4. При сохранении существующие encrypted credentials сохраняются и немедленно используются новым endpoint.

Вариант B — network MITM:

1. Узел настроен по HTTP либо оператор снимает `verify_tls`.
2. Атакующий имеет сетевую позицию между Cabinet и узлом.

#### Последствия

- Кража Bearer API token или пары login/password 3X-UI.
- Захват полномочий панели 3X-UI: чтение/изменение клиентов, inbound, ключей и статистики в объёме прав украденной учётной записи/token.
- При HTTP credentials передаются открытым текстом; при `verify_tls=false` принимается любой сертификат и hostname не проверяется.

#### Доказательство из кода

1. При редактировании пустые secret-поля означают reuse старых encrypted values: `src/Http/AdminController.php:493-506`.
2. После этого `base_url` и прежние credentials записываются одной операцией в `vpn_nodes`: `src/Http/AdminController.php:523-528`.
3. Сразу после сохранения выполняется sync: `src/Http/AdminController.php:535-547`.
4. Token расшифровывается и без привязки к прежнему origin добавляется как `Authorization: Bearer ...`: `src/Vpn/ThreeXUiClient.php:741-764`.
5. В login mode сохранённые username/password расшифровываются и POST-ятся на новый `<base_url>/login`: `src/Vpn/ThreeXUiClient.php:775-805`.
6. `AdminController` не требует `https`; `verify_tls` прямо контролируется checkbox и сохраняется как `0`: `src/Http/AdminController.php:477-481,521,526-528`; `views/admin/nodes/form.php:49`.
7. При `verify_tls=false` отключаются и peer verification, и hostname verification: `src/Core/HttpClient.php:47-48`.

Положительный контроль: at-rest credentials действительно шифруются AES-256-GCM с отдельными IV/tag и APP_KEY: `src/Core/Crypto.php:11-60`. Экспорт backup намеренно перечисляет `vpn_nodes` без трёх credential columns: `src/Backup/BackupService.php:27`. Это не устраняет утечку во время endpoint substitution.

#### Безопасный способ проверки

На локальном fake endpoint:

1. Создать тестовый узел с sentinel token либо sentinel login/password.
2. Сохранить узел, затем сменить только origin на loopback stub, не вводя credentials повторно.
3. На текущем коде stub получит `Authorization` либо JSON login body.
4. После исправления смена scheme/host/port должна автоматически очистить привязанные credentials и требовать owner re-entry; сетевого запроса со старым secret быть не должно.
5. Отдельно fake CA/self-signed сертификат должен отклоняться при `verify_tls=true`; production-конфигурация не должна позволять `verify_tls=false`.

#### Исправление

1. Криптографически/логически привязать credential record к каноническому authority (`scheme`, IDNA-normalized host, port и при необходимости panel base path).
2. При любом изменении authority очищать token/login/password и требовать их повторного ввода владельцем; не выполнять автоматический sync до подтверждения.
3. Разделить permissions: просмотр/синхронизация/операции подписки — отдельно, endpoint и credentials — owner-only или отдельный privileged permission.
4. Требовать HTTPS и `verify_tls=true` в production. Для private CA поддержать owner-installed CA bundle, а не отключение проверки.
5. Если break-glass `verify_tls=false` необходим локально, ограничить его non-production режимом, коротким сроком, явным предупреждением, audit event и запретом отправки уже сохранённых credentials.
6. Не разрешать credentials в URL userinfo; redaction применять к URL и transport errors.

#### Regression test

- Смена host, scheme или port при пустых secret fields очищает credentials и не вызывает transport.
- Смена только display name сохраняет credentials.
- Повторный ввод owner-ом привязывает новый secret к новому authority.
- HTTP и `verify_tls=false` отклоняются в production profile.
- Bearer header/login body никогда не отправляются на host, отличный от credential-bound authority.

### 3XUI-03 — Нет ограничения размера HTTP response

- **Severity:** Medium
- **CWE:** CWE-400 — Uncontrolled Resource Consumption
- **OWASP:** OWASP Top 10 2021 A04 — Insecure Design
- **Затронутые файлы:**
  - `src/Core/HttpClient.php:15-91`
  - `src/Vpn/ThreeXUiClient.php:238-425,677-689,692-737`
  - `src/Vpn/InboundSyncService.php:15-67`
  - `src/Vpn/ConnectionActivityService.php:25-87`
  - `src/Vpn/ProvisioningService.php:320-397`
  - `src/Vpn/SubscriptionService.php:153-213,245-284,339-375`

#### Условия эксплуатации

- Атакующий контролирует зарегистрированный endpoint, DNS-ответ либо использует 3XUI-01 для подстановки endpoint.
- Endpoint отдаёт очень большой body или хорошо сжимаемый body в пределах 20 секунд.

#### Последствия

- Исчерпание `memory_limit`, аварийное завершение PHP worker/cron и отказ операций provisioning, subscription, activity sync и inbound sync.
- Повторяющийся cron может регулярно воспроизводить отказ.
- `CURLOPT_ENCODING => ''` включает автоматическую распаковку поддерживаемых Content-Encoding, поэтому лимит должен применяться к фактически полученным/распакованным данным.

#### Доказательство из кода

1. `CURLOPT_RETURNTRANSFER => true` собирает весь body в одну строку: `src/Core/HttpClient.php:41-50,73-91`.
2. Нет `CURLOPT_WRITEFUNCTION`, счётчика байтов или иного hard limit; `Content-Length` также не проверяется.
3. Есть connect timeout до 10 секунд и общий timeout 20 секунд, но timeout ограничивает время, не память: `src/Core/HttpClient.php:44-46`.
4. После загрузки body дополнительно целиком декодируется JSON: `src/Core/HttpClient.php:82-88`.
5. Public subscription также возвращает всю строку вызывающему коду: `ThreeXUiClient::fetchPublicSubscription()` в `src/Vpn/ThreeXUiClient.php:677-689`.

#### Безопасный способ проверки

Локальный HTTP stub должен отдавать данные порциями до лимита и после лимита. Проверить, что текущий клиент принимает body целиком, а исправленный прекращает передачу на `N+1` байте с контролируемым exception. Отдельно проверить chunked и gzip response. Не использовать внешний сервер.

#### Исправление

1. Ввести типизированные лимиты: например, небольшой лимит для status/login, отдельный лимит для clients/inbounds JSON и ограниченный лимит для subscription text.
2. Использовать write callback со счётчиком **распакованных** байтов и немедленно abort после лимита; `Content-Length` использовать только как ранний дополнительный контроль.
3. Ограничить число inbounds/clients/IP entries и длины строк после JSON decode.
4. Возвращать нейтральную ошибку без сохранения большого body; метрики должны содержать только размер/status/request ID.

#### Regression test

- Response ровно на лимите принимается; `limit+1` отклоняется.
- То же для chunked и gzip bomb-like payload.
- Oversized malformed JSON не создаёт `vpn_inbounds`, не меняет access status на active и не выводит body в UI/log.
- Cron продолжает обработку других узлов после контролируемой ошибки одного узла.

### 3XUI-04 — Ошибка revocation после локального истечения оставляет удалённый access активным

- **Severity:** High
- **CWE:** CWE-672 — Operation on a Resource after Expiration
- **OWASP:** OWASP Top 10 2021 A01 — Broken Access Control
- **Затронутые файлы:**
  - `public/index.php:208-212`
  - `src/Http/AdminController.php:1285-1327`
  - `src/Vpn/SubscriptionAdminService.php:27-71,288-324`
  - `src/Vpn/ProvisioningService.php:187-200,400-420`
  - `src/Vpn/ThreeXUiClient.php:97-128`
  - `src/Http/SubscriptionController.php:25-68,103-118`

#### Условия эксплуатации

1. Администратор уменьшает срок или устанавливает `expires_at` в прошлое через `/admin/subscriptions/{id}/days` либо `/expires-at`.
2. Хотя бы один 3X-UI node в этот момент недоступен, отклоняет auth/CSRF, timeout или update.
3. Пользователь уже получил raw VPN key и продолжает подключаться напрямую к удалённому node.

#### Последствия

- Локальная подписка и публичная sub-ссылка считаются expired, но удалённый 3X-UI client может остаться `enable=true` и с прежним expiry.
- Кабинет перестаёт выдавать подписку, однако это не отзывает уже импортированный raw key.
- Автоматический expiry job не исправляет состояние, потому что выбирает только локальные `subscriptions.status="active"`.

#### Доказательство из кода

1. `adjustDays()` сначала безусловно записывает новый `expires_at` и локальный `status`, затем вызывает remote sync: `src/Vpn/SubscriptionAdminService.php:27-43`.
2. `setExpiration()` делает то же: `src/Vpn/SubscriptionAdminService.php:46-60`.
3. `syncRemote()` обновляет узлы последовательно; при ошибке помечает конкретный `vpn_accesses.status="error"`, сохраняет exception и лишь после прохода бросает общую ошибку. Предыдущее изменение `subscriptions` не откатывается: `src/Vpn/SubscriptionAdminService.php:288-324`.
4. Плановый `ProvisioningService::expireDue()` выбирает только `subscriptions.status="active" AND expires_at<=?`: `src/Vpn/ProvisioningService.php:187-200`. Уже локально `expired` запись не попадёт в retry.
5. Даже `disableSubscription()` выбирает только access со статусом `active`: `src/Vpn/ProvisioningService.php:400-420`; failed access уже стал `error`.
6. Публичный endpoint корректно перестаёт отдавать expired subscription: `src/Http/SubscriptionController.php:39-48`, но это только локальный control-plane check.

#### Безопасный способ проверки

Fake multi-node test без внешней сети:

1. Два активных `vpn_accesses`; первый fake `update(enable=false)` успешен, второй бросает timeout.
2. Вызвать `SubscriptionAdminService::setExpiration()` с прошлой датой.
3. На текущем коде подтвердить: exception получен, subscription уже `expired`, второй remote client остался enabled, access стал `error`, `expireDue()` его не подбирает.
4. После исправления ожидать durable `revocation_pending`/job и повторение до подтверждённого disable всех nodes; финальный локальный terminal status должен означать подтверждённую revocation.

#### Исправление

1. Ввести двухфазную модель: локально немедленно запретить выдачу (`revocation_pending`/deny flag), но не считать remote revocation завершённой.
2. Создавать durable idempotent job на каждый access/node; повторять disable с backoff до подтверждения удалённого состояния.
3. Финальный `expired` использовать только после подтверждения всех nodes либо хранить отдельные `local_status` и `remote_revocation_status`.
4. Не исключать `vpn_accesses.status="error"` из revocation retry.
5. Для global API после update повторно читать client и проверять `enable=false`/expiry; для legacy — проверять каждый inbound.
6. Audit/UI должны явно различать «локально заблокировано» и «отзыв на node ожидается/ошибка».

#### Regression test

- Два nodes, второй падает: public subscription сразу недоступна, но запись остаётся `revocation_pending`, retry существует.
- После восстановления второго node job отключает его и переводит операцию в terminal `expired`.
- Повтор job идемпотентен и не включает доступ обратно.
- Access в статусе `error` также подбирается revocation worker.
- Проверить adjust days, absolute expiry, bulk `set_expiration` job и обычный `expireDue()`.

## 4. Потенциальные риски

Ниже перечислены code-grounded состояния, для которых не доказана достаточная эксплуатационная предпосылка или security impact, поэтому они **не названы подтверждёнными уязвимостями**.

### PR-3XUI-01 — Манипуляция inbound ID вне синхронизированного каталога

- `parseTargets()` принимает любые положительные `node_id:inbound_id`: `src/Http/AdminController.php:2661-2680`.
- `parseTargetSelection()` приводит присланные IDs к int, но не сверяет явно присланный список с `vpn_inbounds`; fallback к БД используется только когда список пуст: `src/Http/AdminController.php:2683-2713`.
- `plan_targets` имеет FK на node, но не на `(node_id,inbound_id)`: `database/schema.sql:244-254`.
- `ThreeXUiClient::provision()` нормализует IDs через `intval`, но не требует, чтобы они присутствовали и были `is_available=1` в локальном каталоге: `src/Vpn/ThreeXUiClient.php:27-39,69-94`.

Риск: crafted POST от оператора `vpn` может прикрепить client к угаданному/скрытому inbound, если полномочия 3X-UI token это позволяют. Назвать это нарушением авторизации без утверждённой модели «какие inbounds оператор вправе выбирать» нельзя. Рекомендация: server-side сверка с `vpn_inbounds(node_id,inbound_id,is_available=1)` в той же transaction; owner-only audited override для осознанного выбора stale inbound.

### PR-3XUI-02 — Частичный provisioning не компенсируется

- Nodes обрабатываются последовательно; ошибки собираются, успешные access остаются active, subscription переводится в `error`: `src/Vpn/ProvisioningService.php:58-77`.
- Внутри legacy fallback успешно созданный client на раннем inbound не удаляется, если поздний inbound падает: `src/Vpn/ThreeXUiClient.php:69-94`.
- Локальная запись access создаётся до удалённого вызова и при ошибке остаётся `error`: `src/Vpn/ProvisioningService.php:215-244,394-397`.

Положительные меры снижают риск: уникальность `(subscription_id,node_id)` (`database/schema.sql:414`), global duplicate recovery и проверка attachments (`src/Vpn/ThreeXUiClient.php:40-64,847-858`), legacy existence check (`src/Vpn/ThreeXUiClient.php:76-94,861-879`), ручной force retry (`src/Vpn/ProvisioningService.php:204-213`).

Недостаёт runtime/concurrency проверки: два параллельных worker, падение между remote create и local active, повтор после legacy partial attachment. Рекомендуется per-subscription lock, operation ID/idempotency key, durable per-node state и явно выбранная политика compensation или roll-forward.

### PR-3XUI-03 — Частичное применение Flow без rollback/retry job

- Новый `vpn_flow` сохраняется до удалённых updates: `src/Http/AdminController.php:530-550`.
- `applyNodeFlow()` обновляет clients последовательно, сохраняет `last_error`, но не создаёт durable retry: `src/Vpn/ProvisioningService.php:140-184`.

Риск преимущественно availability/configuration drift: часть clients получает новый Flow, часть остаётся на старом. Подтверждённого обхода security control из этого кода не установлено. Нужны per-access desired/applied version и retry job; rollback может быть опаснее roll-forward и должен выбираться явно.

### PR-3XUI-04 — Multi-node traffic reset не имеет per-node idempotency

- `SubscriptionAdminService::resetTraffic()` сбрасывает nodes последовательно и сразу обнуляет локальную статистику успешного access; затем общая ошибка сообщает о неполном сбросе: `src/Vpn/SubscriptionAdminService.php:80-109`.
- Платный order остаётся `processing` при exception и следующий webhook снова вызывает reset всех nodes: `src/Payment/TrafficAddonService.php:122-171`.
- Автоматический reset при ошибке не двигает `next_reset_at`; через час допускается новая попытка всех nodes: `src/Vpn/TrafficResetService.php:40-65`.

Риск: node, уже успешно сброшенный на первой попытке, может быть сброшен повторно после накопления нового трафика, пока другой node остаётся неисправным. Это потенциально даёт дополнительный неоплаченный объём. Требуется per-order/per-period ledger по access ID и retry только failed nodes. Для global/legacy reset желательно read-back подтверждение счётчика.

### PR-3XUI-05 — Fail2ban-status и connection telemetry полностью доверяют node

- `fail2banStatus.obj.usable` либо комбинация `enabled && installed` преобразуются в `ip_limit_usable`: `src/Vpn/ThreeXUiClient.php:341-356`.
- `ConnectionActivityService` использует это только для warning и вычисляет risk по числу возвращённых IP: `src/Vpn/ConnectionActivityService.php:53-76,220-230`.

Это не самостоятельная подтверждённая уязвимость: configured 3X-UI node является источником этой телеметрии, а код не использует `usable=true` как основание для выдачи доступа. Но скомпрометированный/ложный node может скрыть нарушения. UI и отчёты должны маркировать данные как self-reported telemetry, хранить freshness и не считать `usable=true` доказательством enforcement. Значения unexpected type следует отклонять, а не приводить `(bool)`.

## 5. Hardening-рекомендации

### HR-3XUI-01 — Login/session и cookies

- Реализовано: explicit `login` mode или automatic session use при отсутствии token: `src/Vpn/ThreeXUiClient.php:744-758`.
- Реализовано: login cookie отправляется на последующие API calls; CSRF token запрашивается и добавляется к unsafe methods: `src/Vpn/ThreeXUiClient.php:775-813`. Fake-тест проверяет Cookie и `X-CSRF-Token`: `tests/run.php:322-392`.
- `auto` не fallback-ит с невалидного Bearer token на сохранённый login/password; это availability/operational behavior, не доказанная уязвимость: `src/Vpn/ThreeXUiClient.php:744-770`.
- Ужесточить: login считать успешным только при валидном JSON `success=true` и ожидаемом session cookie; сейчас HTTP 200 + non-JSON проходит первую проверку, если cookie присутствует: `src/Vpn/ThreeXUiClient.php:785-799`.
- Ужесточить: в session mode не выполнять unsafe request без CSRF token; сейчас запрос всё же отправляется, а специальная ошибка возникает только если node ответит 401/403/419: `src/Vpn/ThreeXUiClient.php:755-768`.
- Парсер headers перезаписывает повторные `Set-Cookie` и сохраняет только один header/value: `src/Core/HttpClient.php:51-57`, `src/Vpn/ThreeXUiClient.php:795-799`. Использовать cookie jar либо строгий выбор ожидаемого cookie по имени; не принимать cookie с CR/LF/невалидным именем.

### HR-3XUI-02 — URL construction и path parameters

- Положительно: email, UUID в path и `subId` кодируются через `rawurlencode`; inbound IDs приводятся к int: `src/Vpn/ThreeXUiClient.php:49-60,97-122,130-199,617-666`.
- Нормализовать `base_url` в structured URI, запретить query/fragment/userinfo и собирать path через URI builder, а не строковую конкатенацию: `src/Vpn/ThreeXUiClient.php:759-765,785-805`.
- `subPath` из node settings сейчас вставляется без segment encoding: `src/Vpn/ThreeXUiClient.php:735-737`. Проверять допустимый path и запрещать `?`, `#`, backslash, control characters.
- Отфильтровывать inbound IDs `>0` в самом client boundary, даже если caller уже валидирует.

### HR-3XUI-03 — Ошибки и секреты

- API token, login/password не включаются в UI и хранятся encrypted; backup export их исключает. Это положительные controls.
- Не сохранять raw upstream body в `last_check_message`/`last_error`. Сейчас non-JSON body до 500 символов становится exception: `src/Vpn/ThreeXUiClient.php:896-904`, затем может храниться `InboundSyncService::markError()`: `src/Vpn/InboundSyncService.php:107-110`.
- Хранить внутренний error code/request ID, а пользователю и обычному оператору показывать нейтральное сообщение. Полный технический detail — только owner/security log с redaction.
- Не включать base URL userinfo, token, Cookie, CSRF, UUID/subId и raw link в logs/metrics.

### HR-3XUI-04 — Response validation

- Положительно: malformed JSON превращается в `null`, а API success требует 2xx, array JSON и boolean `success/ok=true`: `src/Core/HttpClient.php:82-91`, `src/Vpn/ThreeXUiClient.php:888-904`.
- `listInbounds()` проверяет array и положительный ID, но нужно ограничить число элементов и длину `remark/tag/protocol`: `src/Vpn/ThreeXUiClient.php:245-275`.
- Ввести schema validation для global client, inbound list, activity, settings и fail2ban status; не использовать широкие рекурсивные обходы неограниченной глубины для недоверенного response.
- `fetchPublicSubscription()` принимает любой непустой 2xx body, но `ProvisioningService::extractLinks()` затем должен оставить только поддерживаемые schemes. Сохранить этот allowlist и добавить лимиты числа/длины links.

### HR-3XUI-05 — Удаление и повторные операции

- Положительно: global delete после success проверяет отсутствие client; legacy delete проверяет каждый inbound: `src/Vpn/ThreeXUiClient.php:158-199`.
- Положительно: plan change сначала отзывает старые remote accesses, и лишь затем удаляет local rows/меняет plan: `src/Vpn/SubscriptionAdminService.php:112-171,327-349`.
- Положительно: rotate не удаляет local accesses, пока disable не прошёл на всех nodes: `src/Vpn/SubscriptionAdminService.php:174-208`.
- Добавить read-back к update/disable/reset, operation ledger и per-node desired/applied state. Сетевой 2xx + `success=true` не должен быть единственным доказательством критического изменения.

## 6. Матрица пунктов задачи

| Проверка | Результат | Основное доказательство |
|---|---|---|
| SSRF через `base_url` | подтверждена, 3XUI-01 | `AdminController.php:477-486,535-547`; `ThreeXUiClient.php:759-765` |
| localhost/private networks | не запрещены | `HttpClient.php:15-65` |
| DNS rebinding | защиты нет | отсутствуют resolve/check/pin; запрос уходит через обычный `curl_init` |
| redirect | положительный control: не follow | `HttpClient.php:44` |
| TLS verification | включён по умолчанию, но не обязателен | `schema.sql:172`; `nodes/form.php:49` |
| `verify_tls=false` | отключает peer и host checks; 3XUI-02 | `HttpClient.php:47-48` |
| credential leakage | подтверждена при endpoint substitution/HTTP/TLS-off, 3XUI-02 | `AdminController.php:493-528`; `ThreeXUiClient.php:745-790` |
| API token | encrypted at rest, Bearer in request, нет origin binding | `Crypto.php:11-60`; `ThreeXUiClient.php:745-750` |
| login/session fallback | session при mode `login` или отсутствии token; auth-failure token->login fallback нет | `ThreeXUiClient.php:744-770` |
| cookie handling | один cookie pair, вручную; multiple Set-Cookie корректно не моделируются | `HttpClient.php:51-57`; `ThreeXUiClient.php:795-799` |
| CSRF 3X-UI | token запрашивается/отправляется; без token unsafe request всё же пробуется | `ThreeXUiClient.php:755-768,800-813` |
| timeout | connect <=10 s, total 20 s | `HttpClient.php:45-46` |
| response-size limits | отсутствуют; 3XUI-03 | `HttpClient.php:41-91` |
| malformed JSON | отклоняется как API success; hardening schema остаётся | `HttpClient.php:82-91`; `ThreeXUiClient.php:888-904` |
| URL construction | строковая конкатенация; нужна structured validation | `ThreeXUiClient.php:759-765,785-805` |
| path injection | email/subId encoded, inbound -> int; `subPath` требует hardening | `ThreeXUiClient.php:49-60,115-150,617-737` |
| inbound ID manipulation | потенциальный риск PR-3XUI-01 | `AdminController.php:2661-2713`; `schema.sql:244-254` |
| provisioning inconsistencies | потенциальный риск PR-3XUI-02 | `ProvisioningService.php:58-77,215-398` |
| rollback | полного rollback remote операций нет; roll-forward частично поддержан | те же файлы; duplicate recovery `ThreeXUiClient.php:40-94` |
| partial multi-node failure | сохраняется и репортится, но compensation/job отсутствуют | `ProvisioningService.php:60-77`; `SubscriptionAdminService.php:288-324` |
| повторное создание access | local unique + remote recovery есть; concurrency runtime не проверена | `schema.sql:414`; `ThreeXUiClient.php:40-94` |
| изменение Flow | allowlist двух значений; частичное применение без durable retry | `AdminController.php:480,489-491,530-557`; `ProvisioningService.php:140-184` |
| удаление access | remote-first и read-back проверки реализованы | `ThreeXUiClient.php:158-199`; `SubscriptionAdminService.php:327-349` |
| Fail2ban-status trust | self-reported warning, не enforcement; PR-3XUI-05 | `ThreeXUiClient.php:341-356`; `ConnectionActivityService.php:65-72` |

## 7. Отсутствие информации и ограничения

1. Не указан и не подтверждён runtime-version/commit 3X-UI; совместимость конкретных endpoints, CSRF contract и семантика `usable`, `limitIp`, `limitHwid` не проверялись против внешнего node.
2. Не известны production PHP/cURL versions, compiled cURL protocols, DNS resolver/cache, `memory_limit`, CA bundle и egress firewall.
3. Не проверены production-значения `vpn_nodes`; secrets и live DB не открывались.
4. Не дана формальная матрица полномочий: должен ли обычный `vpn` operator иметь право менять endpoint/credentials и выбирать любой inbound. Поэтому PR-3XUI-01 оставлен потенциальным риском.
5. Не выполнены runtime/concurrency tests. Команда `php -v` в локальной среде завершилась точной ошибкой: `zsh:1: command not found: php`.
6. Существующие fake-тесты подтверждают happy paths login cookie/CSRF, update payload, reset/delete, provisioning, Flow и basic idempotency (`tests/run.php:317-438,770-850,1004-1064`), но не покрывают SSRF, DNS rebinding, oversized response, endpoint credential binding, partial revocation и multi-node partial reset.

## 8. Передать следующему этапу

1. **RBAC:** `Auth::canAdmin()` считает оператора без единой строки в `admin_permissions` допущенным ко всем секциям, кроме `staff`: `src/Core/Auth.php:70-74`. Это расширяет круг возможных пользователей 3XUI-01/02, но полный RBAC-аудит не выполнялся в этом этапе.
2. **Error disclosure:** raw provider/node exceptions записываются в `subscriptions.last_error`, а для subscription status `error` выводятся пользователю: `src/Vpn/ProvisioningService.php:64-77`; `views/cabinet.php:104`. Нужен отдельный review классификации и redaction ошибок.
3. **Общий outbound HTTP layer:** тот же `HttpClient` используется не только 3X-UI. После исправления SSRF/size policy нужно отдельно инвентаризировать все callers, не расширяя автоматически allowlist private networks.

## 9. Приоритет исправлений

1. **P0:** закрыть 3XUI-01 и 3XUI-02 вместе: owner/privileged endpoint management, URL/IP policy на каждый запрос, DNS pinning, credential-origin binding, обязательные HTTPS/TLS checks.
2. **P0:** исправить 3XUI-04 через durable per-node revocation state и retry.
3. **P1:** ограничить response size/decompressed bytes (3XUI-03).
4. **P1:** валидировать inbound IDs server-side и добавить per-node operation ledger для provisioning/reset/Flow.
5. **P2:** ужесточить cookie/CSRF/schema/error handling и маркировку Fail2ban telemetry.
