# Аудит криптографии, секретов и приватности VPN Cabinet

Дата: 2026-08-26  
Версия пакета: `0.3.42` (`VERSION`)  
Объект проверки: локальный checkout `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`  
Метод: статический анализ production-кода, маршрутов, SQL-схем, UI и тестов. README не использовался как доказательство реализации.

## 1. Резюме

Найдено 8 подтверждённых проблем:

| Severity | Количество |
|---|---:|
| Critical | 0 |
| High | 0 |
| Medium | 5 |
| Low | 3 |
| Info | 0 |

Подтверждённые проблемы:

| ID | Severity | Кратко |
|---|---|---|
| CSPR-01 | Medium | CLI-установщик не ограничивает права на `.env` |
| CSPR-02 | Medium | Полный backup создаёт plaintext-артефакты в постоянном каталоге backup |
| CSPR-03 | Medium | CLI-расшифровщик сохраняет полный расшифрованный backup без безопасного режима файла |
| CSPR-04 | Low | Пароль backup вводится в CLI с включённым echo |
| CSPR-05 | Medium | Сброс пароля не отзывает активные сессии и неиспользованные login tokens |
| CSPR-06 | Low | OTP попадает в session `_old_input` после ошибки формы |
| CSPR-07 | Medium | Cron bearer secret показывается не только владельцу |
| PRIV-01 | Low | Исходный HWID хранится и показывается наряду с достаточным fingerprint hash |

Криптографическое ядро `Crypto` использует AES-256-GCM с новым 96-битным IV от `random_bytes()` и 128-битным tag для каждой операции. В полном backup также используются случайные 128-битный salt, 96-битный IV, AES-256-GCM и PBKDF2-HMAC-SHA256 с 200 000 итераций. Путей повторного использования IV/nonce в проверенном коде не найдено. Основные дефекты находятся вокруг жизненного цикла ключей, файловых прав, plaintext-промежуточных файлов, отзыва credentials и минимизации персональных данных.

Ограничения проверки:

- `php` и `composer` в локальной среде отсутствуют, поэтому PHP unit/integration tests и динамические криптографические проверки не выполнялись;
- доступен только `/usr/bin/openssl` (`LibreSSL 3.3.6`), что не заменяет исполнение PHP-кода;
- production `.env`, реальные ключи, БД, session backend, aaPanel ACL, внешнее хранилище и реальные Telegram/платёжные аккаунты не исследовались;
- активные запросы к внешним серверам не выполнялись;
- локальный пакет сейчас имеет режим каталога `0700`, но вложенные `storage`, `storage/backups`, `storage/backups/system` имеют `0755`; это снимок checkout, а не доказательство production-прав;
- checkout не имеет подтверждённого commit provenance в доступном Git-состоянии; вывод относится именно к содержимому пакета `0.3.42`.

## 2. Карта реализации

### 2.1. Криптография и runtime-конфигурация

| Компонент | Реализация |
|---|---|
| `Crypto::encrypt()` | `src/Core/Crypto.php:11-23`: `random_bytes(12)`, `openssl_encrypt(..., 'aes-256-gcm', ..., OPENSSL_RAW_DATA, $iv, $tag)`, формат `v1:` + Base64(`IV || tag || ciphertext`) |
| `Crypto::decrypt()` | `src/Core/Crypto.php:25-45`: строгий `v1:`, strict Base64, разделение IV 12 / tag 16, authenticated decrypt |
| Ключ `Crypto` | `src/Core/Crypto.php:47-60`: `APP_KEY`; Base64-декодирование и первые 32 байта либо SHA-256 произвольной непустой строки |
| Загрузка окружения | `src/Core/Env.php:9-37`, `config/app.php:10-49,85-98`: `.env` загружается в `$_ENV`, `$_SERVER` и, если доступно, process environment через `putenv()` |
| Runtime settings | `src/Core/SettingsService.php:82-140`: все известные значения читаются из `system_settings`, расшифровываются и помещаются в глобальный `Config` |
| Хранилище settings | `database/schema.sql:663-668`: `system_settings(setting_key, value_encrypted, is_secret, updated_at)` |
| Глобальные ошибки | `bootstrap.php:29-44,58-72`, `src/Core/Logger.php:24-34`: exception message, file, line и trace пишутся без централизованной редактуры секретов |

Важно: флаг `is_secret` влияет на экспорт безопасного settings-backup, но не на само шифрование. `SettingsService::saveMany()` шифрует все зарегистрированные settings, включая не-secret (`src/Core/SettingsService.php:111-135`).

### 2.2. Маршруты и UI

| Область | Маршрут/API | Контроллер/метод | UI/таблица |
|---|---|---|---|
| Password reset | `GET/POST /password/forgot`, `GET/POST /password/reset` (`public/index.php:111-114`) | `WebController::requestPasswordReset()`, `resetPassword()` (`src/Http/WebController.php:115-163`); `EmailAuthService::resetPassword()` | `email_accounts`, `email_verification_codes`, `login_tokens` |
| Telegram webhook | `POST /webhooks/telegram` (`public/index.php:142`) | `WebhookController::telegram()` (`src/Http/WebhookController.php:22-38`) | `system_settings`, `users`, ticket-related tables |
| Payment webhooks | `POST /webhooks/cryptopay`, `POST /webhooks/yookassa` (`public/index.php:143-144`) | `WebhookController::cryptoPay()`, `yooKassa()` | `orders`, `webhook_events` |
| Web cron | `GET /internal/cron/{secret}` (`public/index.php:145`) | `CronController::run()` (`src/Http/CronController.php:24-55`) | cron URL в `views/admin/settings.php:96-99` |
| 3X-UI credentials | `/admin/nodes...`, section `vpn` (`public/index.php:87`) | `AdminController::nodeForm()`, `saveNode()` (`src/Http/AdminController.php:454-559`) | `vpn_nodes`; `views/admin/nodes/form.php:25-35` |
| Telegram settings | `GET/POST /admin/bot-settings` (`public/index.php:233-235`) | `AdminController::botSettings()`, `saveBotSettings()` | `system_settings`; token показывается только как статус в `views/admin/bot-settings.php:28-42` |
| Payment settings | `GET/POST /admin/settings` (`public/index.php:248-249`) | `AdminController::settings()`, `saveSettings()` | `system_settings`; secret fields пустые/password в `views/admin/settings.php:53-63` |
| Backup | `/admin/backups...` (`public/index.php:238-247`) | `AdminController`, `BackupService` | `backup_records`, `system_settings`; `views/admin/backups.php:24-40` |
| Subscription tokens | `GET /s/{token}`, `GET /s/{token}/view` (`public/index.php:148-150`) | `SubscriptionController`, `ProvisioningService::createSubscription()` | `subscriptions.subscription_token` |

