# Аудит безопасности subscription и device-limit

Дата: 2026-08-26  
Проверенный checkout: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`  
Версия из `VERSION`: `0.3.42`

## 1. Границы и методика

Проверены реализация и связанные данные:

- `SubscriptionController`;
- `SubscriptionService`;
- `SubscriptionLinkNamer`;
- `ConnectionActivityService`;
- `ProvisioningService`;
- необходимые для потока методы `SubscriptionAdminService`, `ThreeXUiClient`, `Router`, `Database`, `Web`, `View`, `Id`, `Crypto`;
- маршруты в `public/index.php`;
- UI `views/subscription/show.php`, `views/layouts/subscription.php`, `public/assets/subscription.js`;
- таблицы `subscriptions`, `subscription_tombstones`, `vpn_accesses`, `device_registrations`, `vpn_connection_activity`, `vpn_connection_ips` в MySQL- и SQLite-схемах;
- относящиеся к механизму локальные тесты в `tests/run.php`.

README и предыдущие материалы `/audit/` не использовались как доказательство. Активных запросов к внешним серверам и production-изменений не выполнялось. Production-код не изменялся.

Классификация в этом документе:

- **подтверждённая уязвимость** — есть законченный путь эксплуатации, следующий из кода;
- **потенциальный риск** — опасный сценарий зависит от не предоставленной runtime/deployment/provider-конфигурации;
- **hardening** — усиление защиты без доказанного практически значимого пути эксплуатации;
- **отсутствие информации** — вывод нельзя подтвердить данным checkout.

## 2. Итог

Подтверждено четыре проблемы: три Medium и одна Low. Critical и High в заданной области не подтверждены.

| ID | Severity | Кратко | Класс |
|---|---|---|---|
| SUB-01 | Medium | HWID доверяется управляемому клиентом заголовку: лимит можно обходить повторным ID или исчерпать поддельными ID | подтверждённая уязвимость |
| SUB-02 | Medium | Та же bearer sub-ссылка даёт анонимное управление устройствами | подтверждённая уязвимость |
| SUB-03 | Medium | Bearer-токены и готовые VPN-ключи хранятся в открытом виде в БД и файловом cache | подтверждённая уязвимость |
| SUB-04 | Low | Секретная HTML-страница `/view` не запрещает browser/proxy caching | подтверждённая уязвимость |

Главный архитектурный вывод: `device_registrations` ограничивает не фактические устройства, а число различных строк, которые предъявитель bearer-токена прислал в одном из настраиваемых HTTP-заголовков. `ConnectionActivityService` отдельно наблюдает IP на 3X-UI, но не превращает HWID в доказанную идентичность устройства и сам ничего не блокирует.

## 3. Карта реализации

### 3.1. Маршруты и типы ответа

| Операция | Маршрут | Метод/код | Результат |
|---|---|---|---|
| raw subscription | `GET/HEAD /s/{token}` | `public/index.php:60-65,147-151`; `SubscriptionController::show`, строки 25-69 | Base64 с raw links; HTML не выбирается по `Accept`/User-Agent |
| HTML view | `GET/HEAD /s/{token}/view` | `SubscriptionController::view`, строки 71-155 | персональная страница, sub-ссылка, QR, deep links, devices, activity, иногда raw keys |
| удалить HWID | `POST /s/{token}/devices/{deviceId}/delete` | `SubscriptionController::deleteDevice`, строки 157-169 | удаление регистрации, авторизация только token + anonymous-session CSRF |
| admin rotation | `POST /admin/subscriptions/{id}/rotate` | `public/index.php:206`; `AdminController::rotateSubscription`, строки 1394-1411 | отзыв remote clients, новый token, новая выдача |
| admin reset devices | `POST /admin/subscriptions/{id}/devices/reset` | `public/index.php:205`; `AdminController::resetSubscriptionDevices`, строки 1378-1391 | удаление всех локальных HWID данной подписки |

`Router::dispatch` преобразует `HEAD` в `GET` (`src/Core/Router.php:27-34`). В raw-контроллере `HEAD` явно получает только headers без body и без `registerDevice` (`src/Http/SubscriptionController.php:39-52`). В `view()` отдельной ветки для `HEAD` нет: выполняется весь сбор данных и рендер; подавление тела зависит от SAPI/web-server и в текущем окружении runtime не проверено.

### 3.2. Жизненный цикл token

1. `Id::token(16)` использует `random_bytes(16)` и Base64URL без padding (`src/Core/Id.php:23-26`): 128 бит CSPRNG-энтропии, обычно 22 URL-safe символа.
2. Обычная выдача создаёт token через `Id::token(16)` в `ProvisioningService::createSubscription` (`src/Vpn/ProvisioningService.php:423-449`). Legacy import использует тот же генератор (`src/Import/LegacyImportService.php:580-597`).
3. Token хранится в `subscriptions.subscription_token` в открытом виде и выбирается точным SQL-предикатом (`src/Vpn/SubscriptionService.php:23-35`).
4. Rotation сначала требует успешного отзыва всех remote accesses, затем удаляет devices/accesses и записывает новый `Id::token(16)` в транзакции (`src/Vpn/SubscriptionAdminService.php:174-208`). Старый token после rotation не сохраняется как tombstone и возвращает 404.
5. При полном удалении старый token сохраняется в `subscription_tombstones`, после чего удаляется subscription (`src/Vpn/SubscriptionAdminService.php:211-225,280-285`).
6. URL с token формируется для кабинета, Telegram-сообщений и reminders (`src/Http/WebController.php:238-268`; `src/Vpn/ProvisioningService.php:540-560`; `src/Domain/SubscriptionReminderService.php:203-217`; `src/Telegram/BotService.php:720-776`).

Положительный контроль: вероятность CSPRNG-коллизии при 128 битах практически пренебрежима, а `UNIQUE` на `subscriptions.subscription_token` не даст молча принять коллизию (`database/schema.sql:345-366`; `database/schema.sqlite.sql:345-366`). Отдельного retry при невероятной коллизии нет — INSERT завершится ошибкой, а не выдачей чужого доступа.

### 3.3. Связанные таблицы

| Таблица | Секреты/состояние | Ограничения и удаление |
|---|---|---|
| `subscriptions` | plaintext `subscription_token`, status, expiry, device/traffic limits | unique token, FK user/plan/order (`database/schema.sql:345-366`) |
| `subscription_tombstones` | plaintext прежний token, plan name, deletion time | token — PK; retention/cleanup в коде не найден (`database/schema.sql:368-372`) |
| `vpn_accesses` | `client_uuid`, `sub_id`, `remote_subscription_url`, plaintext JSON `raw_links`, `remote_payload` | unique `(subscription_id,node_id)`, cascade от subscription (`database/schema.sql:399-418`) |
| `device_registrations` | SHA-256 fingerprint, обрезанный plaintext header label, UA, IP | unique `(subscription_id,fingerprint_hash)`, cascade от subscription (`database/schema.sql:420-432`) |
| `vpn_connection_activity` | агрегаты online/traffic/risk | PK `access_id`, cascade от access/subscription/node (`database/schema.sql:434-454`) |
| `vpn_connection_ips` | полные IP и timestamps | PK `(access_id,ip_address)`, cascade от access (`database/schema.sql:456-465`) |

SQLite-схема содержит те же таблицы, unique/FK-связи (`database/schema.sqlite.sql:345-465`). Безопасная проверка загрузкой `database/schema.sqlite.sql` в `sqlite3 :memory:` подтвердила наличие шести таблиц, unique-индексов `subscriptions.subscription_token` и `(device_registrations.subscription_id,fingerprint_hash)`, а также `ON DELETE CASCADE` от `device_registrations` к `subscriptions`.

## 4. Подтверждённые уязвимости

### SUB-01 — Самодекларируемый HWID позволяет обход и исчерпание device-limit

- **Severity:** Medium
- **CWE:** CWE-290 — Authentication Bypass by Spoofing; дополнительно CWE-345 — Insufficient Verification of Data Authenticity
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:**
  - `config/app.php:51-54`;
  - `src/Vpn/SubscriptionService.php:153-220,453-503,529-542`;
  - `src/Vpn/ProvisioningService.php:282-298`;
  - `src/Vpn/SubscriptionAdminService.php:288-310`;
  - `src/Vpn/ThreeXUiClient.php:97-123,277-425`;
  - `database/schema.sql:420-432`;
  - `database/schema.sqlite.sql:420-432`.
- **Условия эксплуатации:** атакующий или недобросовестный клиент имеет действующую sub-ссылку и может задать `X-HWID`, `X-Device-ID`, `X-Client-ID` либо `X-Installation-ID`, либо уже получил raw VPN links из subscription payload.
- **Последствия:**
  - несколько физических устройств могут предъявлять одну строку HWID и занимать один слот;
  - предъявитель token может послать разные строки и заполнить все слоты до `device_limit`, блокируя легитимные клиенты;
  - полученные raw links можно использовать, вообще не обращаясь повторно к endpoint HWID;
  - локальный реестр не доказывает устройство и не может быть основным механизмом коммерческого device-limit.
- **Доказательство из кода:**
  1. Список доверяемых заголовков конфигурируется как обычные HTTP headers (`config/app.php:51-54`).
  2. `registerDevice()` берёт первое непустое значение без подписи, challenge, enrollment или attestation (`src/Vpn/SubscriptionService.php:455-474`).
  3. Fingerprint — `SHA-256(subscription_token | header-name:value)` (`строки 475-477`). SHA-256 защищает от случайной hash-коллизии, но не от повторного использования или выбора исходной строки атакующим.
  4. Если fingerprint уже есть, код только обновляет `last_seen_at`/IP и не занимает новый слот (`строки 484-490`). Поэтому одинаковый поддельный ID на любом числе устройств считается одним устройством.
  5. Разные строки добавляются до счётчика `device_limit` (`строки 491-503`) и позволяют исчерпать доступные слоты.
  6. После регистрации endpoint возвращает Base64 готовых VLESS/VMess/Trojan/etc. links (`src/Vpn/SubscriptionService.php:153-220`); соединение по raw link проходит напрямую к узлу и не вызывает `registerDevice()`.
  7. `limitIp` и `limitHwid` передаются в 3X-UI (`src/Vpn/ProvisioningService.php:282-298`), но `ThreeXUiClient::provision()` проверяет существование клиента и attachments, не подтверждает принятие/исполнение этих полей (`src/Vpn/ThreeXUiClient.php:26-94,847-858`). Это не устраняет подтверждённый обход локального HWID.
- **Безопасный способ проверки:** на локальной тестовой БД создать active subscription с `device_limit=1`; выполнить два GET с одинаковым `X-HWID` и разными User-Agent — в `device_registrations` останется одна строка; новый `X-HWID` получит notice `device_limit`. Затем декодировать ранее выданный payload локально и убедиться, что использование raw link не обращается к `/s/{token}`. Не подключаться к внешнему узлу.
- **Исправление:**
  1. Явно переименовать текущий контроль в «лимит зарегистрированных subscription clients», если именно это является продуктовой моделью.
  2. Для реального device-limit выдавать отдельный per-device credential после аутентифицированного enrollment в кабинете/боте; credential должен быть случайным, отзывным и связанным с server-side device record. Не принимать произвольный ID как доказательство устройства.
  3. Если поддерживается клиентская криптография — challenge-response с уникальным ключом установки; при отсутствии — считать header только telemetry, не authorization.
  4. Отдельно проверять реальное применение provider-side `limitIp/limitHwid` на поддерживаемой версии 3X-UI и fail closed при несовпадении сохранённого клиента с ожидаемыми limit-полями.
  5. Ограничить частоту новых enrollment на token/IP и уведомлять владельца о новом устройстве.
- **Regression test:**
  - два независимо enrolled устройства не могут использовать один credential;
  - произвольный `X-HWID` без действующего device credential не создаёт slot;
  - повтор credential разрешён только тому же устройству/ключу;
  - `N+1` одновременных enrollment при limit `N` дают ровно `N` строк и один отказ;
  - provider read-back подтверждает `limitIp/limitHwid`, либо provisioning завершается контролируемой ошибкой.

### SUB-02 — Bearer sub-ссылка даёт анонимное управление HWID-устройствами

- **Severity:** Medium
- **CWE:** CWE-863 — Incorrect Authorization
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:**
  - `public/index.php:60-65,147-151`;
  - `src/Http/SubscriptionController.php:71-169`;
  - `src/Vpn/SubscriptionService.php:289-320`;
  - `views/subscription/show.php:105-135`;
  - для сравнения корректного ownership: `src/Telegram/BotService.php:1028-1069`.
- **Условия эксплуатации:** атакующий получил bearer sub-token из приложения, QR, deep link, browser history, Telegram, лога или с другого устройства. Знать кабинетный пароль/Telegram account не требуется.
- **Последствия:** просмотр списка HWID, времени активности и маскированных IP; удаление устройств жертвы; освобождение слота и регистрация своего ID; повторяющийся отказ в обслуживании легитимному клиенту. Если тариф позволяет UI-показ ключей, `/view` также показывает готовые raw links.
- **Доказательство из кода:**
  1. Публичный subscription-host публикует POST `/s/{token}/devices/{deviceId}/delete` без `Auth::requireUser()` (`public/index.php:60-65`).
  2. `SubscriptionController::deleteDevice()` проверяет CSRF anonymous PHP session и существование token, после чего вызывает удаление (`src/Http/SubscriptionController.php:157-169`). CSRF защищает от blind cross-site POST, но не устанавливает владельца bearer token.
  3. `/view` сам выдаёт anonymous-session CSRF и числовой device ID в форме (`views/subscription/show.php:132-135`), поэтому любой предъявитель token может получить всё необходимое для POST.
  4. SQL корректно ограничивает deletion текущим `subscription_id` (`src/Vpn/SubscriptionService.php:313-320`): cross-subscription IDOR через подмену одного `deviceId` закрыт, но анонимное управление устройствами своей найденной по bearer token подписки остаётся.
  5. В Telegram уже есть более сильный вариант: перед list/delete проверяется `subscriptions.user_id = current user.id` (`src/Telegram/BotService.php:1028-1069`).
- **Безопасный способ проверки:** только на локальной фикстуре: открыть `/s/{victim-token}/view` в новой anonymous session, извлечь `_csrf` и device ID, выполнить локальный POST удаления, затем проверить отсутствие строки. Не использовать production token.
- **Исправление:** сделать `/s/{token}/view` read-only и перенести delete в аутентифицированный кабинет или оставить в Telegram-потоке с проверкой `user_id`. Если публичная device-страница обязательна, использовать отдельный короткоживущий management token с узкой операцией и ротацией, не raw subscription bearer.
- **Regression test:** anonymous bearer может получить raw subscription, но POST device-delete возвращает 401/403; авторизованный владелец удаляет только device своей subscription; чужой пользователь и подмена device ID получают 404/403; CSRF остаётся обязательным.

### SUB-03 — Subscription credentials хранятся в открытом виде в БД и cache

- **Severity:** Medium
- **CWE:** CWE-312 — Cleartext Storage of Sensitive Information
- **OWASP:** A02:2021 — Cryptographic Failures
- **Затронутые файлы:**
  - `database/schema.sql:345-372,399-418`;
  - `database/schema.sqlite.sql:345-372,399-418`;
  - `src/Vpn/ProvisioningService.php:215-239,282-393,423-449`;
  - `src/Vpn/SubscriptionService.php:23-45,153-221,224-287`;
  - `src/Vpn/SubscriptionAdminService.php:211-225,280-285`;
  - `src/Core/Crypto.php:9-60`.
- **Условия эксплуатации:** read-доступ к SQLite/MySQL, database dump/backup, filesystem cache или ошибочно выданные права группе/оператору. APP_KEY для чтения этих полей не требуется.
- **Последствия:** массовый захват sub-ссылок; прямое использование всех сохранённых VPN keys; обход локального HWID endpoint посредством raw links; восстановление удалённых token из бессрочных tombstones; продолжительная компрометация до отзыва remote clients.
- **Доказательство из кода:**
  1. `subscriptions.subscription_token` и `subscription_tombstones.subscription_token` — обычные CHAR/VARCHAR/TEXT (`database/schema.sql:345-372`; SQLite: те же строки).
  2. Lookup выполняется по plaintext token (`src/Vpn/SubscriptionService.php:23-45`). Tombstone также хранит исходный token (`src/Vpn/SubscriptionAdminService.php:280-285`).
  3. Provisioning сохраняет готовые URI с UUID/password/auth в `vpn_accesses.raw_links`, remote URL и весь `remote_payload` обычным JSON (`src/Vpn/ProvisioningService.php:282-393`). Base64 subscription payload — кодирование, не шифрование.
  4. `clientPayload()` сохраняет готовый Base64 payload в `storage/cache/subscription-{id}.txt` без application encryption (`src/Vpn/SubscriptionService.php:153-221`). Installers создают каталог `storage/cache` с режимом `0770`, но режим файла зависит от process umask.
  5. В проекте уже есть AES-256-GCM `Crypto` для чувствительных node credentials (`src/Core/Crypto.php:9-60`), однако subscription token/raw links этим слоем не защищаются.
- **Безопасный способ проверки:** на локальной тестовой БД выбрать только `length(subscription_token)`, логический тест `subscription_token IS NOT NULL` и наличие `://` в расшифрованном JSON без печати значений; проверить, что cache-файл декодируется Base64 без APP_KEY. Не выводить реальные credentials в консоль/отчёт.
- **Исправление:**
  1. Хранить `token_hash = HMAC-SHA-256(APP_KEY-derived lookup key, token)` для поиска и AEAD-encrypted token только если UI обязан повторно показать исходную ссылку. Для tombstone достаточно hash.
  2. Шифровать `raw_links`, `remote_subscription_url` и секретные части `remote_payload` AEAD с versioned key ID; минимизировать `remote_payload`.
  3. Либо не сохранять plaintext cache, либо шифровать его и задавать файл `0660/0600` явно; document root должен оставаться `public/`.
  4. Ввести key-rotation/migration и ограниченный срок хранения tombstones; при компрометации выполнять remote key rotation, а не только token rotation.
