# Infrastructure / deployment security review

## 1. Паспорт проверки

- Проект: VPN Cabinet / DNS Cabinet.
- Проверенный checkout: `vpn-cabinet-aaPanel-v0.3.42`, версия из `VERSION`: `0.3.42`.
- Дата статического review: 2026-08-26.
- Результат относится к локальному пакету, а не к работающему production-серверу.
- Production-код не изменялся. Добавлен только этот отчёт.
- Внешние серверы, домены и aaPanel не проверялись.
- PHP runtime в локальной среде отсутствует: команда `php -v` завершилась сообщением `zsh:1: command not found: php`. Поэтому PHP lint, HTTP/runtime-проверки, проверка фактических response headers и проверка поведения PHP-FPM не выполнялись.
- README использовался только как источник заявленной процедуры установки. Реализация и выводы подтверждались конфигурацией и кодом.
- Другие файлы `/audit/` в рамках этого этапа не читались.

### Классификация

- **Подтверждённая уязвимость** — небезопасная логика подтверждена кодом/пакетом; для эксплуатации могут требоваться явно перечисленные условия. Это не означает, что условия присутствуют на production.
- **Потенциальный риск** — опасный сценарий технически возможен, но не хватает live-конфигурации или иного доказательства фактической эксплуатации.
- **Hardening** — защитное улучшение без доказанного в текущем scope пути эксплуатации.
- **Отсутствие информации** — вывод нельзя подтвердить по предоставленному checkout.

## 2. Краткий итог

При корректном document root `/www/wwwroot/vpn-cabinet/public` основная файловая граница выбрана правильно: `.env`, SQLite, логи, импорты, обновления, бекапы, исходники и CLI-скрипты находятся выше web-root. В коде также есть host allowlist для трёх разных доменов, owner-only доступ к обновлениям/бекапам/импортам, проверка upload через `is_uploaded_file()`/`finfo`, безопасные случайные имена медиа и generic error pages.

Подтверждены пять проблем:

| ID | Severity | Кратко |
|---|---|---|
| INFRA-01 | High | Любой удалённый клиент может первым завершить web-установку и стать владельцем новой инсталляции |
| INFRA-02 | Medium | `CRON_SECRET` передаётся в URL path и попадает в request-target/logging surfaces |
| INFRA-03 | Medium | CLI/MySQL installation flow не закрепляет закрытые права на `.env` |
| INFRA-04 | Low | `TRUST_PROXY=true` доверяет `X-Forwarded-For`/`X-Forwarded-Proto` без списка доверенных proxy |
| INFRA-05 | Medium | Чувствительные HTML-ответы не получают `Cache-Control: no-store` |

Наиболее опасная aaPanel-ошибка — указать корнем сайта каталог проекта вместо `public/`. Это не подтверждённая уязвимость текущей конфигурации, потому что README и supplied Nginx fragment требуют правильный root, но последствия такой ошибки критичны: раскрытие SQLite/ZIP/log/source либо запуск CLI PHP-файлов через web.

## 3. Архитектура deployment и доказательства

### 3.1. Заявленная установка

README заявляет PHP 8.2+, aaPanel, три HTTPS-домена, cron раз в минуту и общий document root `/www/wwwroot/vpn-cabinet/public`: `README.md:50-57`, `README.md:59-77`. Это требования/инструкция, а не доказательство фактического production deployment.

### 3.2. Фактическая точка входа и файловая граница

- Единственный PHP-файл внутри `public/` — `public/index.php` (проверено инвентаризацией checkout).
- Entry point подключает bootstrap выше web-root: `public/index.php:5` -> `bootstrap.php`.
- `.env` загружается из корня проекта: `bootstrap.php:11`, `bootstrap.php:25`.
- SQLite по умолчанию находится в `BASE_PATH/storage/database.sqlite`: `config/app.php:21-29`, `src/Core/Database.php:21-39`.
- Приложение пишет PHP errors в `storage/logs/php-error.log`: `bootstrap.php:28-31`; application log — в `storage/logs/app.log`: `src/Core/Logger.php:24-34`.
- Nginx fragment прямо указывает document root и запрещает hidden paths, `.env`, `.sql`, `.log`, `.ini`: `deploy/nginx-vpn-cabinet.conf:1-15`.
- Apache front controller отключает listing и переписывает неизвестные пути на `index.php`: `public/.htaccess:1-5`.

Вывод: файловая изоляция реализована **при условии**, что каждый server/vhost действительно использует `.../public` как root. Полного live server block в checkout нет.

### 3.3. Маршруты и domain isolation

- Host берётся из `HTTP_HOST`, приводится к lower case, порт удаляется; допустимые hosts извлекаются из `ADMIN_URL`, `CABINET_URL`, `SUBSCRIPTION_URL`: `public/index.php:42-47`.
- При нескольких настроенных hosts неизвестный Host получает 421: `public/index.php:49-52`.
- Subscription host регистрирует только `/health`, `/s/{token}`, `/s/{token}/view` и удаление устройства, после чего dispatch завершается: `public/index.php:60-67`.
- Admin host перенаправляет `/` на `/admin` и отклоняет остальные non-admin paths; cabinet host отклоняет `/admin`: `public/index.php:69-79`.
- Admin authentication/section authorization применяется перед регистрацией admin routes: `public/index.php:81-105`.
- Web/CLI installers требуют три разных HTTPS-host: `src/Http/InstallerController.php:40-47`, `src/Http/InstallerController.php:163-179`, `bin/install.php:48-68`.
- Табличная опора административной модели: `admins`, `admin_permissions`, `audit_log`: `database/schema.sqlite.sql:3-20`, `:586-599`; route-to-UI примеры — `/admin/updates`, `/admin/backups`, `/admin/settings` в `public/index.php:236-249` и соответствующие `views/admin/*.php`.