## 3. Оценка криптографических конструкций

### 3.1. AES-256-GCM

Подтверждено:

- `Crypto::encrypt()` генерирует новый 12-байтный IV на каждое шифрование (`src/Core/Crypto.php:16`) и сохраняет 16-байтный tag вместе с ciphertext (`:18-22`);
- `Crypto::decrypt()` извлекает IV и tag фиксированных размеров и отклоняет повреждённый ciphertext (`src/Core/Crypto.php:33-43`);
- `BackupService::encryptFile()` генерирует новый 16-байтный salt и 12-байтный IV (`src/Backup/BackupService.php:379-383`), сохраняет magic, salt, IV, tag и ciphertext (`:388`);
- `BackupService::decryptPayload()` использует те же параметры и возвращает общую ошибку при неверном пароле/tag (`src/Backup/BackupService.php:242-260`).

Путь повторного использования nonce/IV не найден. При корректной работе CSPRNG 96-битные случайные GCM IV приемлемы; практическая вероятность случайной коллизии растёт с числом шифрований, но код не использует счётчик и не ведёт контроль коллизий. Для обычного масштаба settings это hardening, а не подтверждённая уязвимость.

AAD не применяется ни для settings, ни для backup. GCM обеспечивает целостность ciphertext, но не привязывает его к `setting_key`, таблице/строке или типу секрета. Это создаёт потенциальную возможность перестановки корректных ciphertext между полями для субъекта, уже способного изменять БД. Подтверждённого пути получения такой записи без предварительного высокого доступа не найдено, поэтому это потенциальный риск, а не отдельная подтверждённая уязвимость.

### 3.2. Ключи и KDF

| Сценарий | Реализация | Оценка |
|---|---|---|
| APP_KEY для settings/3X-UI | Base64-ключ не короче 32 байт обрезается до 32; иначе произвольная строка хешируется SHA-256 (`src/Core/Crypto.php:47-60`) | CLI installer валидирует Base64 ≥32 (`bin/install.php:85-89`), web installer генерирует 32 байта (`src/Http/InstallerController.php:85`). Runtime сам по себе fail-open к слабой строке — потенциальный риск |
| Backup password | PBKDF2-HMAC-SHA256, случайный salt 16 байт, 200 000 итераций, 32-байтный key (`src/Backup/BackupService.php:20-23,255,379-383`) | Технически рабочая password KDF; стойкость зависит от выбранного пароля. Минимум только 12 символов |
| OTP/CAPTCHA MAC | HMAC-SHA256 от контекста с корневым `APP_KEY` (`src/Domain/EmailAuthService.php:403-405`; `src/Telegram/BotAccessGate.php:332-335`) | Контекст включён, но отдельные производные ключи для purpose отсутствуют; blast radius APP_KEY расширен |

### 3.3. `random_bytes`, `random_int`, `hash_equals` и длины токенов

| Значение | Генерация/длина | Хранение/проверка | Оценка |
|---|---|---|---|
| APP_KEY | 32 random bytes (`bin/install.php:21-25`; `InstallerController:85`) | `.env`; `Crypto` | Достаточно |
| Cron secret | 32 bytes, URL-safe (`bin/install.php:27-31`; `InstallerController:86`) | `.env`, затем URL path; `hash_equals` в `CronController:26-28` | Энтропия достаточна; раскрытие UI — CSPR-07 |
| Telegram webhook secret | `Id::token(32)` (`AdminController:2023-2028`) | encrypted `system_settings`; header + `hash_equals` (`WebhookController:24-27`) | Достаточно |
| Telegram login link | `Id::token(32)`, 256 bits (`UserService:161-180`) | SHA-256 hash, 10 минут, row lock, one-time | Достаточно |
| Telegram account link | `Id::token(24)`, 192 bits (`UserService:85-112`) | SHA-256 hash, 15 минут, row lock, one-time (`:116-158`) | Достаточно |
| Subscription token | `Id::token(16)`, 128 bits (`ProvisioningService:423-449`) | plaintext capability в `subscriptions`; может ротироваться (`SubscriptionAdminService:200-207`) | Достаточно по длине; требует строгой защиты БД/backup |
| 3X-UI `subId` | `bin2hex(random_bytes(8))`, 64 bits (`ProvisioningService:226-239`) | plaintext в `vpn_accesses` и на 3X-UI | Hardening: увеличить до 128 bits, если API 3X-UI допускает |
| CSRF | 24 bytes / 192 bits (`Web.php:28-42`) | session; `hash_equals` | Достаточно |
| CAPTCHA callback token | 6 bytes / 48 bits (`BotAccessGate.php:315-334`) | DB, user-bound HMAC, expiry/attempt limits | Достаточно для короткой user-bound challenge; не использовать как auth token |
| OTP | `random_int(100000,999999)`, около 20 bits (`EmailAuthService.php:42,262,375`) | HMAC, 15 минут, 5 попыток, row lock, one-time | Конструкция приемлема при rate limit; old input — CSPR-06 |
| Установочный пароль owner | `Id::token(18)`, 144 bits (`InstallerController:87`) | показывается однократно, затем password hash | Достаточно |

`hash_equals()` корректно используется для CSRF, cron, Telegram webhook, Crypto Pay HMAC, OTP/CAPTCHA и checksum payload (`src/Core/Web.php:37-45`; `src/Http/CronController.php:24-29`; `src/Http/WebhookController.php:22-28`; `src/Payment/CryptoPayGateway.php:49-58`; `src/Domain/EmailAuthService.php:72-85,192-205`; `bin/decrypt-backup.php:36-38`). SQL lookup по SHA-256 token hash не требует application-level `hash_equals`, поскольку сравнение выполняет БД по точному ключу.

## 4. Жизненный цикл секретов

Обозначения backup: **full** — зашифрованный полный backup; **settings** — безопасный settings-backup.