- **Regression test:** в raw SQLite/MySQL dump и cache нет ни исходного token, ни `vless://`/`vmess://`/других URI; корректный APP_KEY расшифровывает данные; неверный ключ и изменённый ciphertext fail closed; lookup по token hash остаётся case-sensitive; tombstone возвращает notice по hash.

### SUB-04 — HTML `/view` допускает caching страницы с bearer token и raw keys

- **Severity:** Low
- **CWE:** CWE-525 — Use of Web Browser Cache Containing Sensitive Information
- **OWASP:** A05:2021 — Security Misconfiguration
- **Затронутые файлы:**
  - `src/Http/SubscriptionController.php:71-155,185-247`;
  - `views/subscription/show.php:67-81,137-165,176-184`;
  - `views/layouts/subscription.php:1-2`;
  - `src/Core/View.php:9-25`.
- **Условия эксплуатации:** владелец открывает `/s/{token}/view` в общем/неуправляемом браузерном профиле, либо ответ проходит через неправильно настроенный intermediary cache. Позже атакующий получает доступ к history/cache/profile.
- **Последствия:** восстановление bearer URL, QR/deep links и, при `show_keys`, raw VPN credentials; после этого возможны использование подписки и сценарий SUB-02.
- **Доказательство из кода:**
  1. Raw и notice responses явно получают `Cache-Control: private, no-store, no-cache, must-revalidate` (`src/Http/SubscriptionController.php:192-247`).
  2. `view()` перед `View::render()` не выставляет `Cache-Control`, `Pragma` или `Expires` (`строки 71-155`). Layout также содержит только HTML metadata/assets (`views/layouts/subscription.php:1-2`).
  3. HTML содержит полную sub-ссылку в тексте и `data-*`, deep-link `href`, QR source и иногда raw keys (`views/subscription/show.php:67-81,137-165,176-184`). Сам URL `/view` также попадает в browser history.