Положительный вывод: при валидных трёх URL application-level isolation подтверждена кодом. Наличие трёх реальных TLS vhost, корректных DNS/SNI и сохранение исходного Host reverse proxy не подтверждены.

## 4. Матрица проверенных поверхностей

| Поверхность | Статус | Доказательство / вывод |
|---|---|---|
| Document root | Реализовано условно | `deploy/nginx-vpn-cabinet.conf:1-2`, `README.md:67-75`; live root неизвестен |
| `.env` по HTTP | Защищено при правильном root | Вне `public`; Nginx deny: `deploy/nginx-vpn-cabinet.conf:9-15`; CLI permissions — INFRA-03 |
| `database.sqlite` | Защищено при правильном root | `config/app.php:21-29`, `src/Core/Database.php:27-39`; находится в `storage` |
| Logs | Защищены от прямого web-доступа при правильном root | `bootstrap.php:28-31`, `src/Core/Logger.php:24-34`; права/retention live неизвестны |
| Backups | Вне web-root, owner-only download | Routes `public/index.php:238-247`; owner checks `src/Http/AdminController.php:1771-1904`; path confinement `src/Backup/BackupService.php:438-449`; storage `:464-480` |
| Imports | Вне web-root, owner-only | Routes `public/index.php:245-247`; owner+CSRF `src/Http/AdminController.php:1906-1966`; size/path/extraction checks `src/Import/LegacyImportService.php:638-698`, `:759-805`; файлы удаляются после успешного import `:406-407` |
| Updates | Вне web-root, owner-only | `src/Http/AdminController.php:1753-1768`; `src/Update/UpdateService.php:20-78`; path restrictions `:214-236`; publisher authenticity отсутствует — PR-02 |
| Source code | Вне web-root | `src`, `config`, `database`, `bin`, `views`, `bootstrap.php` находятся выше `public`; ошибочный root — PR-01 |
| Hidden files | Nginx: deny; Apache: неполное доказательство | `deploy/nginx-vpn-cabinet.conf:9-15`; в `public/.htaccess` собственного `FilesMatch`/deny нет, полагается на Apache/global config и правильный root |
| Directory listing | Apache явно off; Nginx live неизвестен | `public/.htaccess:1`; supplied Nginx fragment не задаёт `autoindex off`, хотя default Nginx обычно off |
| PHP execution в uploads | Для имеющихся upload paths не подтверждено | News: MIME allowlist, random extension, `storage/news`, `0660`: `src/Domain/BroadcastService.php:365-405`; отдача через controller: `src/Http/WebController.php:339-357`; imports/updates остаются в `storage` |
| Permissions | Частично | Web installer делает `.env` 0640 и SQLite 0660: `src/Http/InstallerController.php:106-112`; CLI flow — INFRA-03; live owner/group/umask неизвестны |
| HTTPS | Требование есть, enforcement не доказан | HTTPS URL validation: `src/Http/InstallerController.php:163-179`, `bin/install.php:48-68`; redirect/listen/SSL aaPanel server blocks отсутствуют |
| HSTS | Не найдено в checkout | Нет `Strict-Transport-Security` в `public/index.php:17-20`, supplied Nginx/Apache config; live header неизвестен |
| Reverse proxy | Частично | `TRUST_PROXY=false` default: `.env.example:44`; небезопасная enabled-ветка — INFRA-04 |
| `X-Forwarded-For` | Условно небезопасно | `src/Core/Web.php:101-109` берёт первый элемент без trusted-proxy validation |
| Host | Allowlist есть, но fail-open при невалидной single-host конфигурации | `public/index.php:42-52`; valid installers требуют три host, ручная ошибочная конфигурация — PR-03 |
| Три домена | Подтверждено в installers и router | `src/Http/InstallerController.php:40-47`; `bin/install.php:63-68`; `public/index.php:42-79` |
| Domain isolation | Подтверждено в application router | `public/index.php:49-79` |
| Admin-domain isolation | Подтверждено при трёх host | `public/index.php:69-79`, `:81-105`; assets остаются общими статическими файлами из `public/assets` |
| Subscription domain | Подтверждено при трёх host | `public/index.php:60-67`; capability хранится в `subscriptions.subscription_token`: `database/schema.sqlite.sql:345-364`; handlers — `SubscriptionController`/`SubscriptionService` |
| Health endpoint | Минимальный liveness | Route `public/index.php:61`; handler всегда отвечает `ok` и не проверяет DB/providers: `src/Http/SubscriptionController.php:171-175` |
| Cron URL/secret | Уязвимо | INFRA-02; route `public/index.php:145`, verifier `src/Http/CronController.php:24-29` |
| Secret в access logs | Подтверждён secret в request-target; live logging неизвестен | INFRA-02; subscription bearer URLs также требуют redaction/ограничения — PR-04 |
| Robots/indexing | Частично | `noindex,nofollow` есть у installer и subscription HTML: `views/install.php:2`, `views/layouts/subscription.php:2`; admin layouts и raw subscription response не имеют `X-Robots-Tag`; `robots.txt` отсутствует |
| Backup exposure | Прямой route защищён; filesystem exposure условно | Owner-only download + realpath confinement; ошибочный root/shared Unix user — PR-01/INFRA-03 |
| Error pages | Положительный контроль | Uncaught web error отдаёт generic HTML/JSON, детали пишет в log: `bootstrap.php:33-56`; router 404 generic: `src/Core/Router.php:57-60` |
| `APP_DEBUG` | Safe default, опасная настройка возможна | `.env.example:2-3`, `config/app.php:9-12`; `bootstrap.php:29` включает `display_errors=1` при debug |
| PHP settings | Недостаточно данных | Код задаёт только display/log errors/error_log: `bootstrap.php:28-31`; README заявляет upload limits `README.md:73`; live php.ini/FPM pool отсутствуют |
| aaPanel-specific | Требуется live validation | См. раздел 8 |