| Секрет | Где создаётся/вводится | Где хранится | Где расшифровывается/используется | Логи и exception | Где отображается | Backup | Old input |
|---|---|---|---|---|---|---|---|
| `APP_KEY` | CLI: `bin/install.php:21-25`; web: `InstallerController:85` | `.env`, config `app.key` (`config/app.php:17`) | `Crypto::key()` (`Crypto.php:47-60`); как root HMAC key в `EmailAuthService:403-405`, `BotAccessGate:332-335` | Значение прямо не логируется; ошибки расшифрования/общий trace логируются (`bootstrap.php:33-40,67-72`) | Не выводится UI | **full: да**, `recovery/.env` (`BackupService:289-293`); settings: нет | Нет формы |
| 3X-UI token | `/admin/nodes...`, `AdminController::saveNode()` (`:500-506`) | `vpn_nodes.api_token_encrypted` (`database/schema.sql:163-179`) | `ThreeXUiClient::request()` (`:741-750`) | Прямого логирования token не найдено; provider `msg/body` может попасть в exception (`ThreeXUiClient:896-905`) | Только пустое password-поле/status; сохранённое значение не выводится (`views/admin/nodes/form.php:28-35`) | full: да, encrypted row + APP_KEY; settings: credential columns исключены (`BackupService:24-40`) | `api_token` исключён фильтром |
| 3X-UI username/password | Тот же form, `AdminController:502-506` | `vpn_nodes.username_encrypted/password_encrypted` | `ThreeXUiClient::ensureLogin()` (`:775-790`) | Прямые values не включаются в generic login errors; внешний `msg/body` может попасть в exception | Поля пустые; сохранённые values не выводятся | full: да; settings: нет credential columns | `password` исключён; `username` **попадает** и один раз повторно выводится (`Web.php:117-132`; `views/admin/nodes/form.php:5,31-35`) — потенциальный риск |
| Telegram bot token | `.env` либо owner form (`AdminController:2019-2068`) | `.env` или encrypted `system_settings` (`SettingsService:40,111-135`) | Загружается в `Config`; URL Bot API в `TelegramApi:16-40` | URL/headers HTTP client не логирует; exception включает method/status/description, не token. Централизованной redaction нет | UI показывает только «сохранён», поле пустое (`bot-settings.php:28-42`) | full: да; settings: нет | `telegram_token` исключён |
| Telegram webhook secret | Автоматически `Id::token(32)`, если отсутствует (`AdminController:2023-2028`) | encrypted `system_settings` или `.env` | Передаётся `setWebhook` (`TelegramApi:222-229`); проверяется header через `hash_equals` (`WebhookController:24-27`) | Прямого логирования нет | Не показывается | full: да; settings: нет | имя содержит `secret`, исключено |
| Crypto Pay token | `.env` либо owner form (`AdminController:2242-2286`) | `.env` или encrypted `system_settings` (`SettingsService:58`) | API header и webhook HMAC (`CryptoPayGateway:17-57`) | Header не логируется; API error может сохранить внешний ответ без redaction | Только статус и пустое password-поле (`settings.php:53-55`) | full: да; settings: нет | имя содержит `token`, исключено |
| ЮKassa Shop ID / secret key | `.env` либо owner form (`AdminController:2264,2276-2286`) | Shop ID encrypted как обычный setting; secret key encrypted/secret (`SettingsService:59-60`) | Basic Auth (`YooKassaGateway:96-106`) | Basic Auth не логируется; provider description/body может попасть в exception и `orders.error_message` | Shop ID показывается; secret key — только status/пустое password-поле (`settings.php:56-63`) | full: да; settings: вся группа `yookassa.*` исключена (`BackupService:401-409`) | secret key исключён; Shop ID попадает |
| SMTP password | Owner form (`AdminController:2276-2286`) | encrypted `system_settings` (`SettingsService:71`) | `MailService` через runtime `Config` (`src/Core/MailService.php:21-62`) | Прямое логирование password не найдено; transport exception идёт в общий error path | Только status/пустое password-поле (`settings.php:85-94`) | full: да; settings: `mail.smtp_*` исключено | имя содержит `password`, исключено |
| Backup encryption password | Owner `/admin/backups/settings` (`AdminController:1803-1838`) | encrypted `system_settings` (`SettingsService:75`) | `BackupService::createFull()` и PBKDF2 (`:49-65,379-383`) | Не включается в собственные сообщения; exception может попасть в `backups.last_error`/log (`BackupService:192-198`) | Только пустое password-поле/status (`backups.php:31-38`) | full: **да, косвенно** — DB row encrypted + APP_KEY в `.env`, но только внутри уже зашифрованного payload; settings: нет | имя поля `encryption_password`, исключено |
| OTP plaintext | `random_int`, доставляется email/Telegram (`EmailAuthService:42-58,366-395`) | Plaintext обычно не сохраняется в БД; хранится HMAC `code_hash`, payload, attempts, expiry в `email_verification_codes` | HMAC + `hash_equals`, row lock, 5 попыток, delete on success | Код прямо не включается в exception/log | В письме/Telegram и вводится в form | full: active `code_hash` и payload да; plaintext нет, кроме возможной session `_old_input` | **Да после ошибки**, CSPR-06 |
| Login/link token | `Id::token(32/24)` (`UserService:85-112,161-180`) | Только SHA-256 hash в `telegram_link_tokens`/`login_tokens` (`database/schema.sql:540-559`) | Hash lookup, expiry, row lock, one-time | Прямого логирования не найдено; plaintext находится в URL | Login/link URL показывается или отправляется пользователю | full: только hash rows; settings: нет | Route token не POST old input |
| Subscription token | `Id::token(16)` (`ProvisioningService:423-449`) | Plaintext `subscriptions.subscription_token`, поскольку это lookup capability | Public `/s/{token}` routes | Прямого логирования в проверенном коде не найдено; может присутствовать в web access logs — production-конфигурация неизвестна | Пользовательские subscription URL/UI | full: да; settings: нет | Нет соответствующей формы |
| Cron secret | CLI/web installer, 32 bytes | `.env`, `Config::system.cron_secret` | URL path + `hash_equals` (`CronController:24-29`) | Application logger не пишет URL; web-server access logs могут писать path — неизвестно | **Полный URL показывается system-admin**, CSPR-07 | full: да; settings: нет | Нет POST формы |

## 5. Подтверждённые проблемы

### CSPR-01 — CLI-установщик не устанавливает безопасные права на `.env`

- **Severity:** Medium
- **CWE:** CWE-732 — Incorrect Permission Assignment for Critical Resource
- **OWASP:** A05:2021 — Security Misconfiguration
- **Затронутые файлы:** `bin/install.php:9-30,144-152`; `.env.example:13-40`; для сравнения безопасный web path — `src/Http/InstallerController.php:106-111`
- **Условия эксплуатации:** установка выполняется через `bin/install.php`; `.env` был создан копированием `.env.example` с permissive mode либо umask позволяет чтение группе/прочим; другой локальный пользователь/процесс может проходить к каталогу проекта. Текущий checkout root `0700` локально снижает риск, но код не обеспечивает это свойство при deployment.
- **Последствия:** чтение `APP_KEY`, DB credentials, Telegram token, payment credentials, cron secret и других интеграционных секретов; с DB dump + `APP_KEY` расшифровываются `system_settings` и 3X-UI credentials.
- **Доказательство из кода:** CLI требует заранее скопированный `.env` (`bin/install.php:9-14`), несколько раз перезаписывает его через `file_put_contents()` (`:21-30,150-152`), но ни разу не вызывает `chmod()` и не проверяет owner/mode. Web installer после rename вызывает `chmod(..., 0640)` (`InstallerController.php:106-111`). `.env.example` в пакете имеет mode `0644` и содержит placeholders всех перечисленных секретов (`.env.example:13-40`).
- **Безопасная проверка:** на disposable copy с полностью fake значениями выполнить `umask 022; cp .env.example .env`, затем локальный CLI installer и `stat -f '%OLp %N' .env`. Не использовать production secrets. Ожидаемое небезопасное состояние до fix — `0644` сохраняется.
- **Исправление:** до первого чтения/перезаписи убедиться, что файл regular, не symlink, принадлежит ожидаемому пользователю; создать/открыть с mode `0600` (либо `0640` при строго контролируемой web-group), после каждой atomic replacement вызвать `chmod`; fail closed при group/other-readable mode. Документировать aaPanel owner/group.
- **Regression test:** интеграционный CLI test в temp directory с umask `0022`: после генерации APP_KEY, CRON_SECRET и `APP_INSTALLED=true` mode `.env` должен быть `0600`/утверждённый `0640`; symlink и `0644` должны исправляться либо отклоняться; содержимое secret не должно попадать в stdout/stderr.

