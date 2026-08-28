# VPN Cabinet — code-quality и supply-chain аудит

Дата: 2026-08-26  
Проверенная версия: `0.3.42` (`VERSION:1`)  
Каталог: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`

## 1. Резюме

На этом этапе **не подтверждено новых уязвимостей безопасности**. Security findings с ID, Severity, CWE и OWASP не создавались, поэтому предыдущие security findings не дублируются.

Подтверждены следующие проблемы качества и сопровождаемости:

| ID | Приоритет | Кратко |
|---|---:|---|
| CQSC-01 | P1 | `fileinfo` требуется рабочему коду, но отсутствует в `composer.json` и обеих проверках установщика |
| CQSC-02 | P1 | updater не проверяет полноту backup/restore, но сообщает, что файлы восстановлены |
| CQSC-03 | P2 | основной logger подавляет и игнорирует ошибку записи |
| CQSC-04 | P2 | чистая схема и цепочка миграций расходятся: после update остаётся неиспользуемая `user_vpn_settings` |
| CQSC-05 | P2 | заявлен открытый диапазон PHP `>=8.2`, но есть API, deprecated в PHP 8.5 |
| CQSC-06 | P2 | дублирование платёжной оркестрации уже привело к разной обработке Crypto Pay URL |
| CQSC-07 | P2 | версия приложения продублирована magic constants в исходящих `User-Agent` |
| CQSC-08 | P2 | генератор update ZIP не проверяет результаты добавления файлов и закрытия архива |

Отдельно зафиксированы потенциальные риски, hardening-рекомендации и недостающие доказательства. В частности, SHA-256 внутри update ZIP подтверждает внутреннюю целостность архива, но не происхождение релиза; это не оформлено как новая подтверждённая уязвимость.

## 2. Границы и методика

- README использовался только как источник заявлений. Каждое заключение о реализации проверялось по коду, маршрутам, схеме БД и UI.
- Предыдущие отчёты из `audit/` не читались, как потребовано задачей.
- Production-код, конфигурация и данные не изменялись. Создан только этот отчёт.
- Внешние серверы не проверялись, HTTP-запросы не выполнялись.
- Проверены `composer.json`, lock-файлы, PHP/JS-код, локальные сторонние assets, сертификат, update mechanism, schemas, migrations, installers и тестовый runner.
- Статический поиск не доказывает отсутствие dead code или deprecated API во всех динамических путях. Такие выводы ниже ограничены найденными доказательствами.

## 3. Доступные и недоступные проверки

### 3.1. Выполнено

| Проверка | Результат |
|---|---|
| Инвентаризация PHP | 115 файлов, 22 860 строк |
| `composer.json` | валидный JSON (`jq empty composer.json`) |
| SQLite schema + seed | загружены в `sqlite3 :memory:`; `PRAGMA integrity_check` → `ok`; `PRAGMA foreign_key_check` не вернул нарушений |
| SQLite состав | 62 прикладные таблицы, 3 строки в `plans` после seed |
| MySQL/SQLite статическое сравнение | одинаковые 62 имени прикладных таблиц; статически сопоставленные имена колонок совпали |
| JS опасные примитивы | в first-party JS не найдено `eval`, `new Function`, `document.write` |
| Внешние CDN | удалённые `<script src>`, stylesheet `<link href>` и CSS `@import` не найдены |
| Пустые `catch` | пустых блоков `catch {}` в `src/` не найдено |
| Локальный сертификат | PEM успешно разобран системным OpenSSL; сведения приведены в разделе 8 |
| Локальные assets | рассчитаны SHA-256, проверено наличие license-файлов |

### 3.2. Не выполнено из-за окружения

| Требуемая проверка | Фактический результат | Что это означает |
|---|---|---|
| `php -l` для всех PHP | `zsh: command not found: php`; проверено 0/115 файлов | синтаксическая корректность PHP текущим аудитом не доказана |
| `php tests/run.php` | `zsh: command not found: php` | ни один runtime test не запущен; 193 вызова `$assert(...)` — только статический объём runner, не число прошедших тестов |
| Composer validation/audit | `composer` отсутствует | `composer validate` и `composer audit` не выполнялись |
| JS syntax/runtime tests | `node` отсутствует | JS проверен поиском и чтением, но не parser/runtime |
| MySQL schema execution | `mysql` отсутствует | MySQL DDL сопоставлен статически, но не выполнен реальным MySQL/MariaDB |

Существующий тестовый runner: `tests/run.php:1-2346`. В нём есть поведенческие проверки SQLite и отдельных сервисов, но также много source-presence assertions через `str_contains`, например `tests/run.php:1998-2018`; такие assertions подтверждают наличие строк, а не выполнение функции.

## 4. Подтверждённые проблемы качества

### CQSC-01 — обязательный `fileinfo` пропущен в декларации и preflight

**Классификация:** подтверждённый дефект надёжности/установки, не security vulnerability.  
**Приоритет:** P1.

**Затронутые файлы и доказательство:**

- README заявляет `fileinfo` как обязательное расширение: `README.md:50-54`, инструкция aaPanel — `README.md:69-75`.
- `composer.json:6-14` перечисляет PHP extensions, но не `ext-fileinfo`.
- Web installer `InstallerController::missingRequirements()` проверяет список без `fileinfo`: `src/Http/InstallerController.php:182-191`.
- CLI installer делает то же: `bin/install.php:34-41`.
- Рабочий код напрямую создаёт `finfo` и использует `FILEINFO_MIME_TYPE`: `BroadcastService::storeMedia()`, `src/Domain/BroadcastService.php:364-405`, критическая строка 381.
- Маршруты функции: `GET/POST /admin/broadcasts`, `public/index.php:216-217`.
- Контроллер передаёт upload в сервис: `AdminController::createBroadcast()`, `src/Http/AdminController.php:1490-1551`, upload — строки 1532-1543.
- UI разрешает JPG/PNG/WEBP/MP4: `views/admin/broadcasts.php:20-22,49`.
- Метаданные сохраняются в `broadcasts.media_type` и `broadcasts.media_filename`: `database/schema.sql:601-628`, SQLite-аналог `database/schema.sqlite.sql:601-628`.

**Условия проявления:** установка на PHP без `fileinfo` проходит preflight; затем администратор загружает фото или MP4 в рассылку.

**Последствия:** поздняя фатальная ошибка вместо отказа на этапе установки; рассылка с медиа недоступна.

**Безопасная проверка:** на локальном PHP-сборочном окружении отключить `fileinfo`, вызвать только installer preflight и убедиться, что установка блокируется до изменения БД/`.env`. Не требуется отправлять рассылку во внешний Telegram.

**Исправление:** добавить `ext-fileinfo` в `composer.json`; включить `fileinfo` в общий единый список требований, используемый и web-, и CLI-installer. Не хранить три независимых списка требований.

**Regression test:** unit test общей `RuntimeRequirements` с подменяемым источником `extension_loaded`; отдельные assertions, что `fileinfo` обязательно для обоих installer entrypoints.

### CQSC-02 — updater может заявить успешный откат при неполном backup/restore

**Классификация:** подтверждённый дефект целостности и обработки ошибок, не новая security vulnerability.  
**Приоритет:** P1.

**Затронутые файлы и доказательство:**

- `UpdateService::installArchive()` проверяет только `ZipArchive::open()`, но игнорирует результаты `addFile()`, `addFromString()` и `close()`: `src/Update/UpdateService.php:124-142`, особенно 135, 140-141.
- Создание maintenance lock подавлено, результат не проверен: `src/Update/UpdateService.php:148`.
- При ошибке вызывается `restoreBackup()`, после чего статус без дополнительной проверки выставляется `rolled_back`, а исключение утверждает «файлы восстановлены»: `src/Update/UpdateService.php:173-179`.
- `restoreBackup()` молча пропускает `getFromIndex() === false` и не проверяет `file_put_contents()`/`close()`: `src/Update/UpdateService.php:186-212`, особенно 203-209.
- UI обещает backup и откат при файловой ошибке: `views/admin/updates.php:15`.
- README заявляет «резервную копию и файловый откат»: `README.md:40`; ограничение по миграциям БД честно указано отдельно в `README.md:183`.
- Маршрут установки: `POST /admin/updates`, `public/index.php:236-237`; доступ owner + CSRF проверяется в `AdminController::uploadUpdate()`, `src/Http/AdminController.php:1753-1768`.
- История состояния хранится в `app_updates`: `database/schema.sql:647-661`, SQLite-аналог `database/schema.sqlite.sql:647-661`.

**Условия проявления:** переполненный диск, ошибка записи ZIP, смена прав, сбой файловой системы либо повреждение backup entry во время отката.

**Последствия:** часть исходных файлов может не попасть в backup или не восстановиться; БД получает статус `rolled_back`, оператору возвращается ложное подтверждение восстановления. Возможна неработоспособная смешанная версия приложения.

**Безопасная проверка:** только на временной локальной копии проекта; внедрить файловый adapter/fault injector, который возвращает ошибку на конкретном `addFile`, `close` или restore write. Не использовать production storage.

**Исправление:** проверять каждую операцию ZIP и файловой записи; до первой замены файла закрыть и повторно открыть backup, сверить список и хеши; при неполном восстановлении выставлять отдельное состояние `rollback_failed`, сохранять maintenance lock и выдавать точную инструкцию ручного восстановления.

**Regression tests:**

1. ошибка `addFile`/`close` блокирует установку до изменения файлов;
2. неполный backup не считается валидным;
3. ошибка restore write не даёт статус `rolled_back`;
4. после успешного rollback хеши всех затронутых файлов равны исходным;
5. новые файлы удаляются, существовавшие восстанавливаются.

### CQSC-03 — отказ logger полностью подавляется

**Классификация:** подтверждённый observability/reliability defect.  
**Приоритет:** P2.

**Доказательство:** `Logger::write()` выполняет `@file_put_contents(...)` и не обрабатывает результат: `src/Core/Logger.php:24-34`. Этот logger является последним обработчиком uncaught/fatal ошибок: `bootstrap.php:33-62`.

**Условия проявления:** `storage/logs` отсутствует или недоступен для записи, диск заполнен, исчерпана квота.

**Последствия:** исходная ошибка и сам отказ логирования могут исчезнуть одновременно; расследование инцидента затрудняется.

**Безопасная проверка:** локально подменить log sink на adapter, возвращающий `false`, и проверить fallback без изменения прав реального каталога.

**Исправление:** проверять результат; использовать fallback `error_log()`/stderr для CLI; добавить health-check записи в storage; не вызывать тот же неисправный sink рекурсивно.

**Regression test:** при отказе primary sink сообщение один раз попадает в fallback и не раскрывается в HTTP response.

### CQSC-04 — clean install и migration-upgrade оставляют разные схемы

**Классификация:** подтверждённый schema drift/dead schema artifact.  
**Приоритет:** P2.

**Доказательство:**

- Миграция `database/migrations/0.3.4_ticket_chat.sql:8-13` создаёт `user_vpn_settings`.
- В текущих чистых схемах этой таблицы нет.
- Следующая миграция создаёт заменяющую `vpn_node_settings`: `database/migrations/0.3.5_node_flow.sql:1-6`.
- Текущая clean schema содержит только `vpn_node_settings`: `database/schema.sql:181-186`, `database/schema.sqlite.sql:181-186`.
- Текущий runtime читает и пишет `vpn_node_settings`: `AdminController` — `src/Http/AdminController.php:390,461,531-536`; `ProvisioningService` — `src/Vpn/ProvisioningService.php:144-149,474-476`.
- Тест подтверждает только новую таблицу: `tests/run.php:517`.
- Поиск `user_vpn_settings` во всём проекте дал единственное совпадение — саму миграцию 0.3.4.

**Условия проявления:** последовательное обновление старой установки через 0.3.4; clean install 0.3.42 таблицу не создаёт.

**Последствия:** upgraded и clean installations имеют разный DDL; остаётся неиспользуемая таблица, усложняющая backup/import, поддержку и будущие миграции. Утрата данных не доказана: кодовых читателей старой таблицы нет.

**Безопасная проверка:** в двух локальных временных SQLite DB сравнить clean schema и полную migration chain; отдельно проверить наличие и количество строк в legacy table до предлагаемого удаления.

**Исправление:** добавить явную cleanup migration только после подтверждения, что `user_vpn_settings` не содержит необходимых legacy-данных; документировать переход с user-level Flow на node-level Flow.

**Regression test:** нормализованный список таблиц/колонок clean install равен результату обновления с минимально поддерживаемой версии; cleanup migration повторно безопасна.

### CQSC-05 — диапазон PHP включает 8.5, но код содержит deprecated API

**Классификация:** подтверждённая проблема forward compatibility.  
**Приоритет:** P2.

**Доказательство:**

- `composer.json:7` разрешает любую PHP-версию `>=8.2`, без верхней границы.
- `curl_close()` вызывается в `HttpClient::request()`: `src/Core/HttpClient.php:73-79`, строка 76. Официальная документация помечает функцию deprecated с PHP 8.5 и указывает, что с PHP 8.0 она не имеет эффекта: <https://www.php.net/manual/en/function.curl-close.php>.
- `ReflectionMethod::setAccessible(true)` вызывается в тесте: `tests/run.php:522-524`. Метод deprecated с PHP 8.5 и не имеет эффекта с PHP 8.1: <https://www.php.net/manual/en/reflectionmethod.setaccessible.php>.
- Общий перечень deprecations PHP 8.5: <https://www.php.net/manual/en/migration85.deprecated.php>.

**Условия проявления:** запуск приложения/тестов на PHP 8.5 с `E_DEPRECATED`, особенно если CI преобразует deprecations в исключения.

**Последствия:** шум логов либо падение strict CI; `curl_close` не даёт полезного поведения уже на поддерживаемом диапазоне.

**Безопасная проверка:** CI matrix PHP 8.2 и 8.5, `error_reporting=E_ALL`, deprecations преобразовать в test failures.

**Исправление:** удалить `curl_close()` и позволить handle освободиться по завершении scope; убрать `setAccessible(true)`.

**Regression test:** полный runner проходит на минимальной и максимальной заявленной версии без deprecation output.

### CQSC-06 — платёжная оркестрация продублирована и уже расходится

**Классификация:** подтверждённый duplication/weak abstraction defect; runtime impact зависит от ответа провайдера.  
**Приоритет:** P2.

**Доказательство:** четыре сервиса независимо создают те же gateways, выбирают провайдера, извлекают external ID/payment URL и переводят заказ из `creating` в `pending` либо `failed`:

- `DeviceUpgradeService`: `src/Payment/DeviceUpgradeService.php:17-22,70-87`;
- `TrafficAddonService`: `src/Payment/TrafficAddonService.php:20-25,94-112`;
- `CatalogService`: `src/Payment/CatalogService.php:17-22,99-116`;
- `SubscriptionRenewalService`: `src/Payment/SubscriptionRenewalService.php:17-23,91-111`.

Расхождение уже видно в коде: renewal и traffic принимают `mini_app_invoice_url` (`SubscriptionRenewalService.php:95-98`, `TrafficAddonService.php:98-101`), а device upgrade и catalog — нет (`DeviceUpgradeService.php:74-77`, `CatalogService.php:103-106`).

**Условия проявления:** Crypto Pay возвращает пригодный URL только в `mini_app_invoice_url`.

**Последствия:** renewal/traffic продолжают работать, а device upgrade/catalog ошибочно переходят в `failed` с «Платежная система не вернула ссылку».

**Безопасная проверка:** unit test с fake gateway response, содержащим только `invoice_id` и `mini_app_invoice_url`; внешнего API не требуется.

**Исправление:** вынести единый `PaymentInitiator`/value object для нормализации provider response и общего state transition; доменные сервисы должны формировать только назначение заказа.

**Regression test:** один provider-response contract test применяется ко всем типам заказов и всем допустимым URL-полям.

### CQSC-07 — VERSION продублирован в magic constants

**Классификация:** подтверждённый configuration drift.  
**Приоритет:** P2.

**Доказательство:** фактическая версия — `VERSION:1` (`0.3.42`), но исходящие заголовки содержат `0.3.18`, `0.3`, `0.1`:

- `src/Payment/SberUsdtPricingService.php:55` — `VPN-Cabinet/0.3.18`;
- `src/Vpn/SubscriptionService.php:262` — Key Preview `0.3.18`;
- `src/Vpn/SubscriptionService.php:357` — Diagnostics `0.3.18`;
- `src/Vpn/SubscriptionService.php:421` — строка без версии приложения;
- `src/Vpn/SubscriptionService.php:532` — fallback `VPN-Cabinet/0.1`;
- `src/Vpn/ThreeXUiClient.php:680` — `VPN-Cabinet/0.3`.

**Последствия:** логи upstream и диагностика показывают неверную версию; исправления User-Agent приходится синхронизировать вручную.

**Исправление:** один `AppVersion` reader с безопасным кэшированием `VERSION`; единая фабрика User-Agent с назначением запроса как suffix.

**Regression test:** все first-party User-Agent содержат текущее `VERSION`; source scan запрещает literal `VPN-Cabinet/0.` вне тестовых fixtures.

### CQSC-08 — генератор update ZIP не проверяет результат записи

**Классификация:** подтверждённый release-tooling defect.  
**Приоритет:** P2.

**Доказательство:** `bin/make-update.php:42-50` проверяет `ZipArchive::open()`, но игнорирует результаты `addFromString()`, каждого `addFile()` и `close()`, после чего всегда печатает путь как успешный результат.

**Условия проявления:** ошибка чтения исходного файла, место на диске закончилось, ZIP backend не смог записать entry/central directory.

**Последствия:** pipeline может принять неполный архив за готовый. Installer, вероятно, отклонит отсутствующий файл по hash manifest (`UpdateService::validateArchive()`, `src/Update/UpdateService.php:81-121`), но ошибка обнаружится слишком поздно.

**Безопасная проверка:** временный staging directory и fault injection/ограниченный filesystem adapter; затем повторно открыть ZIP и сверить точный set entries и SHA-256.

**Исправление:** проверять каждую операцию, закрытие и повторное чтение; писать во временный файл и атомарно переименовывать только после self-validation.

**Regression test:** unreadable source, write failure, missing entry и hash mismatch завершают команду ненулевым кодом и не оставляют финальный artifact.

## 5. Composer и PHP supply chain

### 5.1. Фактический состав

- `composer.json:1-24` содержит только platform requirements и PSR-4 namespace; сторонних Composer packages в `require`/`require-dev` нет.
- `composer.lock` отсутствует.
- Каталог `vendor/` отсутствует.
- Runtime не зависит от Composer autoloader: собственный PSR-4 loader реализован в `bootstrap.php:11-23`. Это подтверждает только техническую возможность запуска без Composer, заявленную в `README.md:43,71`; не подтверждает корректность всех функций.
- `ext-pdo_mysql` указан только в `suggest`, а CLI installer динамически требует его при `DB_CONNECTION=mysql`: `composer.json:16-18`, `bin/install.php:34-41`. Для SQLite `ext-pdo_sqlite` обязателен.

### 5.2. Оценка lock-файла

Отсутствие `composer.lock` здесь не создаёт обычный риск плавающих PHP libraries, потому что Composer libraries отсутствуют. Но lock/metadata всё равно могли бы фиксировать platform requirements и content hash. Главный практический дефект — не отсутствие lock как такового, а неполный список extensions (CQSC-01).

### 5.3. Не найдено

- `require-dev` с PHPUnit/PHPStan/Psalm;
- конфигурации PHPUnit, PHPStan, Psalm, PHP-CS-Fixer;
- CI workflow в поставленном checkout;
- SBOM/CycloneDX/SPDX manifest.

Это отсутствие tooling/доказательств, а не подтверждение низкого качества исполнения.

## 6. JavaScript, локальные библиотеки и CDN

### 6.1. Инвентарь

First-party JS:

- `public/assets/admin-ui.js`;
- `public/assets/bot-menu-editor.js`;
- `public/assets/plan-periods.js`;
- `public/assets/subscription.js`;
- `public/assets/tickets.js`.

Vendored assets:

| Asset | Локальное доказательство | SHA-256 | Лицензия/версия |
|---|---|---|---|
| QRCode JS | `public/assets/vendor/qrcode.min.js` | `c541ef06327885a8415bca8df6071e14189b4855336def4f36db54bde8484f36` | MIT-файл `public/assets/vendor/qrcode-LICENSE.txt:1-14`; точная upstream version/source URL в поставке не указаны |
| Phosphor icons | `public/assets/icons/Phosphor.woff2`, `phosphor.css` | font `c2ea45ea05ff5c7df1936770c104725f2a68f43fd343f35f3da23a30b27de32a`; CSS `873761b8711147dc516b6102936e9ad005f3a3015349efcde1a496f0326f1051` | MIT `public/assets/icons/LICENSE.txt:1-21`; UI query указывает `2.1.2` в `views/layouts/subscription.php:2` |
| Manrope | `public/assets/fonts/Manrope-Variable.ttf` | `d0639be45d0af36e798172419d7bd173c4bd4f29e2b76cbb69db1d11bf8b0a40` | отдельный license/provenance-файл рядом не найден; embedded font metadata не разбирался |

Тест фиксирует hash QRCode и наличие MIT license: `tests/run.php:2012-2018`.

### 6.2. Положительные свойства

- Все scripts/styles/fonts обслуживаются локально; внешние CDN imports не найдены.
- `package.json`, `node_modules/` и lock-файлы npm/yarn/pnpm/bun в поставке отсутствуют; vendored JS обновляется вне package-manager workflow.
- QRCode URL закреплён коротким hash query: `views/layouts/subscription.php:2`.
- Ticket UI создаёт DOM через `createElement` и кладёт сообщения в `textContent`, а не в HTML: `public/assets/tickets.js:42-74`.
- `plan-periods.js:13` использует `insertAdjacentHTML`, но источник — локальный `<template>`, а динамически подставляется только числовой index; пользовательский HTML в этой точке не доказан.

### 6.3. Проблемы сопровождаемости

- `public/assets/subscription.js:4-40` читает private/internal field `qr._oQRCode` на строке 15. Обновление библиотеки может сломать QR rendering даже при сохранении публичного `QRCode` API.
- Точная версия/источник QRCode и Manrope не зафиксированы в machine-readable inventory.
- `document.execCommand('copy')` используется только как fallback после Clipboard API: `public/assets/subscription.js:42-60`; это legacy API, поэтому fallback следует покрыть browser tests.

## 7. Update mechanism

### 7.1. Подтверждённые защитные меры

- Upload доступен owner и требует CSRF: `AdminController::uploadUpdate()`, `src/Http/AdminController.php:1753-1768`; route `public/index.php:236-237`.
- Проверяются upload error, размер и расширение `.zip`: `UpdateService::installUpload()`, `src/Update/UpdateService.php:20-41`.
- Проверяются product, semver-like version, min version, SHA-256 каждого файла и наличие миграций в manifest: `src/Update/UpdateService.php:43-65,81-121`.
- Path traversal и абсолютные пути блокируются; запрещены `.env`, `.git/`, `storage/`, `uploads/`, `vendor/`: `src/Update/UpdateService.php:17-18,214-236`.
- Файл сначала пишется во временное имя и затем переименовывается: `src/Update/UpdateService.php:150-161`.
- Update metadata и archive SHA-256 сохраняются в `app_updates`: `src/Update/UpdateService.php:53-66`, схема `database/schema.sql:647-661`.
- Миграции перечислены явно в `update.json`; формат описан в `docs/UPDATE_FORMAT.md:1-30`.

### 7.2. Потенциальные supply-chain риски — не подтверждённые уязвимости

#### PR-SC-01 — нет криптографического доказательства происхождения update

Manifest SHA-256 защищает файл только от рассинхронизации с manifest внутри того же ZIP. Код не проверяет detached signature, public key или доверенный release identity: `UpdateService::validateArchive()`, `src/Update/UpdateService.php:81-121`; генератор создаёт только JSON с hashes — `bin/make-update.php:39-50`; формат подписи отсутствует в `docs/UPDATE_FORMAT.md:1-30`.

**Условие риска:** owner получает вредоносный/подменённый ZIP и вручную загружает его либо скомпрометирован канал доставки релиза. Сам по себе внешний пользователь без owner-session загрузить пакет через этот маршрут не может.

**Hardening:** detached Ed25519 signature над каноническим manifest, встроенный набор доверенных release keys, versioned rotation/revocation procedure и отображение signer fingerprint до установки.

#### PR-SC-02 — лимит задан только для сжатого upload

`installUpload()` ограничивает `$_FILES['size']`, но `validateArchive()` не ограничивает число entries, суммарный uncompressed size или compression ratio: `src/Update/UpdateService.php:25-27,81-121`.

**Условие риска:** owner загружает специально подготовленный ZIP. Это hardening boundary для административного инструмента; удалённая эксплуатация не доказана.

**Hardening:** лимит entries, total uncompressed bytes, per-entry bytes и compression ratio до чтения entry целиком.

#### PR-SC-03 — staging generator не исключает symlink явно

`bin/make-update.php:23-35` обходит staging tree и принимает `isFile()`, но не имеет явной проверки `isLink()` и canonical path containment. Возможность чтения цели symlink зависит от PHP/filesystem semantics и в этом окружении runtime не проверена.

**Hardening:** отклонять links, сверять `realpath()` каждого файла с canonical staging root, создавать SBOM и artifact checksum рядом с ZIP.

### 7.3. Известное ограничение БД

Файловый rollback не оборачивает все migrations в гарантированно обратимую транзакцию: `src/Update/UpdateService.php:163-179`. README это прямо признаёт и требует отдельной копии SQLite: `README.md:183`. Это не скрытая уязвимость, но release process должен считать migrations forward-only и предусматривать ручной recovery.

Тесты updater покрывают только `prepareMigrationSql()` для повторных index/column: `tests/run.php:522-544`. Тестов `validateArchive`, unsafe paths, hashes, backup failure, restore failure и подписи в `tests/run.php` не найдено.

## 8. Сертификаты и TLS

В поставке найден один PEM: `resources/certs/russian-trusted-root-ca.pem`.

Результат безопасного локального разбора:

- subject/issuer: `C=RU, O=The Ministry of Digital Development and Communications, CN=Russian Trusted Root CA`;
- serial: `1000`;
- validity: 2022-03-01 21:04:15 GMT — 2032-02-27 21:04:15 GMT;
- certificate SHA-256 fingerprint: `D2:6D:2D:02:31:B7:C3:9F:92:CC:73:85:12:BA:54:10:35:19:E4:40:5D:68:B5:BD:70:3E:97:88:CA:8E:CF:31`;
- file SHA-256: `aa800ef345422d6158c6fafe1c06c429dbda21c3df4bb1ccb45a920ec1111399`.

Код сохраняет `CURLOPT_SSL_VERIFYPEER=true` и `VERIFYHOST=2` по умолчанию: `HttpClient::request()`, `src/Core/HttpClient.php:41-49`. Дополнительный CA применяется только для точного списка Sber hostnames и только при включённой TLS verification: `src/Core/HttpClient.php:60-64`. Redirects отключены: строка 44.

Не найдено теста fingerprint/expiry/hostname scope этого сертификата. Рекомендуется добавить rotation metadata, expiry alert и unit test, что CA не применяется к subdomain/look-alike hosts. Live TLS-проверка СберБанка не выполнялась.

## 9. Deprecated API, `@` и exception handling

### 9.1. Deprecated PHP API

Подтверждены `curl_close()` и `ReflectionMethod::setAccessible()` — CQSC-05. Поиск по известным PHP 8.5 candidates (`curl_share_close`, `finfo_close`, `imagedestroy`, старые mysqli aliases и др.) дополнительных совпадений не дал. Это не заменяет PHPStan/Psalm и запуск на PHP 8.5.

### 9.2. Error suppression `@`

В production PHP найдены suppressions вызовов:

| Вызов | Количество |
|---|---:|
| `@unlink` | 31 |
| `@file_get_contents` | 10 |
| `@file_put_contents` | 3 |
| `@chmod` | 3 |
| `@shell_exec` | 2 |
| `@stream_socket_client` | 1 |
| `@rmdir` | 1 |
| `@opcache_reset` | 1 |

Не каждый suppression является дефектом: cleanup `unlink`, optional cache invalidation и best-effort `opcache_reset` могут быть осознанными. Критичны места, где результат определяет корректность операции, но игнорируется: logger (`src/Core/Logger.php:33`), maintenance lock (`src/Update/UpdateService.php:148`) и часть installer permission changes (`src/Http/InstallerController.php:110-118`).

Рекомендация: заменить `@` на узкие helper-методы `bestEffort...`/`required...` с явной семантикой и логированием; обязательные операции должны завершаться ошибкой.

### 9.3. Exception handling

Положительно:

- global handler пишет generic HTTP response и не раскрывает trace пользователю: `bootstrap.php:33-56`;
- fatal errors также направляются в logger: `bootstrap.php:58-62`;
- updater использует `finally` для закрытия validation ZIP: `src/Update/UpdateService.php:87-121`;
- fallback discovery старых 3X-UI явно прокомментирован: `src/Vpn/ThreeXUiClient.php:670-673`.

Проблема не в массовом наличии пустых `catch`, а в молчаливом отказе самого logger и ложной уверенности rollback — CQSC-02/03.

## 10. Дублирование, dead code и weak abstractions

### 10.1. Подтверждённое дублирование

- Платёжная оркестрация: CQSC-06.
- Ticket message serialization и `wantsJson()` почти идентичны в:
  - `AdminController::serializeTicketMessages()/wantsJson()`, `src/Http/AdminController.php:2725-2742`;
  - `WebController::serializeMessages()/wantsJson()`, `src/Http/WebController.php:705-722`.

Рекомендуется общий response serializer/request negotiation helper с контрактными тестами.

### 10.2. Крупные классы и слабые границы

| Класс | Строк | Наблюдение |
|---|---:|---|
| `AdminController` | 2797 | HTTP, SQL, validation, orchestration, render и audit в одном классе |
| `BotService` | 1312 | state machine, payment flows, UI text и routing callback |
| `LegacyImportService` | 935 | parsing, mapping, reconciliation, persistence |
| `ThreeXUiClient` | 906 | discovery, auth modes, transport и API compatibility |
| `WebController` | 723 | несколько пользовательских flows и presentation assembly |

Размер не доказывает баг, но увеличивает change surface и затрудняет изолированные тесты. Конструкторы часто создают concrete dependencies по умолчанию, например `AdminController` (`src/Http/AdminController.php:47-64`) и четыре payment services, что требует специальных fake subclasses или глобальной БД.

Рекомендуемая последовательность рефакторинга: сначала `PaymentInitiator`, затем ticket serializer/request negotiation, затем use-case handlers из `AdminController`; не делать механическое дробление без behavioural tests.

### 10.3. Dead code

Подтверждён только dead schema artifact `user_vpn_settings` — CQSC-04. Статический поиск не выявил очевидно неиспользуемых classes/private methods, но отсутствие PHPStan/Psalm и динамическая маршрутизация не позволяют доказать отсутствие dead PHP code.

## 11. Insecure defaults и hardening

### 11.1. Не являются подтверждёнными проблемами

- `APP_DEBUG=false`, production mode — безопасные defaults: `.env.example:2-4`, `config/app.php:9-11`.
- `config/app.php:12-15` имеет fallback `http://localhost`, но web installer требует HTTPS без path (`InstallerController::normalizeUrl()`, `src/Http/InstallerController.php:163-179`), а CLI installer требует реальные HTTPS URLs (`bin/install.php:48-68`). Поэтому production-insecure default через штатную установку не подтверждён.
- TLS verification 3X-UI включён в UI по умолчанию: `views/admin/nodes/form.php:49`; README предупреждает не отключать его: `README.md:146`.