## 5. Подтверждённые уязвимости

### INFRA-01 — Неаутентифицированный web-installer позволяет захватить новую инсталляцию

- **Severity:** High
- **CWE:** CWE-306 — Missing Authentication for Critical Function
- **OWASP:** OWASP Top 10 2021 A01 — Broken Access Control
- **Затронутые файлы:** `public/index.php:22-32`; `src/Http/InstallerController.php:17-64`, `:68-120`, `:124-160`, `:205-214`; `views/install.php:4-8`.
- **Маршрут/API:** `GET /install`, `POST /install`.
- **Таблицы БД:** `admins` (`database/schema.sqlite.sql:3-13`) — создаётся owner; далее создаётся вся SQLite schema из `database/schema.sqlite.sql`.
- **UI:** публичная форма установки; после POST показывает username, owner password и cron URL.

**Условия эксплуатации**

1. Приложение доступно по сети до завершения установки.
2. `.env` отсутствует либо `APP_INSTALLED` остаётся `false`.
3. PHP-процесс может записывать project root и `storage`.
4. Атакующий выполняет GET `/install`, получает собственную session/CSRF token и отправляет POST с тремя контролируемыми HTTPS-hostnames.

**Последствия**

Атакующий первым создаёт owner account, получает сгенерированный пароль и `CRON_SECRET`, задаёт application/admin/subscription domains и контролирует новую инсталляцию. Это полный administrative takeover до законного владельца.

**Доказательство из кода**

- До установленного состояния entry point маршрутизирует все запросы к installer: `public/index.php:22-32`.
- `InstallerController::install()` проверяет только installed state, CSRF и PHP requirements; install secret, предварительная owner authentication, source IP allowlist или out-of-band подтверждение отсутствуют: `src/Http/InstallerController.php:27-52`.
- CSRF не является authentication: любой удалённый клиент может сначала открыть форму и получить собственный token: `views/install.php:8`, `src/Core/Web.php:28-45`.
- `createInstallation()` генерирует owner password/cron secret, создаёт `admins(role="owner")`, `.env` и возвращает credentials вызывающему клиенту: `src/Http/InstallerController.php:85-112`.
- Success UI выводит password и cron URL: `views/install.php:4-5`.

**Безопасная проверка**

Только на disposable локальной копии без реальных secrets/data: запустить локальный PHP server, GET `/install` с client A, извлечь cookie/CSRF, затем POST три тестовых домена. Зафиксировать, что дополнительного install credential не требуется. После теста удалить disposable copy целиком. В текущей среде тест не выполнялся из-за отсутствия PHP.

**Исправление**

Предпочтительно сделать первичную установку CLI-only. Если web-installer сохраняется:

1. До публикации сгенерировать одноразовый `INSTALL_SECRET`/token вне web-root с mode 0600.
2. Перед `createInstallation()` требовать token из защищённого канала, не из URL; сравнивать через `hash_equals`.
3. Дополнительно ограничить `/install` по source IP/VPN в temporary aaPanel/Nginx rule.
4. После успешной установки атомарно уничтожить token и на уровне web server возвращать 404 для `/install`.
5. Отдавать все installer responses с `Cache-Control: no-store`.

**Regression test**

- anonymous GET/POST без activation token -> 403/404 и отсутствие `.env`/`admins`;
- неправильный token -> отказ без filesystem/DB side effects;
- правильный one-time token -> одна успешная установка;
- повтор правильного token -> 409/404;
- token удалён после успеха, credentials response содержит `Cache-Control: no-store`.

### INFRA-02 — `CRON_SECRET` используется как часть GET URL

- **Severity:** Medium
- **CWE:** CWE-598 — Use of GET Request Method With Sensitive Query Strings (в данном случае secret находится в path request-target, но механизм утечки тот же)
- **OWASP:** OWASP Top 10 2021 A02 — Cryptographic Failures / exposure of sensitive secrets
- **Затронутые файлы:** `public/index.php:142-151`; `src/Http/CronController.php:22-55`; `src/Http/InstallerController.php:52-61`; `src/Http/AdminController.php:1986-2000`; `views/install.php:5`; `views/admin/settings.php:96-99`; заявленный URL workflow — `README.md:69-77`.
- **Маршрут/API:** `GET /internal/cron/{secret}`.
- **Таблицы/операции:** cron запускает jobs, reminders, subscription expiry/cleanup, pricing refresh, inbound/connection sync, traffic reset, scheduled backup и очистку token/order rows: `src/Http/CronController.php:31-48`.
- **UI:** полный URL показывается после установки и в admin settings.

**Условия эксплуатации**

Атакующему нужен доступ хотя бы к одному месту, где сохраняется request-target: aaPanel/Nginx access log, reverse proxy/CDN/WAF log, URL-task history, browser history, monitoring UI или diagnostic export. Фактический live log format в checkout отсутствует, но помещение секрета в request-target подтверждено кодом.