### CSPR-02 — Полный backup создаёт plaintext-копии БД и `.env` в постоянном backup-каталоге

- **Severity:** Medium
- **CWE:** CWE-459 — Incomplete Cleanup; CWE-312 — Cleartext Storage of Sensitive Information
- **OWASP:** A02:2021 — Cryptographic Failures
- **Затронутые файлы:** `src/Backup/BackupService.php:49-95,264-317,319-367,369-391,464-491`; `bin/install.php:144-147`; `src/Http/InstallerController.php:70-75`
- **Условия эксплуатации:** full backup запущен, а процесс завершается аварийно до `finally`/cleanup (SIGKILL, OOM kill, power loss, crash процесса/host); злоумышленник позже получает локальный/file-manager/backup-agent доступ к `storage/backups/system`. На MySQL путь содержит JSONL всех таблиц; на SQLite — snapshot DB; inner ZIP также содержит `.env`.
- **Последствия:** на диске может остаться незашифрованная БД, `recovery/.env`, provider payload, персональные данные, support messages, `APP_KEY` и encrypted credentials, которые с APP_KEY становятся plaintext. Это обходит защиту внешнего AES-GCM payload.
- **Доказательство из кода:** `createFull()` размещает `.inner.zip`, `.payload`, `.sqlite` в `storage/backups/system` (`BackupService.php:55-65`) и удаляет их только в PHP `finally` (`:90-94`). `createInnerArchive()` сначала делает SQLite `VACUUM INTO` (`:282-285`), добавляет `.env` (`:289-293`) и лишь затем возвращает архив для шифрования. MySQL export создаёт `.export-*` и plaintext `<table>.jsonl` (`:330-356`). `ensureDirectory()` задаёт `0770` только при создании и не исправляет существующий mode (`:477-481`); packaged каталоги в текущем checkout имеют `0755`.
- **Безопасная проверка:** только в disposable local instance с fake DB/`.env`; внедрить fault hook после `createInnerArchive()` и до `encryptFile()` либо аварийно завершить отдельный test worker, затем проверить наличие `.*.inner.zip`, `.*.sqlite`, `.export-*`. Внешние серверы не нужны.
- **Исправление:** создавать приватный per-run temp directory mode `0700` вне каталога долговременных backup; каждый файл создавать `0600` с exclusive create; по возможности stream DB/export прямо в encryption pipeline без полного plaintext inner ZIP; на startup/перед backup безопасно удалять только валидированные stale temp artifacts; дополнительно проверять owner/mode существующих каталогов; использовать crash-safe state marker.
- **Regression test:** fault-injection tests для SQLite и fake MySQL exporter на каждой границе: после snapshot, после `.env`, после JSONL и до/после encryption. После контролируемого исключения и после следующего startup не должно оставаться plaintext artifacts; все temp paths должны иметь `0700/0600`; готовый outer ZIP должен содержать только `manifest.json`, `README.txt`, `payload.enc`.

### CSPR-03 — CLI-расшифровщик сохраняет полный plaintext-backup без безопасного создания файла

- **Severity:** Medium
- **CWE:** CWE-732 — Incorrect Permission Assignment for Critical Resource; CWE-377 — Insecure Temporary File
- **OWASP:** A02:2021 — Cryptographic Failures
- **Затронутые файлы:** `bin/decrypt-backup.php:14-45`; содержимое full backup определяется `src/Backup/BackupService.php:264-306`
- **Условия эксплуатации:** оператор расшифровывает full backup в каталог, доступный другим локальным пользователям/processes, при обычном umask `0022`, либо указывает существующий permissive/symlink path.
- **Последствия:** расшифрованный inner ZIP с БД, `.env`, PII, payment/support data и credentials может получить mode `0644`, перезаписать чужой путь или быть прочитан локально.
- **Доказательство из кода:** output path полностью берётся из `$argv[2]` (`decrypt-backup.php:14-17`); после проверки GCM результат записывается одной операцией `file_put_contents($outputPath, $plain, LOCK_EX)` (`:41-44`). Нет exclusive create, symlink/regular-file проверки, `chmod(0600)` и проверки владельца. Full inner ZIP включает БД и `recovery/.env` (`BackupService.php:282-293`).
- **Безопасная проверка:** с synthetic backup и fake data выполнить в temp directory при umask `0022`, затем проверить `stat`; отдельно создать symlink внутри temp directory и убедиться, что текущий код его не отклоняет. Не использовать production backup.
- **Исправление:** открыть новый файл через `fopen(..., 'xb')` после `lstat` parent/path, установить `0600`, писать циклом с проверкой длины, `fflush`, закрыть; по умолчанию отказывать в overwrite и symlink; при ошибке удалять только созданный этим процессом файл; предупреждать, что результат plaintext.
- **Regression test:** новый output получает строго `0600`; существующий файл и symlink отклоняются; partial write удаляется; содержимое совпадает с expected fake inner ZIP; stdout не содержит plaintext.

### CSPR-04 — Пароль backup вводится с включённым terminal echo