- **Безопасный способ проверки:** на локальном экземпляре запросить GET/HEAD `/s/{test-token}/view` и проверить отсутствие `Cache-Control: no-store`; в отдельном тестовом browser profile проверить back/forward и disk cache после закрытия вкладки. Не использовать реальный token.
- **Исправление:** выставлять для всех `/s/*` HTML/ошибок `Cache-Control: private, no-store, max-age=0`, `Pragma: no-cache`, `Expires: 0`; не использовать Service Worker/storage для этой страницы. Предпочтительно открывать management view по short-lived authenticated URL, а raw token не оставлять в browser address/history.
- **Regression test:** GET и HEAD active/expired/deleted `/view` всегда содержат `no-store`; автоматический browser test не восстанавливает secret-bearing DOM из HTTP cache после offline/back; raw endpoint сохраняет текущие no-store headers.

## 5. Матрица запрошенных проверок

| Проверка | Результат | Класс и evidence |
|---|---|---|
| entropy/token generation | 128 бит CSPRNG через `random_bytes(16)` | положительный контроль; `Id::token`, `ProvisioningService::createSubscription`, legacy import |
| token storage | token, tombstone, raw links и cache plaintext | **SUB-03** |
| token rotation | admin-only POST+CSRF; сначала revoke всех remote clients, затем новый token/devices/accesses; fail closed при remote revoke error | положительный контроль; `SubscriptionAdminService::rotateAccess` |
| token leakage | token намеренно передаётся кабинету, Telegram, QR и app handlers; фактическая политика доверия Telegram не предоставлена | exposure surface; PR-01 ниже |
| access logs | token находится в URI; shipped Nginx fragment не редактирует/отключает inherited access log | **потенциальный риск PR-01**, т.к. полный production `server{}`/log pipeline не дан |
| referrer leakage | глобальный `strict-origin-when-cross-origin` скрывает path cross-origin, но передаёт полный URL same-origin assets | частичная защита; PR-01 |
| browser history | `/s/{token}/view` и raw URL могут сохраняться в локальном history; отдельного clean management URL нет | риск, усиливающий SUB-04/SUB-02 |
| caching | raw/notice — no-store; HTML `/view` — без запрета | **SUB-04** |
| GET/HEAD | raw HEAD без body и без регистрации; GET регистрирует device перед cache; view HEAD проходит полную GET-логику | raw положительный; view runtime/SAPI — отсутствие информации |
| HTML vs raw | строго разные `/view` и `/s/{token}`; `Accept`/UA не переключают формат | положительный контроль; `SubscriptionController::show/view` |
| expired subscriptions | время проверяется независимо от status; raw возвращает безопасный dummy notice; view скрывает URL/apps/keys/devices; cron отключает remote client | положительный локальный контроль + PR-03 provider/runtime |
| deleted subscriptions | remote delete должен успешно пройти до локального удаления; создаётся tombstone; raw/view не дают ключи | положительный контроль; indefinite plaintext tombstone входит в SUB-03/H-04 |
| tombstones | сохраняют token+plan+deleted_at, отдают 200 dummy notice; retention не найден | функционально безопасный ответ, storage/retention hardening |
| raw keys | scheme allowlist при provisioning/extract; UI escaping; plaintext persistence и direct-use bypass | положительная фильтрация; **SUB-01/SUB-03** |
| QR | строится локальным vendored JS в canvas, внешнего QR API нет | положительный контроль; token намеренно виден камере/сканеру |
| deep links | Karing/v2rayNG parameters URL-encoded; token URL-safe; Hiddify/INCY получают полный bearer URL | injection не подтверждён; локальный app handler становится доверенной стороной |
| X-HWID/X-Device-ID trust | первое непустое клиентское значение без proof | **SUB-01** |
| spoofing/reuse | произвольный и повторяемый ID | **SUB-01** |
| collision | SHA-256 hash collision практически нереальна; semantic collision/reuse тривиальна, т.к. строку выбирает клиент | криптография положительна, модель identity уязвима |
| максимальная длина | до hash длина не ограничена; в `label` только `mb_substr(...,190)`, UA ограничен 500 | **потенциальный риск PR-04**, web-server header limits неизвестны |
| DoS device IDs | число строк на одну subscription ограничено `device_limit` (max 100 в admin/provisioning), но token holder может занять все слоты | **SUB-01**; не подтверждён unbounded DB-growth по одному token |
| освобождение слота | удаление строки сразу уменьшает count; remote `limitHwid` state при этом отдельно не сбрасывается кодом | локально реализовано; provider consistency — PR-02 |
| ownership deleteDevice | SQL scoping к subscription корректен; public mutation авторизуется тем же bearer token | **SUB-02** |
| race registration | MySQL: subscription row `FOR UPDATE`; SQLite: `BEGIN IMMEDIATE`; unique constraint | положительный контроль, обход гонкой не подтверждён |
| обход лимита | одинаковый header на многих устройствах и direct raw keys | **SUB-01** |
| NAT/IP | `limitIp=device_limit`; NAT агрегирует устройства, roaming/IPv6 могут размножать IP; activity только наблюдает | **потенциальный риск PR-02** |
| несовместимые клиенты | без одного из headers выдаётся dummy `hwid_missing`, реальных keys нет | fail closed, но compatibility зависит от client matrix — отсутствие информации |