**Последствия**

Получив URL, атакующий может удалённо инициировать полный cron workload. Это позволяет вызывать внешние операции и потреблять ресурсы; lock предотвращает только одновременный запуск, но не раскрытие/повторное использование секрета. Автоматическая ротация секрета в UI не найдена.

**Доказательство из кода**

- Secret является route parameter: `public/index.php:145`.
- `CronController::run()` сравнивает именно path parameter с `system.cron_secret`: `src/Http/CronController.php:24-29`.
- Installer и settings строят URL конкатенацией `/internal/cron/` + secret: `src/Http/InstallerController.php:60`, `src/Http/AdminController.php:1999`.

**Безопасная проверка**

На локальном disposable Nginx/PHP instance установить fake `CRON_SECRET`, выполнить один запрос и проверить test access log/URL-task history. Реальный secret и production log не использовать. В текущей среде не выполнено: PHP отсутствует, full Nginx server block не предоставлен.

**Исправление**

1. Для aaPanel использовать CLI task: `/www/server/php/82/bin/php /www/wwwroot/vpn-cabinet/bin/cron.php`; URL cron отключить.
2. Если web cron необходим, использовать фиксированный `POST /internal/cron` и secret в `Authorization: Bearer ...` либо mTLS; ограничить source IP.
3. Не логировать authorization header; исключить/санитизировать legacy secret paths в access logs.
4. Добавить безопасную ротацию секрета и немедленно сменить текущий secret после миграции.

**Regression test**

- request-target/access log не содержит secret;
- GET legacy path не выполняет cron;
- POST без/wrong authorization -> 404/401;
- correct authorization -> один запуск;
- старый secret после rotation -> отказ;
- concurrent correct requests -> один worker, второй получает controlled busy response.

### INFRA-03 — CLI installation flow не закрепляет закрытые права на `.env`

- **Severity:** Medium
- **CWE:** CWE-732 — Incorrect Permission Assignment for Critical Resource
- **OWASP:** OWASP Top 10 2021 A05 — Security Misconfiguration
- **Затронутые файлы:** `.env.example:1-47`; `bin/install.php:9-43`, `:144-152`; заявленный extended flow `README.md:84-86`.
- **Маршрут/API:** CLI `php bin/install.php`; web route отсутствует.
- **Секреты:** `APP_KEY`, `CRON_SECRET`, DB credentials, Telegram/payment credentials хранятся в `.env`: `.env.example:13-45`.

**Условия эксплуатации**

Оператор следует documented extended flow, копирует checked-in `.env.example` (в checkout mode 0644) в `.env` при обычном umask 022, заполняет secrets и запускает `bin/install.php`. На multi-user host либо при компрометации другого сайта/процесса, имеющего filesystem read, `.env` доступен на чтение. Фактический production mode/owner/group не предоставлены; finding относится к небезопасному CLI flow, а не утверждает текущий live mode.

**Последствия**

Локальное раскрытие `APP_KEY`, cron secret, DB password и integration tokens; далее возможны расшифровка application secrets, доступ к БД/провайдерам и удалённый запуск cron.

**Доказательство из кода/пакета**

- CLI installer читает и перезаписывает существующий `.env`, но нигде не вызывает `chmod()` для него: `bin/install.php:9-31`, `:150-152`.
- Каталоги создаются с 0770 только если отсутствуют; umask и уже существующие modes не нормализуются: `bin/install.php:144-148`.
- В отличие от CLI, web installer явно делает `.env` 0640 и SQLite 0660: `src/Http/InstallerController.php:106-112`. Это подтверждает, что permission step существует только в одном из двух flows.
- В supplied checkout `.env.example` и `storage/*` имеют 0644/0755; это package evidence, не live evidence.

**Безопасная проверка**

В temporary directory без реальных secrets под umask 022 скопировать `.env.example` в `.env`, запустить CLI installer с fake DB/credentials и проверить `stat`/доступ отдельного Unix user. В текущей среде полноценный тест не выполнен из-за отсутствия PHP.

**Исправление**

1. В начале installer установить restrictive umask, например `umask(0077)`.
2. После каждого write атомарно закреплять `.env` как 0600 либо 0640 с dedicated group; SQLite и чувствительные storage artifacts — 0600/0660; directories — 0700/0750/0770 согласно выбранной модели.
3. Проверять результат chmod/chown/chgrp и завершать установку с ошибкой, если режим не удалось обеспечить; не подавлять ошибки через `@`.
4. В README давать точную owner/group/mode matrix, а не только совет временно назначить владельцем `www`.
5. Для aaPanel использовать отдельный PHP-FPM pool/user; shared `www` не даёт изоляции между сайтами даже при 0640/0660.

**Regression test**

- запустить CLI install под umask 022 и 002;
- assert: `.env` не имеет group/other write и other read; при single-user policy `mode & 0077 == 0`;
- assert закрытых modes для SQLite, backup, import, update, log artifacts;
- unrelated test Unix user не читает `.env`/SQLite/backup;
- PHP-FPM deployment user читает `.env` и пишет только `storage`.

### INFRA-04 — `TRUST_PROXY` принимает spoofed forwarding headers от любого клиента