### 11.2. Hardening-рекомендации

1. `AdminController::saveNode()` принимает любой URL, прошедший `FILTER_VALIDATE_URL`, включая `http://`: `src/Http/AdminController.php:472-488`. Требовать HTTPS по умолчанию; для локальной сети — отдельный явный override с предупреждением и audit event.
2. Проверять успешность `chmod` `.env`/DB после установки, а не подавлять ошибку (`src/Http/InstallerController.php:110-118`).
3. Добавить upper CI target PHP и формализовать поддерживаемый диапазон; `>=8.2` без CI на newest minor слишком широк.
4. Добавить artifact inventory: versions, upstream URLs, licenses, SHA-256, date imported, owner.
5. Добавить SBOM и release provenance/signature для update ZIP.
6. Добавить health-check storage permissions, certificate expiry и maintenance lock.

## 12. README, schema, migrations и code — рассинхронизация

| Заявление/объект | README/schema | Кодовое доказательство | Итог |
|---|---|---|---|
| `fileinfo` обязателен | `README.md:52-54,71-73` | используется `BroadcastService.php:381`, но пропущен `composer.json:6-14`, installers `InstallerController.php:182-191`, `bin/install.php:34-41` | **рассинхронизация, CQSC-01** |
| Composer не нужен runtime | `README.md:43,71` | собственный autoloader `bootstrap.php:13-23`, сторонних Composer packages нет | подтверждено для autoload текущего кода |
| ZIP: manifest/SHA/backup/rollback | `README.md:40`, UI `views/admin/updates.php:15` | hashes/path checks есть `UpdateService.php:81-121,214-236`; backup/restore results не проверяются `124-212` | частично подтверждено; rollback overclaim, CQSC-02 |
| Файловый rollback не откатывает DB | `README.md:183` | migrations исполняются после записи файлов `UpdateService.php:163-179` | согласовано |
| Локальный QR без CDN | `README.md:36` | локальные scripts `views/layouts/subscription.php:2`; pinned hash test `tests/run.php:2012-2018` | подтверждено |
| MySQL/SQLite current schema | два schema-файла | 62 одинаковых имени tables; SQLite schema+seed выполнены локально | table/column name parity подтверждён статически; типы dialect-specific |
| `user_vpn_settings` | есть только migration 0.3.4 | runtime использует `vpn_node_settings`, clean schema содержит только её | **рассинхронизация, CQSC-04** |
| Бренд DNS | README `README.md:1-3`, default `config/app.php:9`, web installer `InstallerController.php:127` | `.env.example:1` всё ещё `APP_NAME="VPN Cabinet"` | документационный/config drift низкого риска |