## 6. Положительные контроли

1. Token создаётся CSPRNG, а не timestamp/UUID/PRNG (`src/Core/Id.php:23-26`).
2. Raw и notice ответы имеют `no-store`, `nosniff`, text/plain и attachment disposition (`src/Http/SubscriptionController.php:192-247`).
3. Expiry проверяется по фактическому `expires_at`, даже если cron ещё не сменил status (`src/Http/SubscriptionController.php:39-47,103-124`).
4. Expired/deleted/HWID/device-limit notices содержат только non-functional localhost placeholder, не реальные keys (`src/Vpn/SubscriptionService.php:47-65`).
5. HTML и raw endpoints разделены явно; browser-like UA не получает HTML с raw endpoint.
6. `deleteDevice` SQL scoped одновременно по device ID и subscription ID (`src/Vpn/SubscriptionService.php:313-320`).
7. Device registration сериализована: `SELECT ... FOR UPDATE` для MySQL и `BEGIN IMMEDIATE` для SQLite; unique constraint страхует duplicate fingerprint (`src/Vpn/SubscriptionService.php:478-503`; `src/Core/Database.php:61-99`).
8. QR строится локально; third-party QR service не получает token (`public/assets/subscription.js:4-40`).
9. Link names и raw values экранируются в HTML; admin display name кодируется в URI (`SubscriptionLinkNamer`; `views/subscription/show.php`). XSS через link fragment/name в проверенном пути не подтверждён.
10. Delete/rotation сначала требуют успешного remote revoke, поэтому local deletion не маскирует оставшийся на известном узле client (`SubscriptionAdminService::deleteRemoteAccesses`, строки 327-349).
11. Публичный view маскирует IP, хотя БД хранит полный адрес (`ConnectionActivityService::summary`, строки 106-217,315-326).