- **Severity:** Low
- **CWE:** CWE-345 — Insufficient Verification of Data Authenticity
- **OWASP:** OWASP Top 10 2021 A05 — Security Misconfiguration
- **Затронутые файлы:** `.env.example:44`; `config/app.php:8-20`; `src/Core/Web.php:9-24`, `:101-110`; consumers: `src/Http/AdminController.php:2744-2755`, `src/Vpn/SubscriptionService.php:475-503`.
- **Маршрут/API:** все endpoints, которые вызывают `Web::ip()`; session start также использует `X-Forwarded-Proto`.
- **Таблицы БД:** `audit_log.ip_address` (`database/schema.sqlite.sql:586-599`), `device_registrations.ip_address` (`database/schema.sqlite.sql:420-432`).

**Условия эксплуатации**

`TRUST_PROXY=true`, а origin доступен клиенту напрямую либо последний proxy не перезаписывает входящие forwarding headers. Default — `false`, поэтому live exploitability без production `.env`/proxy topology не подтверждена.

**Последствия**

Атакующий подменяет IP в admin audit attribution и device registration data. Это ухудшает расследование, позволяет записывать ложные client IP и делает будущие IP-based controls небезопасными. Подмена `X-Forwarded-Proto` влияет на решение о Secure session cookie в конфигурациях, где `APP_URL` сам не задаёт HTTPS.

**Доказательство из кода**

- При boolean flag код без проверки `REMOTE_ADDR` берёт **первый** элемент client-controlled `HTTP_X_FORWARDED_FOR`: `src/Core/Web.php:101-109`.
- Нет `TRUSTED_PROXY_CIDRS`, hop count или right-to-left trusted-chain parsing.
- Audit и device registration сохраняют результат напрямую: `src/Http/AdminController.php:2744-2755`, `src/Vpn/SubscriptionService.php:488-502`.

**Безопасная проверка**

На локальном instance с fake data и `TRUST_PROXY=true` отправить два запроса с разными `X-Forwarded-For`, проверить test audit/device rows. Затем повторить с direct connection, который должен игнорироваться после исправления. Не тестировать внешний сервер.

**Исправление**

Предпочтительно нормализовать real client IP на Nginx (`set_real_ip_from` только для точных CIDR proxy/CDN, `real_ip_header`) и оставить application `TRUST_PROXY=false`. Альтернатива — добавить trusted proxy CIDR allowlist и разбирать цепочку справа налево, доверяя header только когда `REMOTE_ADDR` входит в allowlist. Proxy должен удалять client-supplied forwarding headers и записывать собственные.

**Regression test**

- `TRUST_PROXY=false`: XFF/XFP игнорируются;
- enabled + untrusted `REMOTE_ADDR`: headers игнорируются;
- enabled + trusted proxy: выбирается правильный client hop;
- malformed/multi-value headers не принимаются;
- audit/device rows сохраняют ожидаемый IP.

### INFRA-05 — Чувствительные HTML-ответы не запрещают browser/proxy caching

- **Severity:** Medium
- **CWE:** CWE-525 — Use of Web Browser Cache Containing Sensitive Information
- **OWASP:** OWASP Top 10 2021 A05 — Security Misconfiguration
- **Затронутые файлы:** `public/index.php:17-20`; `src/Http/InstallerController.php:27-64`; `views/install.php:4-8`; `src/Http/SubscriptionController.php:71-155`; `views/subscription/show.php:67-85`, `:105-164`, `:176-184`; authenticated layouts/controllers через `src/Core/Auth.php:23-59`.
- **Маршруты/API:** `/install`, `/s/{token}/view`, `/admin/*`, `/cabinet`, `/support/*` и другие session-protected HTML pages.
- **UI/data:** installer owner password/cron URL; subscription bearer URL, raw keys, device identifiers/IP activity; admin/cabinet PII и operational data.

**Условия эксплуатации**

Пользователь открывает чувствительную страницу в браузере/на общем устройстве либо response проходит через ошибочно настроенный cache/reverse proxy. Атакующий позднее получает доступ к browser history/cache или cache storage. TLS не запрещает локальное caching.

**Последствия**

Возможное восстановление owner password после установки, cron URL, subscription bearer link/raw keys, device/IP information или admin/cabinet content после завершения session/logout.

**Доказательство из кода**

- Global headers содержат `nosniff`, frame/referrer/permissions policy, но не cache policy: `public/index.php:17-20`.
- Installer success page прямо выводит password и cron URL: `views/install.php:4-5`.
- Subscription HTML handler не задаёт `Cache-Control`, хотя отображает `public_url`, devices, IP activity и keys: `src/Http/SubscriptionController.php:71-155`, `views/subscription/show.php:67-85`, `:105-164`.
- Raw subscription response, напротив, корректно использует `private, no-store, no-cache`: `src/Http/SubscriptionController.php:185-247`. Значит проблема ограничена не всеми response types и должна исправляться адресно/middleware.
- Поиск по checkout нашёл `no-store` только у raw subscription и admin backup download; общего sensitive-page middleware нет.

**Безопасная проверка**

На локальном instance с fake owner/subscription выполнить `curl -D -` для указанных routes и проверить отсутствие `Cache-Control: no-store`. Browser test — войти с fake account, открыть page, logout и проверить offline/back behavior. В текущей среде не выполнено из-за отсутствия PHP.

**Исправление**

Добавить централизованную policy для installer, authenticated cabinet/admin/support и всех bearer subscription responses:

```text
Cache-Control: no-store, private, max-age=0
Pragma: no-cache
Expires: 0
```

Публичную home page и immutable static/news media оставить на отдельной осознанной policy. Для subscription/admin domains дополнительно задать `X-Robots-Tag: noindex, nofollow, noarchive`.

**Regression test**