- **Severity:** Low
- **CWE:** CWE-522 — Insufficiently Protected Credentials
- **OWASP:** A02:2021 — Cryptographic Failures
- **Затронутые файлы:** `bin/decrypt-backup.php:20-23`; безопасный контрпример — `bin/install.php:120-130`
- **Условия эксплуатации:** оператор запускает расшифровщик в интерактивном TTY, запись терминала/демонстрация экрана/shoulder surfing доступны третьей стороне.
- **Последствия:** раскрытие backup password позволяет расшифровать все архивы, защищённые тем же паролем.
- **Доказательство из кода:** password читается обычным `fgets(STDIN)` после prompt (`decrypt-backup.php:20-23`) без отключения echo. В том же проекте installer уже отключает/возвращает echo через `stty -echo` / `stty echo` (`bin/install.php:120-130`), то есть защитный паттерн известен, но не применён.
- **Безопасная проверка:** запустить CLI в локальном pseudo-TTY с fake password и визуально/программно проверить, отражаются ли символы. Не использовать реальный password.
- **Исправление:** общий helper для скрытого ввода, обязательное восстановление echo в `finally`/signal handling; разрешить безопасный stdin pipe/file descriptor для automation без аргумента командной строки и environment variable; очистить переменную после derivation насколько позволяет PHP.
- **Regression test:** pseudo-TTY test подтверждает отсутствие введённых символов в transcript и восстановление echo после успеха/exception/interrupt.

### CSPR-05 — Password reset не отзывает активные сессии и неиспользованные login tokens

- **Severity:** Medium
- **CWE:** CWE-613 — Insufficient Session Expiration
- **OWASP:** A07:2021 — Identification and Authentication Failures
- **Затронутые файлы:** `src/Domain/EmailAuthService.php:179-221`; `src/Core/Auth.php:11-38,87-96`; `src/Domain/UserService.php:161-183`; `src/Http/CronController.php:36-47`; `database/schema.sql:540-559`; routes `public/index.php:111-120`
- **Условия эксплуатации:** атакующий уже имеет действующую PHP session пользователя либо ранее выпущенную, ещё неиспользованную Telegram login link; законный владелец успешно сбрасывает пароль через OTP.
- **Последствия:** смена пароля не прекращает доступ атакующего; существующая session продолжает определяться только по `$_SESSION['user_id']`, а ранее выпущенная login link остаётся пригодной до истечения/использования.
- **Доказательство из кода:** `EmailAuthService::resetPassword()` обновляет только `email_accounts.password_hash` и удаляет использованный OTP (`:213-216`). Запросов на удаление `login_tokens`, изменение session epoch/version или отзыв server-side sessions нет. `Auth::user()` доверяет только `$_SESSION['user_id']` (`Auth.php:11-20`). `login_tokens` хранятся отдельно и cron удаляет только истёкшие старше дополнительного дня (`CronController.php:46`), а не токены пользователя после reset.
- **Безопасная проверка:** локально с fake user: клиент A входит и сохраняет session; выпустить Telegram login token; клиент B выполняет reset; проверить, что A всё ещё открывает `/cabinet`, а старый token до expiry открывает `/auth/tg/{token}`. Внешний Telegram можно заменить fake service/direct fixture.
- **Исправление:** добавить `users.auth_epoch`/`password_changed_at` и фиксировать epoch в session при login; при каждом auth request сравнивать; в той же transaction reset удалить все неиспользованные `login_tokens`/link tokens, инвалидировать server-side sessions или повысить epoch; после reset создать только новую чистую session при явном login. Решить, сохранять ли текущую подтверждённую session при profile password change, отдельно и явно.
- **Regression test:** две независимые session clients + один outstanding login token: после reset обе старые session/token отклоняются; новый пароль работает, старый нет; OTP остаётся one-time; race test не оставляет token usable после commit.

### CSPR-06 — OTP сохраняется в session `_old_input` после неуспешной проверки

- **Severity:** Low
- **CWE:** CWE-312 — Cleartext Storage of Sensitive Information
- **OWASP:** A02:2021 — Cryptographic Failures
- **Затронутые файлы:** `src/Core/Web.php:47-53,70-74,117-132`; `src/Core/View.php:11-24`; `src/Http/WebController.php:144-163` и аналогичные register/email-change handlers; routes `public/index.php:111-124`
- **Условия эксплуатации:** пользователь отправляет OTP form, обработка завершается ошибкой, и до следующего успешного render атакующий/диагностический процесс получает доступ к server-side session storage либо session dump.
- **Последствия:** 6-значный одноразовый код хранится plaintext в session хотя бы между POST redirect и следующим render. Для ещё действующего кода это уменьшает пользу хранения только HMAC в БД.
- **Доказательство из кода:** любое `Web::flash('error', ...)` после POST сохраняет отфильтрованный `$_POST` в `$_SESSION['_old_input']` (`Web.php:47-53`). Фильтр исключает `_`, `password`, `token`, `secret`, `api_key`, но не `code`/`otp` (`:117-132`). `WebController::resetPassword()` на exception вызывает error flash (`:153-163`). Old input очищается только при следующем `View::render()` после чтения template (`View.php:18-24`), поэтому секрет действительно существует в session между запросами. Он не отправляется в cookie, если используется обычная server-side PHP session, но фактический session backend не проверен.
- **Безопасная проверка:** локальный fake user, неверный/просроченный OTP POST; сразу после handler/redirect и до GET проверить session backend на `_old_input['code']`. Использовать только synthetic OTP.
- **Исправление:** denylist дополнить `code`, `otp`, `pin`, `passcode`, `verification`; лучше перейти к allowlist old input на уровне каждой формы. В sensitive handlers вызывать `Web::clearOldInput()` до error flash либо передавать только явно безопасные поля (например, email/channel).
- **Regression test:** table-driven test для ключей `code`, `otp`, nested `verification_code`, `password`, `token`, `secret`: ни один не появляется в `_old_input`; безопасные поля сохраняются; после redirect form не переотображает OTP.

### CSPR-07 — Cron bearer secret показывается non-owner administrator

- **Severity:** Medium
- **CWE:** CWE-200 — Exposure of Sensitive Information to an Unauthorized Actor
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:** `src/Http/AdminController.php:1986-2000`; `views/admin/settings.php:96-99`; `src/Core/Auth.php:61-77`; `public/index.php:81-103,145,248-252`; `src/Http/CronController.php:24-55`
- **Условия эксплуатации:** admin с section `system` либо admin без строк в `admin_permissions` (такой admin получает все sections кроме `staff`) открывает `/admin/settings`. Роль `owner` не требуется.
- **Последствия:** admin получает полный URL с bearer secret и может напрямую запускать unauthenticated web cron: обработку jobs/reminders, expiry/cleanup, sync 3X-UI, traffic reset и создание/отправку scheduled backup. Secret также может копироваться в browser history/clipboard/screenshot.
- **Доказательство из кода:** `AdminController::settings()` требует только `Auth::requireAdmin()`, формирует `cronUrl` с `Config::get('system.cron_secret')` и передаёт view (`AdminController.php:1986-2000`). View без `isOwner`-условия показывает полный readonly URL (`settings.php:96-99`). `Auth::canAdmin()` выдаёт admin без explicit permissions все sections, кроме staff (`Auth.php:70-74`). Публичный route использует secret как единственный фактор (`public/index.php:145`; `CronController.php:24-29`) и запускает privileged jobs (`CronController.php:36-48`).
- **Безопасная проверка:** только локально создать non-owner admin с system permission или без permission rows, выполнить authenticated GET `/admin/settings`, подтвердить наличие fake cron secret; затем вызвать local `/internal/cron/{fake-secret}` с fake services/DB. Не запускать против production.
- **Исправление:** не показывать secret non-owner; предпочтительно убрать web cron и использовать только `bin/cron.php` из OS cron. Если endpoint необходим — POST, отдельная owner-only rotation, secret в header, rate limit, network allowlist/mTLS, запрет логирования path/header. После fix немедленно ротировать ранее отображавшийся secret.
- **Regression test:** owner видит/может ротировать credential; non-owner с system/content/default permissions не получает secret ни в HTML, ни JSON, ни DOM attributes; endpoint без valid header/allowed source отклоняется и не запускает ни один job.