## 7. Потенциальные риски

### PR-01 — URI token в access logs и same-origin Referer

Token является path segment `/s/{token}` (`public/index.php:60-65`). Глобальный `Referrer-Policy: strict-origin-when-cross-origin` (`public/index.php:17-20`) не отдаёт path cross-origin, что является положительным контролем, но на same-origin запросы CSS/JS/image из subscription layout браузер вправе отправить полный `/s/{token}/view` как Referer (`views/layouts/subscription.php:1-2`). Shipped Nginx fragment не содержит отдельного `access_log off`/redacting log format (`deploy/nginx-vpn-cabinet.conf:1-15`).

Полная production-конфигурация Nginx/CDN и log pipeline не предоставлена, поэтому фактическую запись token в production log нельзя назвать подтверждённой. Если inherited/default access logging включён, компрометация/широкий доступ к log даёт bearer token.

Рекомендация: для subscription host использовать `Referrer-Policy: no-referrer`, отключить либо редактировать access logging `/s/`, убедиться, что asset logs не сохраняют полный Referer, ограничить права/retention/export логов. Не отправлять URI в APM/analytics.

### PR-02 — Реальное enforcement `limitIp/limitHwid` зависит от 3X-UI и сети

Код передаёт одинаковый `device_limit` как `limitIp` и `limitHwid` (`ProvisioningService.php:282-298`; `SubscriptionAdminService.php:288-310`), но read-back этих полей после provisioning отсутствует. `ConnectionActivityService` помечает превышение числа активных IP и status fail2ban, но только сохраняет/показывает риск (`src/Vpn/ConnectionActivityService.php:24-100,220-301`). Блокировки в этом сервисе нет.