Проверка migrations также показала: все `ALTER TABLE ... ADD COLUMN` из поставленных migrations присутствуют в обеих текущих схемах; кроме `user_vpn_settings`, созданные миграциями актуальные таблицы folded в clean schema. Максимальная версия имени migration — 0.3.40 при app version 0.3.42; само по себе это не дефект, если 0.3.41/0.3.42 не меняли DDL.

## 13. Отсутствие информации

1. Нет PHP runtime: отсутствует доказательство `php -l` и прохождения `tests/run.php`.
2. Нет Composer runtime/network check: CVE audit platform/runtime packages не выполнялся. В проекте нет Composer libraries, но версии системных PHP extensions неизвестны.
3. Нет Node/browser runtime: JS syntax, compatibility и DOM flows не исполнены.
4. Нет MySQL/MariaDB: MySQL DDL/migrations не выполнены на реальном dialect/server version.
5. Checkout не содержит доступной истории релизных commits/tags; provenance файлов и связь архива с доверенным commit не установлены.
6. Не предоставлены официальный SBOM, список upstream source URLs/versions для vendored assets, процедура обновления CA и release signing policy.
7. Не проверялись aaPanel/Nginx filesystem permissions, OPcache, cron и production logs.
8. Не выполнялись внешние запросы к Telegram, Crypto Pay, ЮKassa, Sber или 3X-UI; совместимость с их текущими API этим отчётом не подтверждена.