- все sensitive routes всегда содержат `no-store`, включая 2xx/3xx/4xx и installer success;
- public home/static assets сохраняют отдельный ожидаемый cache policy;
- после logout sensitive page не восстанавливается из ordinary cache;
- raw `/s/{token}` продолжает иметь `private, no-store`.

## 6. Потенциальные риски

### PR-01 — Ошибочный aaPanel document root раскрывает весь проект

**Статус:** потенциальный риск, не подтверждённая live-уязвимость.

Supplied config и README требуют `.../public`, поэтому текущая package architecture корректна. Но если в aaPanel оставить root `/www/wwwroot/vpn-cabinet`, защитный `public/.htaccess` не применяется к parent paths, а Nginx fragment может не закрыть `.sqlite`/`.zip`/`.bak`. Тогда становятся web-visible `storage/database.sqlite`, import SQLite, backups, update ZIP, logs/source; generic PHP handler может выполнить `/bin/cron.php` (в нём нет web-SAPI guard). Точные последствия зависят от server block.

**Контроль:** проверить `root` во всех трёх live vhost и негативные запросы к `/.env`, `/storage/database.sqlite`, `/storage/backups/...`, `/src/Core/Config.php`, `/bin/cron.php`. Проверять только собственный локальный/production instance с разрешением; в текущем review не выполнялось.

### PR-02 — Update package имеет целостность, но не подтверждает publisher authenticity

**Статус:** потенциальный supply-chain риск.

Owner-only и CSRF подтверждены: `src/Http/AdminController.php:1753-1768`. `UpdateService::validateArchive()` проверяет product/version/path и SHA-256, но hashes находятся в том же неподписанном `update.json`: `src/Update/UpdateService.php:81-121`. Такой archive может содержать произвольный новый PHP-код/SQL, если его загрузит owner; подпись издателя/trusted key не проверяется. Это не названо подтверждённой уязвимостью, потому что trusted distribution model и источник update ZIP не предоставлены.

**Контроль:** detached Ed25519 signature на canonical manifest, pinned public key вне writable tree, release provenance, offline verification и тест отказа для tampered/unsigned package.

### PR-03 — Host isolation fail-open при ручной невалидной конфигурации

`$hostsAreDistinct` становится true уже при числе уникальных непустых hosts больше одного, а при всех пустых/одинаковых URL domain isolation полностью отключается: `public/index.php:42-49`. Оба installers валидируют три разных host, поэтому normal flow защищён. Риск возникает при ручном `APP_INSTALLED=true`, обходе installer validation или повреждённом `.env`.

**Контроль:** bootstrap должен fail closed, если не получены ровно три разных валидных HTTPS-host; unknown Host отклонять всегда, включая degraded configuration.

### PR-04 — Bearer subscription tokens и cron URL требуют специальной log policy

`/s/{token}` и `/s/{token}/view` несут bearer capability в request path: `public/index.php:60-65`, `:147-151`. Даже при `Referrer-Policy: strict-origin-when-cross-origin` (`public/index.php:19`) исходный request-target обычно доступен edge/access logging systems. Текущие aaPanel/Nginx/CDN log formats, доступы и retention не предоставлены, поэтому фактическая утечка subscription token не подтверждена.

**Контроль:** ограничить доступ к logs, сократить retention, не отправлять raw URI в analytics/support exports, редактировать token segments, установить `no-referrer`/`X-Robots-Tag` на subscription domain. Robots не является access control.

### PR-05 — Shared `www` и незафиксированные modes storage artifacts

Web installer создаёт directories 0770, `.env` 0640, SQLite 0660; news media 0660. Но final backups/import copies/logs/update artifacts не везде получают явный chmod, а supplied storage directories имеют mode 0755. Реальный PHP-FPM umask/owner/group неизвестен. Если несколько aaPanel sites выполняются одним Unix user `www`, даже 0640/0660 не разделяют сайты.

**Контроль:** dedicated pool/user, exact group ownership, restrictive umask, post-create chmod для всех sensitive artifacts и automated permission audit.

### PR-06 — Crash во время update может оставить maintenance lock

`storage/maintenance.lock` создаётся перед заменой файлов и удаляется в normal/catch paths: `src/Update/UpdateService.php:148-182`. Process kill/power loss не проходит эти paths; `public/index.php:54-58` тогда продолжит отдавать 503 всем non-admin requests. Это availability risk, а не доказанный remote security exploit.

**Контроль:** lock с timestamp/PID/update status, startup reconciliation, documented storage-safe manual recovery и regression test на forced process termination.

## 7. Hardening-рекомендации

### 7.1. Nginx/Apache

1. Использовать три отдельных TLS vhost с одним точным root `/www/wwwroot/vpn-cabinet/public`.
2. На port 80 делать unconditional 308 redirect на соответствующий HTTPS host; не строить target из непроверенного arbitrary Host.
3. После проверки всех поддоменов добавить HSTS, например `Strict-Transport-Security: max-age=31536000; includeSubDomains`; `preload` включать только после отдельного решения.
4. Явно задать `autoindex off`.
5. Разрешить PHP execution только для `public/index.php`; любой другой `*.php` в `public` отклонять. В PHP location использовать `try_files $uri =404`/точный `location = /index.php`.
6. Защитные deny rules держать раньше generic PHP regex. Defense-in-depth закрыть `.env`, `.git`, hidden files, `.sqlite`, `.db`, `.sql`, `.log`, `.zip`, `.bak`, `.backup`, `storage`, `src`, `config`, `database`, `bin`, `views` даже при ошибке alias/location.
7. Для Apache добавить explicit hidden-file/backup deny и security headers; текущий `.htaccess` задаёт только `Options -Indexes` и rewrite.
8. Отключить version banners (`server_tokens off`, `expose_php=Off`) и использовать generic 4xx/5xx pages без stack trace/path disclosure.