### PRIV-01 — Исходный HWID хранится и показывается, хотя для контроля уже используется hash

- **Severity:** Low
- **CWE:** CWE-312 — Cleartext Storage of Sensitive Information
- **OWASP:** A02:2021 — Cryptographic Failures
- **Затронутые файлы:** `src/Vpn/SubscriptionService.php:453-504`; `database/schema.sql:420-432`; `views/admin/user.php:125-140`; `config/app.php:51-53`
- **Условия эксплуатации:** клиент передаёт один из configured device ID headers; атакующий получает read access к DB/full backup либо admin с доступом к user devices открывает профиль.
- **Последствия:** постоянный device identifier и потенциально произвольное содержимое client header раскрываются и могут использоваться для корреляции устройства. Риск увеличивается, если приложение передаёт аппаратный serial/advertising identifier либо пользовательский идентификатор.
- **Доказательство из кода:** `registerDevice()` собирает исходный header в строку `header:candidate` (`SubscriptionService.php:461-467`), отдельно вычисляет SHA-256 fingerprint с subscription token (`:475-476`), но сохраняет и hash, и исходный identifier в `device_registrations.label` (`:499-502`). Admin UI выводит `label`, User-Agent и IP полностью (`views/admin/user.php:140`). Для uniqueness/enforcement запросы используют `fingerprint_hash` (`SubscriptionService.php:478-493`), поэтому raw label не нужен для этого контроля.
- **Безопасная проверка:** local fake subscription request с header `X-HWID: synthetic-device-123`; проверить `device_registrations.label` и local admin HTML. Не использовать реальный HWID.
- **Исправление:** хранить только keyed fingerprint (отдельный privacy key/HMAC, не subscription token) и безопасную локальную метку типа «Устройство A1B2C3»; raw identifier не сохранять. Миграцией обнулить/псевдонимизировать существующие labels, если нет документированной необходимости; ограничить admin display и audit access.
- **Regression test:** synthetic raw HWID отсутствует во всех DB text columns, logs, HTML и full backups, созданных после migration; uniqueness/device limit продолжает работать по fingerprint; разные subscriptions не получают коррелируемый глобальный fingerprint.

## 6. Потенциальные риски — не подтверждённые уязвимости

### PR-01 — Runtime принимает слабый/неверно отформатированный APP_KEY

`Crypto::key()` хеширует SHA-256 любую непустую строку, если корректный Base64 ≥32 не получен (`src/Core/Crypto.php:47-60`). CLI installer валидирует формат (`bin/install.php:85-89`), web installer генерирует корректный ключ, но другой deployment path, ручное изменение `.env` или старый instance может запуститься со слабой passphrase. Реальная слабость production `APP_KEY` не проверялась, поэтому статус — потенциальный риск. Рекомендуется runtime fail closed: только `base64:` и ровно 32 байта (либо versioned supported sizes).

### PR-02 — Нет key version/keyring и процедуры APP_KEY rotation

Формат ciphertext имеет `v1:`, но не содержит key ID (`Crypto.php:22,30-40`). Один `APP_KEY` нужен для всех `system_settings` и `vpn_nodes`; при простой замене ключа старые значения перестают расшифровываться. Механизма dual-read/new-write, re-encryption transaction, проверки полноты или emergency rotation в коде не найдено. Это operational risk и увеличенный recovery time, но не самостоятельный exploit.

### PR-03 — Один root secret используется для encryption и нескольких HMAC purposes

`APP_KEY` является корнем шифрования settings/3X-UI и MAC для OTP/CAPTCHA. При компрометации `.env` + DB раскрываются Telegram/payment/SMTP/backup/3X-UI credentials; активные 6-digit OTP можно перебрать offline по `code_hash`; CAPTCHA MAC также вычисляется. Рекомендуется HKDF с независимыми purpose/context keys и version/key ID.

### PR-04 — Нет AAD/context binding ciphertext

`Crypto` шифрует только plaintext, без AAD `table|row|field`. Субъект с DB write может переставлять корректные ciphertext между совместимыми полями под одним ключом. Без отдельного пути DB write практическая эксплуатация не подтверждена. В следующем формате привязать ciphertext к `setting_key`/`node_id:field` и проверять AAD при decrypt.

### PR-05 — Дешифруются все settings, даже если экрану нужен один ключ

`SettingsService::all()` расшифровывает каждую известную строку (`src/Core/SettingsService.php:97-109`), а `loadIntoConfig()` помещает всё в process-wide `Config` (`:82-94`). Admin settings/bot/backup screens также вызывают `all()`. Это увеличивает время жизни plaintext и blast radius template/exception bug. Рекомендуются `getSecret(key)`, redacted DTO для UI и минимальный scope plaintext.

### PR-06 — Централизованной redaction для exception/log нет

`Logger` сериализует context без фильтра (`src/Core/Logger.php:24-34`), глобальный handler пишет message и full trace (`bootstrap.php:33-40`), 3X-UI/платёжные адаптеры иногда включают provider `msg`, `description` или body (`ThreeXUiClient.php:896-905`; `CryptoPayGateway.php:43-70`; `YooKassaGateway.php:80-114`). Прямого включения request Authorization/password/token в эти сообщения не найдено, поэтому это риск отражения внешним сервисом или будущим кодом, а не подтверждённая утечка. Нужен центральный recursive redactor и лимиты/allowlist provider errors.

### PR-07 — 3X-UI username попадает в old input

`Web::filterOldInput()` не считает `username` секретом, а node form повторно выводит его через `Web::old()` (`views/admin/nodes/form.php:5,31-35`). Это подтверждённый поток данных, но username сам по себе обычно не является аутентификатором и доступен тому же admin, поэтому он классифицирован как потенциальный риск. Для credential forms лучше allowlist, исключающий и username.

### PR-08 — Backup KDF и повторное использование пароля