NAT позволяет нескольким устройствам выглядеть одним IP; roaming, multi-WAN и IPv6 privacy addresses могут дать ложное превышение. Поэтому `limitIp` нельзя считать эквивалентом device-limit. Точное поведение `limitHwid` и совместимость legacy/global Clients API зависят от версии 3X-UI и не подтверждены локально.

### PR-03 — Expiry partial/error subscriptions зависит от remote expiry и cron

При частичном provisioning некоторые `vpn_accesses` уже могут стать `active`, а итоговый `subscriptions.status` — `error` (`src/Vpn/ProvisioningService.php:60-81,386-397`). `expireDue()` выбирает только `subscriptions.status="active"` (`строки 187-201`), а cleanup — только status `expired` старше семи дней (`ExpiredSubscriptionCleanupService.php:21-47`).

Каждому remote client передаётся `expiryTime`, поэтому при корректной 3X-UI реализация должна остановить ключ сама. Без runtime/provider-проверки нельзя подтвердить остаточный доступ, но error/provisioning rows не покрыты cron-revocation как второй линией защиты. Рекомендуется выбирать все истёкшие не-terminal subscriptions с существующими remote accesses и идемпотентно отключать их независимо от local status.

### PR-04 — Нет application-level ограничения длины device identifier

До SHA-256 значение header не ограничивается; только сохранённый label обрезается до 190 символов (`src/Vpn/SubscriptionService.php:461-477,499-503`). Верхняя граница фактически зависит от Nginx/PHP. Это может давать лишние CPU/memory затраты и несколько разных fingerprints с одинаково выглядящим обрезанным label. Unbounded рост строк по одному token закрыт `device_limit`, поэтому application DoS не подтверждён. Ввести, например, 1–128 bytes, разрешённый charset/нормализацию и reject, а не truncate-before-display.