### 7.2. TLS, proxy и Host

1. Проверить certificate/SNI/renewal для cabinet, admin, subscription domains отдельно.
2. Reverse proxy должен сохранять validated original Host; backend должен отклонять неизвестные hosts.
3. Не включать `TRUST_PROXY` без trusted CIDR model. Лучше нормализовать client IP на Nginx и оставить flag false.
4. Ограничить прямой доступ к origin, если используется CDN/load balancer; иначе forwarding headers и edge-only controls обходятся.
5. Добавить startup validation: `APP_URL == CABINET_URL`, ровно три разных HTTPS-host, production debug=false.

### 7.3. Storage и permissions

1. Code/config/views — read-only для PHP-FPM после установки; writable только `storage` и контролируемый atomic `.env` step.
2. Не оставлять весь project root владельцем shared `www` с write permission после web install.
3. Для sensitive files использовать 0600/0640; directories 0700/0750/0770 по модели; проверять owner/group после распаковки ZIP.
4. Отдельно проверять SQLite main/WAL/SHM, `.env`, logs, full/settings backups, update rollback ZIP, import originals/extracted DB, news media, locks/cache.
5. Разнести backup password и encrypted archive; Telegram chat ID/доступы рассматривать как отдельную trust boundary.
6. Настроить retention/rotation для app/PHP/Nginx/aaPanel logs и не включать secrets/request bodies.

### 7.4. Indexing, cache и headers

1. Для admin/subscription/install добавить server-level `X-Robots-Tag: noindex, nofollow, noarchive`; meta tag оставить как дополнительный, не основной контроль.
2. Добавить domain-specific `robots.txt`, но не считать его защитой bearer URLs.
3. Реализовать INFRA-05; sensitive errors/redirects также должны иметь `no-store`.
4. Рассмотреть более строгий `Referrer-Policy: no-referrer` на subscription domain.
5. Сохранить имеющиеся положительные headers `nosniff`, `DENY`, permissions policy; отдельно спроектировать CSP после инвентаризации inline scripts/styles.

### 7.5. Health и cron

1. `/health` сейчас только liveness и всегда отвечает `ok`; не использовать его как readiness доказательство DB/queue/providers.
2. Если endpoint нужен только load balancer, ограничить network source; не включать в него secrets/version/config.
3. Предпочесть CLI cron; использовать web cron только с header auth, source allowlist и sanitized logging.
4. Мониторить duration, busy/error status и stale lock; не публиковать cron URL в тикетах/скриншотах.

### 7.6. PHP 8.2 / PHP-FPM baseline

Проверить live `php.ini` и pool; checkout этого не доказывает:

- `display_errors=Off`, `display_startup_errors=Off`, `log_errors=On`;
- `expose_php=Off`;
- `cgi.fix_pathinfo=0`;
- `allow_url_include=Off`;
- `session.use_strict_mode=1`, `session.cookie_secure=1`, `session.cookie_httponly=1`, `session.cookie_samesite=Lax` (application уже задаёт cookie attributes, но system baseline нужен);
- `upload_max_filesize=50M`, `post_max_size=52M`, согласованные `memory_limit`, `max_execution_time`, `max_input_time`;
- закрытый `upload_tmp_dir` без execution;
- обязательные extensions из installer/README, актуальная PHP 8.2 patch version;
- production OPcache policy и reset после deployment;
- `open_basedir` — exact project root + необходимый temp path, а не весь `/www/wwwroot`.

## 8. aaPanel-specific deployment risks и проверка

### 8.1. Site directory vs running directory

Во всех трёх сайтах проверить generated Nginx/Apache config, а не только поле в UI. Root должен завершаться на `/vpn-cabinet/public`. Нельзя использовать package root.

### 8.2. Anti-cross-site / `.user.ini` / `open_basedir`

aaPanel может создавать `.user.ini`/open_basedir для site directory. Если разрешён только `.../public`, `public/index.php:5` не сможет подключить parent `bootstrap.php`, а приложение — читать `.env` и `storage`. Небезопасное решение — открыть весь `/www/wwwroot`. Правильное — exact `/www/wwwroot/vpn-cabinet` плюс нужный temp directory и dedicated pool.

Файл `.user.ini` в supplied checkout отсутствует; live aaPanel-generated file не предоставлен.

### 8.3. Общий Unix user

README предлагает временно назначить project owner пользователю `www`: `README.md:82`. Если все сайты выполняются тем же `www`, компрометация соседнего сайта может дать чтение/запись VPN Cabinet независимо от цифровых modes внутри общей owner boundary. Нужен отдельный Unix user/PHP-FPM pool либо эквивалентная изоляция.

### 8.4. Rewrite/PHP handler ordering

`deploy/nginx-vpn-cabinet.conf` — fragment, не полный server block. Нужно проверить итог `nginx -T`: порядок hidden deny и PHP regex, `SCRIPT_FILENAME`, `try_files`, root, upload limit, access/error logs, SSL redirect и headers. Один и тот же fragment должен быть установлен во все три vhost.

### 8.5. aaPanel URL cron

Документированный URL-task раскрывает secret в URL — INFRA-02. Для aaPanel безопаснее Shell task с точным PHP 8.2 binary и `bin/cron.php`; сам CLI script использует lock `storage/cron.lock`: `bin/cron.php:22-31`.