## 14. Приоритетный план исправлений

1. **До следующего релиза:** CQSC-01 — общий preflight + `ext-fileinfo`.
2. **До следующего update package:** CQSC-02 и CQSC-08 — fail-closed backup/restore и self-validating artifact builder.
3. **В CI:** установить PHP 8.2 и 8.5, выполнить `php -l` для всех 115 файлов, затем `php tests/run.php` с `E_ALL`; добавить MySQL job.
4. **Следом:** CQSC-06 — единая payment initiation abstraction и contract tests.
5. **Сопровождаемость:** CQSC-03/05/07, schema convergence test и SBOM/provenance.
6. **Supply-chain hardening:** подписанные update manifests, limits распаковки, release key rotation.

## 15. Передать следующему этапу

- Проверить полным config/security этапом возможность сохранения `http://` для 3X-UI node (`AdminController::saveNode()`, `src/Http/AdminController.php:472-488`) с учётом допустимых локальных topology; здесь это оставлено hardening-рекомендацией, а не уязвимостью.
- После появления локального PHP выполнить отложенные обязательные проверки: 115 × `php -l`, `tests/run.php`, PHP 8.5 deprecation run. До этого нельзя утверждать, что код и тесты проходят.
- На release/process этапе установить доверенную модель происхождения update ZIP и проверить, не была ли эта тема уже полностью покрыта отдельным security finding; в текущем отчёте она оставлена потенциальным риском без нового vulnerability ID.