PBKDF2-HMAC-SHA256 200 000 с 16-byte salt технически реализован корректно, но UI проверяет только длину ≥12 (`AdminController.php:1813-1829`). Слабая 12-символьная фраза остаётся перебираемой offline; один пароль может защищать много архивов. В `v2` рекомендуется Argon2id/scrypt с параметрами по benchmark deployment, password strength check и per-archive salt; старые архивы требуют старого пароля.

### PR-09 — 64-битный 3X-UI `subId`

`ProvisioningService` создаёт `subId` из 8 random bytes (`:226-239`). Прямого brute-force endpoint и rate-limit поведения конкретной версии 3X-UI в этом этапе не проверялось. Если `subId` является самостоятельным bearer capability, при поддержке 3X-UI увеличить до 16 bytes и проверить совместимость.

### PR-10 — Неограниченное хранение provider payload и webhook payload

Полный provider response сохраняется в `orders.provider_payload` (`PaymentService.php:76-93,388-402`), webhook body — в `webhook_events.payload` (`:418-434`; schema `database/schema.sql:576-584`). Автоматической очистки processed events/order payload не найдено. Конкретный состав PII зависит от внешних provider responses и не подтверждён локально; риск — избыточное/бессрочное хранение email, payment metadata и служебных полей. Нужны allowlist полей и retention schedule.

## 7. Hardening-рекомендации

Эти пункты не считаются подтверждёнными уязвимостями без дополнительных условий:

1. Ввести `SecretsManager`/versioned envelope format: отдельные HKDF purpose keys, key ID, AAD, dual-read/new-write rotation и контроль полноты re-encryption.
2. Запретить permissive filesystem state: startup self-check `.env`, DB, logs, backups, imports, session path; regular file, owner, mode, отсутствие symlink; fail closed для secrets.
3. Не экспортировать `.env` как обычный файл внутри plaintext inner ZIP. Сформировать минимальный recovery manifest и шифровать поток до записи на диск.
4. Удалить web cron либо перенести credential из URL path в header и закрытый network channel. URL secrets часто попадают в reverse-proxy/access logs, browser history и monitoring; текущие production logs неизвестны.
5. Добавить central redaction для ключей/значений: `authorization`, `cookie`, `set-cookie`, `token`, `secret`, `password`, `api_key`, `code`, `otp`, `APP_KEY`, bearer/basic patterns и Telegram `/bot<token>/` URL.
6. Для secret forms использовать allowlist old input, а не расширяемый denylist.
7. После смены любого provider credential: проверить новый credential, атомарно переключить, отозвать старый у provider, записать только факт rotation и actor, не значение. Telegram webhook secret и cron secret должны иметь явную owner-only rotation.
8. Subscription bearer tokens и 3X-UI subIds не включать в access/application logs; маскировать в UI и support messages; добавить rotation при incident/user request.
9. Ограничить срок жизни decrypted values в process и не передавать plaintext secrets в view data даже если template сейчас их не выводит.
10. Для backup password предоставить recovery/rotation runbook: старые архивы не становятся расшифровываемыми новым паролем автоматически.

## 8. Privacy review

### 8.1. Матрица персональных данных

| Категория | Создание/сбор | Хранение | Отображение/передача | Backup | Retention/удаление | Оценка |
|---|---|---|---|---|---|---|
| Telegram ID | Telegram update/link; `users.telegram_id` (`database/schema.sql:63-80`) | Plaintext, unique; также может быть в ticket context и delivery metadata | Admin user/order UI; support `clientCard()` отправляет ID/username и admin profile link в Telegram forum (`TicketService.php:429-442`) | full: да; settings: нет | Удаляется при admin delete user; общего self-service/retention policy не найдено | Ожидаемый идентификатор сервиса, но требует documented purpose/access/retention |
| Email | Registration/profile, `users.email`, `email_accounts.email` | Plaintext; verification tables; payment receipt | User/admin UI; передаётся ЮKassa для receipt (`YooKassaGateway.php:40-65`) и mail transport | full: да; settings: нет | Account/user deletion есть в admin service; срок хранения после inactive account не найден | Минимизировать дублирование и определить retention/legal basis |
| IP | `Web::ip()`; device download; 3X-UI connection sync; admin audit | `device_registrations.ip_address`, `vpn_connection_ips.ip_address`, `audit_log.ip_address` (`schema.sql:420-465,586-599`) | User connection summary маскирует по default (`ConnectionActivityService.php:106-135,315-325`); admin видит полный IP (`views/admin/user.php:125-140`) | full: да; settings: нет | Inactive connection IP удаляется через 30 дней (`ConnectionActivityService.php:89-99`); device/audit IP TTL не найден | Частично реализован retention; нужны purpose-based TTL для остальных IP |
| Device ID/HWID | Configured request headers (`config/app.php:51-53`; `SubscriptionService.php:453-476`) | И raw `label`, и `fingerprint_hash`, UA, IP (`schema.sql:420-432`) | Admin UI показывает raw ID, UA, IP (`views/admin/user.php:140`) | full: да; settings: нет | Сброс/удаление subscription очищает; age-based TTL нет | Подтверждённая проблема PRIV-01 |
| Payment history | Создание order и provider webhooks | Amount/currency/status/external ID/payment URL/full provider payload/error (`schema.sql:256-279`); full webhook payload (`:576-584`) | User видит последние orders; admin до 500 и профиль; UI показывает summary, не весь payload (`views/admin/user.php:122-123`) | full: да; settings: нет | Автоматической очистки provider/webhook payload не найдено | PR-10: состав/необходимость полей требует provider-specific review |
| Support messages | Web/Telegram ticket input | Plaintext `ticket_messages.body`, Telegram/forum message IDs (`schema.sql:467-500`) | User/admin UI; сообщения зеркалируются/forward/copy в Telegram forum (`TicketService.php:24-77,80-198,389-397`) | full: да; settings: нет | `close()` только закрывает и добавляет message (`TicketService.php:200-208`); local tickets удаляются при admin user deletion, но удаления Telegram copies кодом не найдено | Потенциальный privacy/lifecycle risk; нужен срок и disclosure внешней копии |

### 8.2. Положительные privacy-контроли

- settings-backup заявляет и технически формирует ограниченный набор: secret settings пропускаются, целые `cryptopay.*`, `yookassa.*`, `mail.smtp_*` и Telegram support metadata исключаются (`BackupService.php:393-415`); `SAFE_TABLES` не включает users/orders/tickets и выбирает `vpn_nodes` без credential columns (`:24-40`).
- full backup защищается отдельным password-derived AES-GCM key до отправки в Telegram (`BackupService.php:49-95,369-391`).
- user-facing connection IP маскируется, в то время как admin получает полный operational view (`ConnectionActivityService.php:106-135,315-325`).
- inactive connection IP records удаляются через 30 дней во время глобального sync (`ConnectionActivityService.php:89-99`).
- Telegram/password/link tokens в БД хранятся как hash и ограничены expiry/one-time semantics (`UserService.php:85-183`; `database/schema.sql:540-559`).
- secret fields в admin UI не заполняются сохранённым plaintext: отображается только status и пустой password input (`bot-settings.php:28-42`; `settings.php:53-63,85-94`; `backups.php:31-38`; `nodes/form.php:28-35`).