### PR-05 — Fetch сохранённого remote subscription URL без destination policy

Если `raw_links` пусты, `SubscriptionService` делает server-side GET по `vpn_accesses.remote_subscription_url` (`src/Vpn/SubscriptionService.php:167-212,245-286`). URL происходит из admin template или данных доверенного 3X-UI (`ProvisioningService.php:328-393`; `ThreeXUiClient.php:617-737`). При компрометации node/API или ошибочной admin-конфигурации это может стать SSRF во внутреннюю сеть. Поскольку source требует привилегированного/trusted компонента и фактические node settings не предоставлены, это потенциальный риск. Нужны scheme/port/host allowlist и запрет loopback/private/link-local destinations после DNS resolution.

## 8. Hardening-рекомендации

### H-01 — Сделать token lookup строго бинарным и валидировать формат

MySQL-таблица использует `utf8mb4_unicode_ci`, а `subscription_token CHAR(64)` не задаёт binary collation (`database/schema.sql:345-366`). Поэтому сравнение token на MySQL case-insensitive и допускает case aliases; SQLite TEXT по умолчанию ведёт себя иначе. Case folding одного 22-символьного Base64URL token снижает пространство только по этому фактору примерно до 112 бит — практического brute-force пути всё ещё нет, поэтому это hardening, а не подтверждённая уязвимость.