### 8.6. Release extraction и updater

После распаковки проверить, что aaPanel не изменил owner/group/modes, не создал public aliases на storage и не оставил project root writable. Update service требует write к application files; это повышенная capability. Желательно отдельное controlled deployment identity/maintenance procedure вместо постоянной write capability PHP-FPM к исходникам.

## 9. Положительные controls

- Correct public-only entry point и storage/source вне web-root.
- Nginx hidden/sensitive extension deny: `deploy/nginx-vpn-cabinet.conf:9-15`.
- Apache `Options -Indexes`: `public/.htaccess:1`.
- Три разных HTTPS URL валидируются обоими installers.
- Unknown Host получает 421 при валидной multi-host конфигурации.
- Admin/cabinet/subscription routes разделяются до dispatch.
- Session cookies host-only, HttpOnly, SameSite=Lax; Secure определяется через HTTPS config/transport: `src/Core/Web.php:9-24`.
- Global `nosniff`, `X-Frame-Options: DENY`, referrer и permissions headers: `public/index.php:17-20`.
- Uncaught exception client response generic; подробности уходят в storage logs.
- Full backup шифруется AES-256-GCM с PBKDF2 и хранится вне public: `src/Backup/BackupService.php:49-95`, `:369-390`, `:464-480`.
- Backup downloads требуют owner и realpath confinement.
- Imports требуют owner+CSRF, имеют size limits, traversal checks, извлекают только `vpn_bot.db`, открывают source SQLite с `PRAGMA query_only=ON` и очищают staged files после успеха.
- Updates требуют owner+CSRF, проверяют product/version/path/file hashes и блокируют `.env`, `.git`, `storage`, `uploads`, `vendor`.
- News upload проверяет server-side MIME, size, random filename и находится вне executable web-root.
- Raw subscription responses уже имеют `private, no-store, no-cache`.
- `APP_DEBUG=false` и `TRUST_PROXY=false` являются defaults.

## 10. Отсутствие информации / ограничения

Для заключения о production необходимы, но не предоставлены:

1. Полные generated aaPanel Nginx/Apache configs всех трёх vhost (`nginx -T` с secrets redacted).
2. Фактические DNS, certificate chains, TLS versions/ciphers, HTTP->HTTPS redirect и HSTS headers.
3. Реальные owner/group/modes/ACL для project root, `.env`, SQLite/WAL/SHM, logs, backups, imports, updates, cache/locks.
4. PHP-FPM pool user/group, chroot/open_basedir/`.user.ini`, umask и возможность соседних сайтов обращаться к файлам.
5. Live `php -i`/ini values и PHP 8.2 patch level/extensions.
6. Reverse proxy/CDN/WAF topology, origin ACL, trusted proxy CIDRs и правила перезаписи Host/XFF/XFP.
7. Access/error log formats, наличие `$request_uri`/`$request`, права доступа, export/rotation/retention и redaction.
8. Фактическая aaPanel cron task: URL или CLI, owner процесса и её output/log destination.
9. Live response headers/error pages/cache behavior для sensitive routes.
10. Backup Telegram chat access model, реальный password strength/rotation и filesystem modes созданных архивов.
11. Publisher/distribution trust model для update ZIP.

## 11. Приоритет remediation

### P0 — до публикации новой инсталляции

1. Закрыть INFRA-01: CLI-only или one-time authenticated installer + temporary network allowlist.
2. Проверить три точных `public/` roots и запретить direct access к package root/storage.
3. Перевести cron на CLI и ротировать текущий URL secret (INFRA-02).

### P1 — до production acceptance

1. Исправить CLI permissions (INFRA-03), выделить deployment/FPM identity.
2. Добавить no-store/noindex policies (INFRA-05).
3. Настроить HTTPS redirect/HSTS и проверить TLS всех трёх domains.
4. Оставить `TRUST_PROXY=false` либо реализовать trusted CIDR chain (INFRA-04).
5. Проверить log redaction для cron/subscription bearer paths.

### P2 — hardening/operations

1. Подписывать update manifests.
2. Fail-closed host validation.
3. Explicit PHP-only-index/autoindex/hidden/backup deny rules.
4. Stale maintenance lock recovery, health/readiness/monitoring и permission drift checks.

## 12. Передать следующему этапу

- **Update security/reliability:** отдельно проверить publisher signature model, decompression/memory limits, crash-consistency, DB migration rollback и stale `maintenance.lock`. В этом этапе подтверждена только infrastructure часть; полный updater audit не выполнялся.
- **Logging/privacy:** отдельно инвентаризировать содержимое application/provider errors и Telegram callback data в `storage/logs/app.log`, чтобы доказать отсутствие API tokens, personal data и raw bearer values. Здесь проверялись deployment/exposure paths, а не полный data-flow каждого log call.
- **Subscription capability security:** отдельно оценить lifecycle/rotation/entropy/revocation bearer `subscription_token` и операции `/s/{token}/devices/...`; здесь рассмотрены domain/log/cache controls, а не полный authorization audit capability URL.

## 13. Заключение

Пакет имеет правильную базовую идею deployment — один `public/index.php`, storage/source вне document root и application-level разделение трёх hosts. Однако безопасный production результат сильно зависит от exact aaPanel server blocks, Unix identity и permissions. До публикации следует обязательно закрыть unauthenticated installer window, убрать cron secret из URL, закрепить CLI file modes и cache policies, а затем подтвердить live root/TLS/proxy/log/PHP-FPM settings на собственном сервере.