### 8.3. Privacy gaps, не названные уязвимостью без policy/legal context

- Не найдены документированные в коде сроки хранения `users`, `email_accounts`, `orders`, processed `webhook_events`, `audit_log`, closed tickets/messages и device registrations.
- Закрытие ticket не удаляет local message body и внешнюю Telegram forum copy; удаление пользователя удаляет local ticket rows, но Telegram delete API lifecycle не найден.
- Полные provider responses сохраняются вместо allowlist минимально необходимых payment fields.
- `Env::load()` копирует secrets в `$_ENV`, `$_SERVER` и, если доступно, process environment (`src/Core/Env.php:15-35`). Возможность чтения `/proc`/process environment на production зависит от OS/FPM isolation и не проверена.
- Правовое основание, consent/notice, DPA с Telegram/payment providers, data-subject export/deletion workflow и backup erasure policy отсутствуют в доступной технической информации этого этапа.

## 9. Secret rotation и blast radius

| Secret | Rotation в коде | Blast radius при компрометации |
|---|---|---|
| APP_KEY | Не найдено; простая замена ломает decrypt | Все encrypted settings, Telegram/payment/SMTP/backup credentials, 3X-UI credentials; offline проверка активных OTP/CAPTCHA при наличии DB |
| 3X-UI token/password | Можно заменить через node form, старое значение сохраняется при пустом input | Управление соответствующим VPN node/clients; возможный доступ к node statistics/config |
| Telegram token | Можно заменить owner form; отдельного revoke/atomic verify workflow нет | Полный контроль bot API в пределах прав бота, сообщения/support/forum, webhook configuration |
| Telegram webhook secret | Генерируется только если отсутствует; явной rotate action нет | Подделка webhook requests при наличии route; дальнейший эффект ограничен bot handler controls |
| Crypto Pay token | Можно заменить owner form; provider revoke workflow не реализован | Создание/чтение invoices в пределах API token; webhook secret производен от того же token |
| ЮKassa secret key | Можно заменить owner form | Basic Auth API access в пределах shop credentials |
| Backup password | Можно заменить owner form; применяется только к новым backups | Расшифрование всех архивов, созданных с тем же паролем; Telegram/local copies остаются |
| Login/link token | Short-lived, hash-only, one-time | Одна user session/link operation; CSPR-05 сохраняет ранее выпущенные login tokens после reset |
| Subscription token | Есть rotation (`SubscriptionAdminService.php:200-207`) | Чтение subscription/keys и device operations соответствующей subscription |
| Cron secret | Генерируется installer; явной owner-only rotate action нет | Запуск всего cron pipeline; CSPR-07 расширяет круг лиц, видящих credential |

Полный backup намеренно является recovery envelope: после успешного расшифрования внутри есть DB и `.env`, поэтому его компрометация равна компрометации почти всего приложения на момент backup. Settings-backup имеет существенно меньший blast radius.

## 10. Отсутствие информации

Нельзя подтвердить по доступному локальному коду:

1. Реальные owner/group/mode production `.env`, DB, backup, logs, session files и aaPanel site roots.
2. Энтропию и формат фактического production `APP_KEY`, cron secret, provider credentials и backup password — реальные secrets намеренно не читались.
3. Наличие disk encryption, encrypted snapshots, offsite backup, Telegram retention/export/delete controls и доступа сотрудников к backup chat.
4. PHP/FPM `session.save_handler`, `session.save_path`, `zend.exception_ignore_args`, log shipping/APM и reverse-proxy access-log redaction.
5. Содержимое provider payload конкретных версий Crypto Pay/ЮKassa и отражают ли они credential/PII в error body.
6. Реальную версию/конфигурацию 3X-UI, допустимую длину `subId`, token scopes и server-side audit/redaction.
7. Формальную privacy/retention policy, правовое основание обработки, сроки бухгалтерского хранения и процедуру удаления/экспорта данных субъекта.
8. Incident response/runbook для APP_KEY, Telegram/payment/3X-UI credentials и уже созданных backup.

## 11. Приоритет исправления

1. **Немедленно:** CSPR-01, CSPR-02, CSPR-03 — закрыть файловые права и plaintext backup lifecycle; проверить production на stale `.*.inner.zip`, `.*.sqlite`, `.export-*` без вывода содержимого.
2. **Немедленно:** CSPR-07 — скрыть/ротировать cron secret, предпочтительно убрать web cron.
3. **Следующий security release:** CSPR-05 — session epoch и отзыв outstanding login/link tokens при reset.
4. **Следующий security release:** CSPR-04, CSPR-06 — безопасный ввод password и sensitive old-input allowlist.
5. **Privacy release/migration:** PRIV-01, TTL/provider payload minimization, documented retention для IP/payment/support.
6. **Плановая архитектура:** versioned keyring, HKDF purpose separation, AAD, rotation tooling и redaction.

## 12. Передать следующему этапу

Кратко, без параллельного полного аудита:

- **Авторизация/RBAC:** `Auth::canAdmin()` разрешает admin без строк permissions все sections, кроме staff (`src/Core/Auth.php:70-74`). В этом отчёте разобрано только следствие для cron secret; общую модель least privilege проверить отдельно.
- **Transport security:** node form позволяет отключить TLS verification (`AdminController::saveNode()`, `vpn_nodes.verify_tls`). Нужен отдельный review допустимости insecure 3X-UI transport и предупреждений UI.
- **Logging/operations:** отдельно проверить nginx/aaPanel/FPM/access/APM logs на URL secrets, subscription tokens, Telegram bot URL и PII; локальный application code не доказывает настройки внешнего logging stack.
- **Legal/privacy:** определить законные сроки хранения payment/audit/support records и процедуру удаления Telegram forum copies/backups; технический код не заменяет policy/legal assessment.

## 13. Итог проверки

Подтверждений nonce/IV reuse, прямого plaintext-хранения Telegram/payment/3X-UI secret в БД, вывода сохранённых secret values в admin forms, небезопасного сравнения webhook/OTP secret или хранения plaintext login tokens в БД не найдено. Однако защита секретов существенно ослабляется на границах: CLI filesystem permissions, plaintext backup intermediates/decrypted output, отсутствие полного credential/session revocation, попадание OTP в old input и избыточное отображение cron/HWID данных.

Production-код не изменялся. Создан только этот audit-отчёт.