Исправление: `VARBINARY(32)` для hash либо `VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin`; до SQL проверять канонический regex/длину и одинаково обрабатывать MySQL/SQLite. Добавить тест, что изменение регистра одного символа даёт 404.

### H-02 — Разделить raw bearer и management/view credential

Raw token неизбежно попадает в VPN client, QR и custom-scheme handler. Поэтому он должен иметь минимальные права: только fetch subscription. Для HTML/device management использовать кабинетную session либо отдельный short-lived/scope-limited token. Это одновременно уменьшает последствия утечки через Telegram, history и logs.

### H-03 — Rate limits и наблюдаемость без записи секретов

Добавить лимиты на неизвестные token, новые device enrollments и repeated notices; метрики должны использовать subscription ID/HMAC-prefix, не raw URI/token/header. Отдельно алертить заполнение всех слотов за короткий период и частые delete/re-enroll.

### H-04 — Retention и privacy

Retention для `subscription_tombstones` не найден. Полные IP удаляются через 30 дней только для inactive rows при глобальном `syncActive()` (`src/Vpn/ConnectionActivityService.php:89-99`). Зафиксировать сроки хранения tombstone, device label/IP и connection IP; не хранить исходный device header, если достаточно hash/короткого server label.

### H-05 — Безопасные публичные ошибки

`SubscriptionController::show()` для default `Throwable` возвращает клиенту исходный exception message (`src/Http/SubscriptionController.php:55-68`). В нормальных ветках сообщения контролируемые, но SQL/filesystem/runtime exception может раскрыть внутреннюю деталь. Отдавать стабильный публичный код/текст, а подробность писать в log без token.

## 9. Отсутствие информации и ограничения проверки

Не предоставлены и поэтому не подтверждены:

1. полный production Nginx/aaPanel `server{}`, access/error log format, права, retention, CDN/reverse-proxy cache и APM;
2. точная версия/сборка 3X-UI и её контракт для `limitHwid`, `limitIp`, global/legacy Clients API, expiry и Fail2ban;
3. runtime-состояние cron, результаты последних `expireDue()`/`syncActive()`, orphan/error accesses;
4. фактические права production DB, backup и cache files, encryption at volume/backup level;
5. матрица поддерживаемых версий Karing/Hiddify/v2rayNG/INCY и реально отправляемые ими headers;
6. поведение HEAD `/view` конкретного PHP-FPM/Nginx SAPI;
7. факт эксплуатации перечисленных проблем или утечки реальных token — external/production testing не проводился.

PHP runtime в текущем окружении отсутствует: `php -v` завершился `zsh: command not found: php`. Поэтому `tests/run.php`, HTTP integration и concurrency tests не запускались. Наличие тестов на raw-vs-HTML, HEAD raw, missing HWID, device count/removal, expired/deleted notices подтверждено статическим чтением `tests/run.php:1140-1335,2220-2285`, но это не считается результатом текущего запуска.

## 10. Рекомендуемый порядок исправлений

1. **SUB-02:** убрать mutations с public bearer `/view`, оставить authenticated cabinet/Telegram ownership.
2. **SUB-01:** определить продуктовую модель device-limit и заменить доверие header на enrolled per-device credential; до этого не заявлять HWID как надёжное ограничение устройств.
3. **SUB-03:** ввести token hash/encryption и защиту raw keys/cache, затем миграцию и план key rotation.
4. **SUB-04/PR-01:** `no-store` + `no-referrer` для subscription HTML, редактирование access/APM logs, отдельный management URL.
5. Подтвердить на локальном 3X-UI read-back limit/expiry, NAT/dynamic-IP сценарии и error-subscription cleanup.

## 11. Передать следующему этапу

Новых проблем, явно не относящихся к текущему этапу и требующих отдельного параллельного аудита, не зафиксировано. PR-05 оставлен в этом отчёте как ограниченный subscription-fetch риск без расширения в полный SSRF/network audit.
