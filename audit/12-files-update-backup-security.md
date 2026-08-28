# Аудит операций с файлами, обновлений, резервных копий и legacy-import

Дата: 2026-08-26  
Проверяемая версия: `0.3.42` (`VERSION`)  
Проект: `/Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42`  
Метод: статический анализ кода и конфигурации, безопасные локальные read-only проверки. Production-код не изменялся, внешние серверы не проверялись.

## 1. Границы и достоверность

Проверены только заявленные области:

- `src/Update/UpdateService.php`;
- `src/Backup/BackupService.php`;
- `src/Import/LegacyImportService.php`;
- загрузка медиа рассылок/новостей: `src/Domain/BroadcastService.php`, `src/Http/AdminController.php`, `src/Http/WebController.php`, соответствующие маршруты и UI;
- `bin/make-update.php`;
- `bin/decrypt-backup.php`;
- связанные маршруты, таблицы БД, installer/storage permissions и тесты.

Предыдущие отчёты из `/audit/` не читались. README не использовался как доказательство реализации. На момент проверки `audit/12-files-update-backup-security.md` отсутствовал.

Checkout не привязан к доступному Git-коммиту: корень workspace имеет ветку без коммитов, а каталог проекта является untracked. Для воспроизводимости ключевые SHA-256:

| Файл | SHA-256 |
|---|---|
| `src/Update/UpdateService.php` | `30463b3bc4db9e02916b91984b04e45600ed68babc331cf3ee89946d2b84833b` |
| `src/Backup/BackupService.php` | `e39c2f822639c5bab82053e2ffd73fee497f80262be206ed5fbfc1b17432c726` |
| `src/Import/LegacyImportService.php` | `e4e726d8efc484fb0af5ea43c9889092cbd3e1db053c46ef89af6a77b9b9b7e3` |
| `src/Domain/BroadcastService.php` | `78d6a66d89f013d963bdebbd15855e0a8ce7e10f34520f5d530352591989a46c` |
| `bin/make-update.php` | `4d728118af0265ddc696a0f921dba41fd847791c8b332e46a2a8b3b984c8f0b2` |
| `bin/decrypt-backup.php` | `c5556c7a44bab19d167c222d587c81b28c33bb3709604751df664354cea0a930` |

### Ограничение runtime-проверки

PHP CLI недоступен: `zsh:1: command not found: php`. Поэтому `tests/run.php`, реальные вызовы `ZipArchive`, PDO SQLite, AES-GCM round-trip, HTTP upload и конкурентные запросы в этой среде не запускались. Доступны `unzip`, `zipinfo`, `sqlite3` и `file`, но они не заменяют исполнение PHP-кода проекта. Все выводы ниже, помеченные как подтверждённые, имеют прямой достижимый data flow в коде; поведение под конкретными `memory_limit`, umask, libzip и SQLite вынесено в ограничения или безопасные regression tests.

## 2. Итог

Обнаружено 10 подтверждённых проблем безопасности/целостности:

| ID | Severity | Кратко |
|---|---|---|
| FUB-01 | High | Update проверяет самозаявленные SHA-256, но не криптографическую подлинность издателя |
| FUB-02 | Medium | Update ZIP не имеет лимитов распакованного объёма, количества записей и коэффициента сжатия |
| FUB-03 | Medium | Rollback обновления откатывает файлы, но не уже выполненные SQL-миграции |
| FUB-04 | Medium | `maintenance.lock` не является mutex; параллельные update/admin операции не исключены |
| FUB-05 | Medium | Незашифрованный settings-backup экспортирует действующие промокоды и может уйти в Telegram |
| FUB-06 | Low | Неудачное удаление backup/import-файла скрывается, а запись помечается удалённой/очищенной |
| FUB-07 | Medium | Legacy SQLite обрабатывается через неограниченные `fetchAll()` и CPU-тяжёлые запросы |
| FUB-08 | Medium | `make-update.php` следует файловым symlink и может включить данные вне source tree |
| FUB-09 | Low | `decrypt-backup.php` не скрывает пароль в интерактивном терминале |
| FUB-10 | Medium | News uploads не имеют общей квоты/retention и позволяют content-admin исчерпать диск |

Не подтверждены как уязвимости: классический Zip Slip, загрузка исполняемого PHP через news/import, SVG upload, path traversal через исходное имя upload, прямой overwrite по пользовательскому имени. Эти классы разобраны ниже с положительными контролями и остаточными рисками.

## 3. Карта входных точек и данных

| Операция | Маршрут/CLI | Авторизация/UI | Сервис | Хранилище/БД |
|---|---|---|---|---|
| Установка update | `POST /admin/updates` — `public/index.php:236-237` | owner + CSRF — `AdminController::uploadUpdate()`, `src/Http/AdminController.php:1753-1763`; форма — `views/admin/updates.php:5-10` | `UpdateService::installUpload()` | `storage/updates`, `storage/backups`, `storage/maintenance.lock`; `app_updates` — `database/schema.sql:647-660` |
| Полный backup | `POST /admin/backups/full` — `public/index.php:238-241` | owner + CSRF — `AdminController::createFullBackup()`, `1841-1853`; UI — `views/admin/backups.php:43-50` | `BackupService::createFull()` | `storage/backups/system`; `backup_records` — `database/schema.sql:848-864` |
| Settings backup/download/send | `POST /admin/backups/settings/download`, `/test-telegram`, `/{id}/send`; `public/index.php:241-244` | owner + CSRF для создающих/отправляющих операций — `AdminController.php:1860-1903` | `BackupService::createSettings()`, `send()` | `storage/backups/system`, Telegram, `backup_records` |
| Legacy upload/analyze/import | `POST /admin/backups/imports/analyze`, `/{id}/recheck`, `/{id}` — `public/index.php:245-247` | owner + CSRF — `AdminController.php:1906-1962`; UI — `views/admin/backups.php:85-98,125-147` | `LegacyImportService` | `storage/imports`; `legacy_imports`, `legacy_import_users`, `legacy_referral_accruals` — `database/schema.sql:866-915` |
| News media upload | `POST /admin/broadcasts` — `public/index.php:216-217` | authenticated admin с секцией `content` через gate `public/index.php:81-105`; CSRF — `AdminController::createBroadcast()`, `1490-1544`; UI — `views/admin/broadcasts.php:20-60` | `BroadcastService::createAndQueue()/storeMedia()` | `storage/news`; `broadcasts.media_*` — `database/schema.sql:601-628` |
| News media read | `GET /news/media/{filename}` — `public/index.php:121` | публичный bearer URL; проверки имени внутри `WebController::newsMedia()` | `WebController::newsMedia()` | `storage/news` |
| Build update | `php bin/make-update.php ...` | локальный CLI, отдельного ключа/роли нет | procedural CLI | произвольный output ZIP |
| Decrypt backup | `php bin/decrypt-backup.php ...` | локальный CLI, пароль из stdin | `BackupService::decryptPayload()` | заданный оператором output path |

## 4. Подтверждённые проблемы

### FUB-01 — отсутствует криптографическая аутентификация update-пакета

- **Severity:** High
- **CWE:** CWE-345 — Insufficient Verification of Data Authenticity; также релевантен CWE-494
- **OWASP:** A08:2021 Software and Data Integrity Failures
- **Затронутые файлы:** `src/Update/UpdateService.php`, `bin/make-update.php`, `src/Http/AdminController.php`, `database/schema.sql`
- **Условия эксплуатации:** владелец должен загрузить подменённый или созданный атакующим ZIP. Удалённый неаутентифицированный upload по найденному коду невозможен: маршрут требует owner и CSRF. Реалистичный boundary — подмена канала поставки/архива или social engineering владельца.
- **Последствия:** запись произвольных файлов проекта, включая PHP под `public/` или `src/`; выполнение произвольного SQL с правами DB-пользователя приложения; захват приложения, кража/изменение данных, удаление таблиц.

**Доказательство из кода**

1. `UpdateService::validateArchive()` принимает `product`, синтаксическую `version`, список `files` и SHA-256, находящийся в том же недоверенном `update.json`: `src/Update/UpdateService.php:88-118`.
2. Хэш подтверждает лишь согласованность файла с манифестом, который атакующий может пересчитать сам: `102-110`.
3. Нет проверки detached/embedded signature, `key_id`, сертификата или pinned public key. В `app_updates` сохраняются только `archive_sha256` и JSON manifest: `src/Update/UpdateService.php:53-65`, `database/schema.sql:647-660`.
4. После такой проверки содержимое записывается в `BASE_PATH/<manifest path>`: `UpdateService::installArchive()`, `150-161`.
5. Файлы из `migrations` передаются в `PDO::exec()` без SQL policy: `163-171`.
6. `bin/make-update.php:24-50` создаёт manifest и ZIP, но не подписывает их. Запустить builder может любой локальный пользователь, имеющий PHP и доступ к файлам; секрет signing key не требуется.
7. Ограничение owner + CSRF присутствует: `AdminController::uploadUpdate()`, `1753-1763`. Оно защищает upload endpoint, но не подтверждает происхождение поставляемого кода.

**Безопасная проверка**

Только на одноразовой локальной копии: создать пакет с безвредным `public/update-auth-probe.txt` и миграцией, создающей таблицу `audit_update_auth_probe`; положить собственные SHA-256 в manifest. Текущий `validateArchive()` не потребует никакой подписи. Не использовать PHP payload и не запускать против production.

**Исправление**

- Подписывать каноническое представление manifest плюс digest всего архива Ed25519-ключом издателя.
- Хранить pinned public key вне обновляемых путей; manifest должен содержать `key_id`, алгоритм и подпись, но не доверенный ключ.
- Проверять подпись до записи DB record, создания backup и чтения migration SQL.
- Определить процедуру rotation/revocation ключей и offline signing в release pipeline.
- SHA-256 файлов оставить как контроль целостности после проверки подписи.

**Regression test**

1. Пакет без подписи отклоняется.
2. Пакет с self-signed/неизвестным ключом отклоняется.
3. Изменение manifest, файла, migration или ZIP после подписи отклоняется.
4. Валидная подпись доверенного активного `key_id` принимается.
5. Отозванный ключ отклоняется; до отказа ни файл, ни SQL, ни `maintenance.lock` не изменяются.

### FUB-02 — decompression bomb/resource exhaustion через update ZIP и orphaned archives

- **Severity:** Medium
- **CWE:** CWE-409 — Improper Handling of Highly Compressed Data; CWE-400 — Uncontrolled Resource Consumption
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Update/UpdateService.php`, `config/app.php`
- **Условия эксплуатации:** owner загружает специально сжатый/подменённый ZIP до 50 МБ. Наиболее реалистично как часть атаки на update supply chain, описанной в FUB-01.
- **Последствия:** исчерпание PHP memory, CPU, request timeout или диска; частичная недоступность панели. Невалидные ZIP после перемещения также остаются в `storage/updates` без DB record/retention.

**Доказательство из кода**

- Контролируется только сжатый upload size: `UpdateService::installUpload()`, `25-27`; default 50 МБ — `config/app.php:82-84`.
- `update.json` полностью распаковывается в память через `getFromName()`: `UpdateService.php:88-92`.
- Каждый manifest file полностью распаковывается в память при валидации: `102-109`, затем ещё раз при установке: `150-158`; migration снова читается целиком: `163-170`.
- Нет preflight по `ZipArchive::statIndex()`, `size`, `comp_size`, суммарному uncompressed size, коэффициенту сжатия, количеству записей или размеру manifest.
- Archive перемещается в `storage/updates` до валидации (`34-43`), но при исключении `validateArchive()` не удаляется. Общая retention/quota для `storage/updates` отсутствует.

**Безопасная проверка**

После добавления конфигурируемых малых test limits создать локальный ZIP с несколькими небольшими highly-compressible entries, превышающими именно test uncompressed/ratio limit. Проверить отказ на preflight до `getFromName()` и отсутствие сохранённого файла. Не генерировать архив, способный исчерпать реальную память/диск.

**Исправление**

- До распаковки перечислить все entries и ограничить: count, manifest bytes, per-entry uncompressed bytes, total uncompressed bytes и compression ratio.
- Отклонять encrypted entries, duplicate names и неподдерживаемые compression methods.
- Хэшировать/копировать payload потоково, не через одну PHP string.
- Удалять upload в `catch/finally`, если он не зарегистрирован как установленный артефакт; добавить age/count/bytes quota для retained update packages.
- Проверять свободное место с безопасным reserve до backup/install.

**Regression test**

Параметризованные тесты должны отвергать: oversized manifest, слишком много entries, per-file overflow, total overflow, ratio overflow, duplicate names; после каждого отказа `storage/updates` и `app_updates` остаются без нового orphan.

### FUB-03 — rollback файлов не откатывает выполненные SQL-миграции

- **Severity:** Medium
- **CWE:** CWE-703 — Improper Check or Handling of Exceptional Conditions
- **OWASP:** A08:2021 Software and Data Integrity Failures
- **Затронутые файлы:** `src/Update/UpdateService.php`
- **Условия эксплуатации:** пакет содержит минимум две migration/операции; ранняя SQL-команда успешно меняет schema/data, последующая команда выбрасывает исключение. Это возможно и для ошибочного легитимного update, и для вредоносного пакета.
- **Последствия:** код возвращается к старой версии, а БД остаётся частично новой; потеря/повреждение данных, несовместимая схема, длительный outage. Для MySQL DDL обычная транзакция сама по себе не гарантирует rollback из-за implicit commit.

**Доказательство из кода**

- Перед update архивируются только файлы из manifest и список новых файлов: `UpdateService::installArchive()`, `124-141`.
- SQL запускается последовательно через `Database::connection()->exec($sql)`: `163-171`; DB snapshot/restore или down migration нет.
- В `catch` вызывается только `restoreBackup($backupPath)`: `173-179`.
- `restoreBackup()` восстанавливает/удаляет только filesystem entries: `186-212`.
- Дополнительно не проверяются результаты `ZipArchive::addFile()/close()` при создании rollback archive (`127-141`) и `file_put_contents()` при восстановлении (`203-210`), поэтому сообщение «файлы восстановлены» также не является гарантией полного rollback.

**Безопасная проверка**

На временной SQLite/MySQL базе и копии tree: migration 1 создаёт probe table/row, migration 2 содержит намеренно неверный SQL. После отказа проверить одновременно содержимое файлов, `VERSION`, probe schema/data, update status и lock. Не запускать на рабочей БД.

**Исправление**

- До update создавать проверяемый DB backup/snapshot и фиксировать recovery metadata.
- Разделить preflight, filesystem switch и migration; использовать transaction только там, где конкретный DB/DDL действительно поддерживает rollback.
- Для MySQL требовать repeat-safe forward migrations и проверенную restore/PITR либо явные compensating/down steps.
- Проверять успешность создания и чтения rollback archive; восстанавливать файлы атомарно и проверять каждый write.
- Не сообщать об успешном rollback, пока не подтверждены filesystem и DB invariants.

**Regression test**

Для SQLite и MySQL: успешная первая и падающая вторая migration должны полностью вернуть исходные file hashes и DB state либо перевести update в отдельное состояние `manual_recovery_required` с сохранённым lock и доказанным recovery artifact; ложный `rolled_back` запрещён.

### FUB-04 — maintenance marker не исключает параллельные update/admin операции

- **Severity:** Medium
- **CWE:** CWE-362 — Concurrent Execution using Shared Resource with Improper Synchronization
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Update/UpdateService.php`, `public/index.php`
- **Условия эксплуатации:** два owner update запускаются конкурентно либо другой admin/CLI cron меняет данные во время update. Также возможен отказ создания marker или аварийное завершение процесса.
- **Последствия:** interleaved file writes/migrations/rollback, потеря более нового файла, повреждение schema/data, stale lock с бессрочным 503 для пользователей.

**Доказательство из кода**

- `file_put_contents(storage/maintenance.lock, ..., LOCK_EX)` удерживает lock только на время одной короткой записи; возвращаемое значение подавлено и не проверяется: `UpdateService.php:148`.
- Эксклюзивного долгоживущего `flock()` вокруг validate/install/rollback нет.
- `public/index.php:54-58` блокирует только запросы, путь которых не начинается с `/admin`; второй update и другие admin mutations проходят.
- CLI cron не проходит через `public/index.php`; его собственный `cron.lock` (`bin/cron.php:22-47`) не разделяется с updater.
- Marker удаляется через подавленный `unlink()` (`UpdateService.php:178,182`). При SIGKILL/power loss код очистки не выполнится.

**Безопасная проверка**

В локальном harness поставить barrier перед первым file rename и одновременно запустить два update. Ожидаемое безопасное поведение после исправления: ровно один получает lock, второй завершает работу как `busy` до любых изменений. Отдельно симулировать невозможность создать marker и stale lock.

**Исправление**

- Ввести отдельный `storage/update.lock`, открыть `fopen('c+')` и удерживать `flock(LOCK_EX|LOCK_NB)` до полного commit/rollback.
- Ошибку создания/записи maintenance state считать фатальной до установки.
- Заблокировать все mutating admin routes и согласовать CLI cron с тем же update lock.
- Хранить structured state (`update_id`, pid, started_at, phase), предусмотреть owner-only recovery stale lock после проверки процесса и состояния БД.

**Regression test**

Конкурентные update/update, update/admin-write и update/cron тесты; невозможность создать lock; аварийное завершение на каждой фазе; автоматический запрос не должен удалить lock другого update.

### FUB-05 — settings-backup раскрывает bearer-промокоды

- **Severity:** Medium
- **CWE:** CWE-200 — Exposure of Sensitive Information to an Unauthorized Actor; CWE-312 — Cleartext Storage of Sensitive Information
- **OWASP:** A02:2021 Cryptographic Failures
- **Затронутые файлы:** `src/Backup/BackupService.php`, `src/Domain/PromoCodeService.php`, `src/Http/AdminController.php`, `views/admin/backups.php`
- **Условия эксплуатации:** третье лицо получает settings ZIP — например, Telegram chat указан ошибочно, Telegram-аккаунт/чат скомпрометирован, файл скопирован из локального storage или передан как «безопасный». Сам endpoint owner-only и защищён CSRF.
- **Последствия:** раскрытые активные коды позволяют аутентифицированному пользователю бесплатно создать или продлить VPN-подписку в пределах `max_uses`/expiry; финансовый ущерб и несанкционированный доступ к услуге.

**Доказательство из кода**

- `BackupService::SAFE_TABLES` экспортирует `promo_codes.code`, plan, duration, max uses, active и expiry: `src/Backup/BackupService.php:24-40`.
- `createSettings()` создаёт обычный, не зашифрованный ZIP и при этом объявляет `contains_secrets=false`: `98-137`, особенно `115-130`.
- UI называет архив вариантом без паролей/API-ключей и Telegram test — «без секретов»: `views/admin/backups.php:51-59`.
- `AdminController::testBackupTelegram()` создаёт этот settings ZIP и отправляет его: `src/Http/AdminController.php:1860-1868`.
- `PromoCodeService::preview()/redeem()` ищет строку по `c.code=?` и создаёт/продлевает подписку: `src/Domain/PromoCodeService.php:78-100,103-190`. Код — bearer capability, а не публичная настройка.
- Имеющийся happy-path test проверяет отсутствие integration secret и таблиц users/orders, но не отсутствие `promo_codes.code`: `tests/run.php:2122-2147`.

**Безопасная проверка**

На локальной тестовой БД создать активный код `AUDIT-NOT-A-REAL-CODE`, создать settings backup и проверить `tables/promo_codes.json`. Не отправлять файл в реальный Telegram и удалить probe.

**Исправление**

- Исключить `promo_codes` из незашифрованного settings export либо экспортировать только неактивную агрегированную конфигурацию без `code`.
- Если коды необходимы для восстановления, считать архив secret-bearing, шифровать тем же или отдельным ключом и убрать формулировку `contains_secrets=false`.
- Для уже отправленных settings ZIP считать содержащиеся активные коды раскрытыми: отозвать/перевыпустить по принятой процедуре.

**Regression test**

Создать активные, истёкшие и использованные promo codes; распаковать settings backup и рекурсивно убедиться, что ни одно значение `code` не встречается. Manifest/UI должны правдиво отражать наличие или отсутствие секретов.

### FUB-06 — ошибки удаления скрывают оставшиеся backup/import-файлы

- **Severity:** Low
- **CWE:** CWE-459 — Incomplete Cleanup
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Backup/BackupService.php`, `src/Import/LegacyImportService.php`
- **Условия эксплуатации:** `unlink()` возвращает false из-за permissions, read-only filesystem, I/O error или иного локального состояния.
- **Последствия:** backup либо plaintext legacy SQLite остаётся на диске дольше заявленного, но DB перестаёт хранить путь; последующая штатная cleanup уже не найдёт orphan. Это увеличивает последствия локального filesystem compromise и мешает доказать retention.

**Доказательство из кода**

- `BackupService::cleanupRetention()` увеличивает счётчик только при успешном unlink, но независимо от результата выставляет `status="deleted", storage_path=NULL`: `src/Backup/BackupService.php:222-237`.
- `LegacyImportService::removeStagedFiles()` подавляет все ошибки удаления: `src/Import/LegacyImportService.php:919-926`.
- После вызова cleanup import без проверки обнуляет пути: `LegacyImportService::import()`, `406-407`; при успешном restage старые пути также удаляются best-effort: `738-751`.

**Безопасная проверка**

Через injectable filesystem adapter заставить `unlink` вернуть false. Физический probe-файл должен остаться зарегистрированным со статусом `delete_failed` и доступным для повторной cleanup; текущий код потеряет связь.

**Исправление**

- Не обнулять path и не ставить `deleted`, пока `unlink` не подтвердил успех либо файл доказанно отсутствует.
- Записывать `delete_failed`, error, attempts и повторять cleanup.
- Добавить безопасный orphan scan только внутри canonical storage roots; не удалять неизвестные файлы автоматически без сверки DB/формата.

**Regression test**

Успешный unlink, уже отсутствующий файл и принудительный failure должны давать три различимых состояния. После восстановления permissions retry обязан удалить тот же файл и только затем очистить path.

### FUB-07 — resource exhaustion через валидную legacy SQLite

- **Severity:** Medium
- **CWE:** CWE-400 — Uncontrolled Resource Consumption
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Import/LegacyImportService.php`
- **Условия эксплуатации:** owner загружает специально подготовленную или просто чрезмерно большую legacy DB. Наиболее реалистичен подменённый migration archive; endpoint owner-only + CSRF.
- **Последствия:** PHP OOM, длительный DB/CPU lock, request timeout, временная недоступность; повторные analyzed/failed imports занимают storage.

**Доказательство из кода**

- Сжатый upload ограничен 100 МБ, извлечённая DB — 250 МБ: `LegacyImportService.php:20-22,638-650,759-805`.
- `PRAGMA quick_check`, несколько полных `COUNT/SUM/datetime` scans выполняются без time/progress budget: `808-849`.
- Все users загружаются в память до проверки count: `152-155`. Размер отдельных text/blob fields не ограничен до `fetchAll()`.
- `partner_accruals` вообще не имеет row limit и целиком загружается через `fetchAll()`: `310-375`.
- Preview также загружает до 50 000 полных строк одним `fetchAll()`: `80-112`.
- `PRAGMA query_only=ON` (`852-863`) защищает целевую legacy DB от SQL-записи, но не ограничивает CPU/memory.

**Безопасная проверка**

В test profile установить малые row/byte/time limits и создать небольшую SQLite с числом accruals/размером поля чуть выше тестового порога. Проверить управляемый отказ до `fetchAll()`; не пытаться реально вызвать OOM.

**Исправление**

- В preflight посчитать rows всех читаемых таблиц и максимальные/суммарные длины обрабатываемых полей; лимитировать users и accruals отдельно.
- Итерировать `fetch()` страницами, не `fetchAll()`; не хранить весь source dataset и mapping без необходимости.
- Настроить wall-clock/cancellation budget через доступный SQLite progress handler/worker isolation; выполнять import job вне HTTP request с memory/time limits.
- Снизить/конфигурировать DB limit относительно PHP `memory_limit`, добавить storage quota и retention для abandoned imports.

**Regression test**

Граничные tests для user rows, accrual rows, cell bytes, total logical bytes и query time; на превышении целевая БД и balances/subscriptions не меняются, staged files очищаются либо остаются явно зарегистрированы для cleanup.

### FUB-08 — update builder следует symlink вне source tree

- **Severity:** Medium
- **CWE:** CWE-59 — Improper Link Resolution Before File Access
- **OWASP:** A01:2021 Broken Access Control
- **Затронутый файл:** `bin/make-update.php`
- **Условия эксплуатации:** в переданном source directory присутствует symlink с допустимым относительным именем, указывающий на читаемый файл вне tree. Это возможно в скомпрометированном checkout/build workspace или по ошибке release engineer.
- **Последствия:** локальный secret/config может быть прочитан, захэширован и включён в распространяемый update под именем symlink; возможна непреднамеренная поставка чужого содержимого.

**Доказательство из кода**

- Builder обходит `RecursiveDirectoryIterator` и проверяет только `$file->isFile()`: `bin/make-update.php:23-28`.
- `$file->isLink()` не проверяется, canonical realpath каждого entry не сравнивается с source root.
- `hash_file($file->getPathname())` и `ZipArchive::addFile($sourceDirectory.'/'.$relative, ...)` следуют файловому symlink: `30-35,47-49`.
- Фильтр основан на имени внутри tree (`.env`, `storage/`, `.git/`), поэтому symlink `config/release.php -> /path/to/secret` его обходит: `31-33`.
- В текущем checkout symlink не обнаружены (`find ... -type l` вернул пустой результат); уязвим именно builder при иных входных данных.

**Безопасная проверка**

Когда PHP CLI доступен, создать временный source tree и symlink на безвредный временный файл `AUDIT-SYMLINK-PROBE`; запустить builder и проверить ZIP. Не использовать реальные `.env`/ключи.

**Исправление**

- Явно отвергать `isLink()` для файлов и каталогов.
- Для каждого entry требовать успешный `realpath()` и boundary `realpath === root || starts_with(root + separator)`.
- Открывать файл безопасно после проверки, хэшировать именно прочитанные bytes и добавлять эти же bytes; избегать TOCTOU между `hash_file` и deferred `addFile`.
- Проверять return каждого `addFile/addFromString/close` и после сборки повторно сверять manifest с ZIP.

**Regression test**

Symlink на файл и каталог вне/внутри tree, broken symlink и подмена файла между hash/add должны приводить к отказу; обычный tree остаётся воспроизводимым.

### FUB-09 — пароль decrypt CLI вводится с включённым terminal echo

- **Severity:** Low
- **CWE:** CWE-522 — Insufficiently Protected Credentials
- **OWASP:** A02:2021 Cryptographic Failures
- **Затронутый файл:** `bin/decrypt-backup.php`
- **Условия эксплуатации:** оператор вводит пароль интерактивно в обычном TTY с включённым echo; экран/terminal recording виден третьему лицу.
- **Последствия:** раскрытие backup password и последующая расшифровка доступных архивов.

**Доказательство из кода**

- CLI правильно не принимает пароль argv, но печатает prompt и читает обычным `fgets(STDIN)`: `bin/decrypt-backup.php:20-23`.
- Код не переводит TTY в no-echo и не восстанавливает режим в `finally`.

**Безопасная проверка**

На локальном PTY ввести безвредный probe password и наблюдать, отображаются ли символы. Не использовать настоящий backup password и не сохранять запись терминала.

**Исправление**

Использовать скрытый TTY prompt (`stty -echo` с обязательным restore в `finally` либо проверенную cross-platform библиотеку). Для automation поддержать отдельный защищённый file descriptor; не argv и не логируемую env по умолчанию.

**Regression test**

PTY test подтверждает отсутствие отображения пароля и восстановление echo после success, wrong password, exception и interrupt.

### FUB-10 — неограниченное накопление news media

- **Severity:** Medium
- **CWE:** CWE-400 — Uncontrolled Resource Consumption
- **OWASP:** A04:2021 Insecure Design
- **Затронутые файлы:** `src/Domain/BroadcastService.php`, `src/Backup/BackupService.php`, `src/Http/AdminController.php`, `public/index.php`
- **Условия эксплуатации:** скомпрометированный или злоупотребляющий admin с правом секции `content` многократно создаёт broadcasts с media. Owner не требуется; CSRF и admin auth присутствуют.
- **Последствия:** исчерпание диска; рост времени/размера каждого полного backup, поскольку все news files повторно включаются; outage записи DB/log/update/backup.

**Доказательство из кода**

- Одна загрузка ограничена 10 МБ для image и 50 МБ для MP4: `BroadcastService::storeMedia()`, `381-395`.
- Файл сохраняется в `storage/news` и связывается с новой строкой `broadcasts`: `396-405`, `createAndQueue()` `80-108`.
- Удаление файла есть только при ошибке создания (`74-77,109-113`). Retention, per-admin/global byte quota и delete route для broadcasts/news в `public/index.php` отсутствуют.
- Полный backup рекурсивно добавляет каждый файл `storage/news`: `BackupService::createInnerArchive()`, `294-304`.
- Маршрут создания broadcast требует authenticated admin и секцию `content` через `public/index.php:81-105,216-217`; контроллер сам использует `Auth::requireAdmin()` + CSRF: `AdminController.php:1490-1494`.

**Безопасная проверка**

В локальном test storage с очень малой quota создать несколько небольших валидных media, завершить broadcasts и проверить управляемый отказ до записи при достижении quota. Не заполнять реальный диск.

**Исправление**

- Ввести глобальную и per-admin quota, max file count и free-space reserve.
- Определить lifecycle: удаление media при удалении/истечении новости, retention для старых broadcasts, reference counting.
- Backup должен прогнозировать размер news set и отказывать до создания больших plaintext temporaries.
- Audit log должен фиксировать размер, MIME, final filename и quota decision.

**Regression test**

Проверить quota-1 byte, quota exact, quota+1, concurrent uploads и cleanup связанного media. После отказа нет файла без DB row; backup учитывает только живые referenced media.

## 5. Матрица UPLOAD

| Проверка | Update ZIP | Legacy ZIP/SQLite | Broadcast/news media | Вывод |
|---|---|---|---|---|
| Upload error / temp provenance | `UPLOAD_ERR_OK` + `is_uploaded_file`: `UpdateService.php:22-23` | то же: `LegacyImportService.php:29-38,47-56` | то же: `BroadcastService.php:367-380` | Реализовано |
| Размер | compressed upload 1..`MAX_UPDATE_ZIP_MB`, default 50 МБ | 1..100 МБ file; DB из ZIP 1..250 МБ | image 10 МБ, MP4 50 МБ | Реализован per-file; отсутствуют total/quota/resource budgets |
| MIME | Не проверяется; фактический `ZipArchive::open()` и manifest обязательны | Не проверяется; затем ZIP/SQLite parser | server-side `finfo(FILEINFO_MIME_TYPE)` allowlist | Отсутствие MIME у ZIP/SQLite не даёт execution, но content magic желательно |
| Extension | Только `.zip`, исходное имя через `basename`: `UpdateService.php:29-31` | `.zip/.db/.sqlite/.sqlite3`: `647-650,713-716` | Исходное имя/extension не доверяются; extension назначается по MIME | Реализовано |
| PHP upload | ZIP может содержать PHP как ожидаемую update capability; опасность — FUB-01 | PHP с разрешённым суффиксом останется вне web root и провалит SQLite/ZIP parse | `application/x-php` не в allowlist; даже polyglot сохраняется как random `.jpg/.mp4` вне `public` | Прямой PHP-upload RCE для import/news не подтверждён |
| SVG | Не относится к update capability | Не относится | `image/svg+xml` отсутствует в allowlist | SVG upload отклоняется |
| Polyglot | Валидный ZIP polyglot может открыться; решающим должен быть publisher signature | Валидный ZIP/SQLite polyglot возможен, но не исполняется | `finfo` без decoder validation может принять media polyglot; fixed MIME + `nosniff` снижают browser execution | Для media остаётся hardening по structural decode |
| Имя/path traversal | Archive получает random server name; manifest paths отдельно проверяются | UUID prefix + sanitized `basename`: `664-666,723-727` | 18 random bytes через `Id::token` + server extension: `400-405` | Traversal через client filename не подтверждён |
| Overwrite | Random token archive; manifest intentionally overwrites project files | UUID/random suffix, extraction `fopen(...,'xb')` | 144-bit random filename, но explicit no-replace отсутствует | Практический collision news крайне мал; использовать no-replace hardening |
| UI | `.zip`, accept — `views/admin/updates.php:6-10` | `.zip/.db/.sqlite/.sqlite3`, UI заявляет 100 МБ — `views/admin/backups.php:87-96` | accept JPEG/PNG/WEBP/MP4 — `views/admin/broadcasts.php:49` | `accept` не считается security control |

Дополнительный deployment mismatch: bundled nginx template ограничивает body `52m` (`deploy/nginx-vpn-cabinet.conf:4-6`), а UI/import code обещает 100 МБ. Это функциональная несовместимость, не security bypass. Точная production nginx/PHP конфигурация не проверялась.

## 6. Матрица ZIP

### Update ZIP

Положительные контроли:

- Unix absolute path, NUL и `../` отклоняются; затем backslash нормализуется, повторно проверяются absolute/drive-letter/`..`: `UpdateService::assertSafePath()`, `214-230`.
- Запрещены `.env`, `.git/`, `storage/`, `uploads/`, `vendor/`: `18,231-235`.
- Извлекаются не все ZIP entries, а только пути manifest; `extractTo()` не используется: `150-161`.
- ZIP symlink entry не создаёт filesystem symlink: bytes читаются `getFromName()` и записываются как обычный файл.
- Nested archives автоматически не распаковываются.

Остаточные проблемы:

- duplicates не перечисляются и не отклоняются;
- неизвестные extra entries игнорируются, но занимают upload/storage/central-directory resources;
- нет entry count/uncompressed/ratio limits — FUB-02;
- нет signature — FUB-01;
- parent directory внутри текущего application tree не проверяется через `lstat/realpath`; существующий directory symlink потенциально направит temporary write вне root. В текущем checkout symlink не найден. Это **потенциальный риск**, а не подтверждённая эксплуатация.

### Legacy import ZIP

Положительные контроли:

- Все имена перечисляются; Unix absolute и `../` приводят к отказу всего ZIP: `LegacyImportService.php:765-782`.
- Принимается ровно один entry, basename которого `vpn_bot.db`; второй кандидат отклоняется: `773-776`.
- Uncompressed size кандидата сверяется через `statIndex`, а копирование потоковое и жёстко ограничено `MAX_DATABASE_BYTES+1`: `777-801`.
- Destination фиксирован сервисом и открывается `xb`; archive name не используется как путь: `787-800`.
- Nested archives не раскрываются. Symlink entry не materialize как symlink; его payload будет проверен как SQLite и обычно отклонён.

Остаточные проблемы:

- Windows drive/UNC path не отклоняется явно после `str_replace`, но путь всё равно не используется для extraction; произвольная запись через него не подтверждена.
- Количество всех ZIP entries/central-directory bytes/compression ratio не ограничено.
- Размер DB ограничивает disk output, но дальнейшая обработка уязвима к FUB-07.

### Backup ZIP / decrypt CLI

`BackupService` создаёт ZIP, но не импортирует его обратно. `decrypt-backup.php` читает только `payload.enc` и `manifest.json` через `getFromName()` и пишет расшифрованный inner ZIP как один файл (`bin/decrypt-backup.php:26-44`); path extraction/Zip Slip отсутствует. Однако внешние `payload.enc`/manifest целиком попадают в память без CLI input-size/entry-count/ratio limits — **потенциальный локальный DoS** при открытии чужого backup.

## 7. UPDATE: manifest, SHA-256, SQL, rollback, maintenance

### Что подтверждено реализованным

- `product === vpn-cabinet`, version regex, непустой `files`: `UpdateService.php:88-101`.
- Каждый manifest path проходит `assertSafePath`, hash должен быть 64 hex и сверяется через `hash_equals`: `102-110`.
- Migration должна присутствовать в `files`, начинаться `database/migrations/` и оканчиваться `.sql`: `112-117`.
- Текущая версия и `min_version` сравниваются до установки: `43-51`.
- Route owner-only + CSRF: `AdminController.php:1753-1763`.
- Перед file writes создаётся rollback ZIP; new files записываются в `__new_files.json`: `UpdateService.php:124-141`.
- Файл сначала пишется как `*.update-<id>` и затем переименовывается: `155-161`.

### Недостатки manifest validation

- Нет криптографической подписи/издателя — FUB-01.
- `min_version` не проходит тот же version regex.
- Не требуется `VERSION` и не проверяется его совпадение с manifest `version`; пакет может установиться, а следующий `currentVersion` остаться старым.
- Не отклоняются duplicate entries, extra entries, symlink flags, encrypted entries, oversized manifest/total — FUB-02.
- `archive_sha256` сохраняется после валидации, но не является доверенным publisher digest и не перепроверяется непосредственно перед install.

### Кто может создать/подписать update

`bin/make-update.php` не содержит signing step. Любой, кто может запустить скрипт и читать source directory, может создать пакет с валидными self-authored hashes (`24-50`). Приложение разрешает установить его только owner (`AdminController.php:1755-1760`), но не различает официальный и сторонний пакет.

### Произвольный SQL и произвольная запись

Произвольные SQL/PHP являются фактической capability доверенного update: любые разрешённые manifest paths записываются, migration выполняется через `PDO::exec`. Само по себе это не отдельная уязвимость при полностью доверенном, подписанном издателе; в текущей модели без подписи это прямой impact FUB-01. Запрет `.env/storage/uploads/vendor/.git` уменьшает область, но не мешает изменить auth-код, web entry point и DB.

### Rollback и lock

Файловый rollback есть, DB rollback нет — FUB-03. Maintenance marker блокирует user/webhook/HTTP cron routes, но не admin и CLI cron; не является mutex — FUB-04.

## 8. BACKUP: криптография, секреты, Telegram, retention, permissions

### Криптография полного backup

Подтверждено:

- AES-256-GCM: `BackupService.php:72,242-260,369-390`;
- random salt 16 bytes, IV 12 bytes, GCM tag 16 bytes: `379-388` и parser `248-256`;
- PBKDF2-HMAC-SHA256, 200 000 iterations, 32-byte key: `20-23,255-256,381-383`;
- minimum password length 12 символов: `49-54`, save validation `AdminController.php:1813-1829`;
- GCM tag обеспечивает integrity/authentication ciphertext; wrong password/tampering приводит к `openssl_decrypt=false`: `BackupService.php:255-259`;
- внешний `payload_sha256` дополнительно фиксируется в manifest: `75-77`; CLI сверяет его: `bin/decrypt-backup.php:30-38`.

Оценка: явной криптографической поломки в формате не найдено. PBKDF2 не memory-hard, а минимум 12 символов не гарантирует энтропию — **hardening**: перейти на versioned Argon2id/scrypt KDF либо калибровать параметр под актуальный server budget, добавить password strength/confirmation и сохранить обратную совместимость формата.

### Содержимое

- Full inner содержит DB snapshot/export, `.env` как `recovery/.env` и все regular non-symlink news files: `BackupService.php:264-306`. Это ожидаемые секреты, защищённые outer GCM payload.
- SQLite snapshot создаётся `VACUUM INTO`: `282-285`; MySQL — repeatable-read portable schema + JSONL: `320-366`.
- Settings export исключает поля `SettingsService::FIELDS`, помеченные secret, и дополнительные payment/mail/Telegram backup metadata: `BackupService.php:393-415`; encrypted secret values в `system_settings` не экспортируются как таблица.
- Исключение promo codes ошибочно — FUB-05.

### Telegram

- Отправляется файл, разрешённый только через canonical `storage/backups/system` path: `BackupService::validatedRecordPath()`, `438-449`.
- Chat ID ограничен numeric pattern: `142-150`; файл передаётся Telegram как `application/zip`: `TelegramApi::sendDocument()`, `136-149`.
- Full archive отправляется зашифрованным; пароль не включён в сообщение. Settings archive не зашифрован и содержит FUB-05.
- Локальная retention не удаляет сообщения Telegram. Политика хранения, backup/export Telegram и доступ участников чата отсутствуют в коде — **отсутствие информации**. Нужна отдельная организационная политика и при необходимости Bot API deletion workflow.

### Retention и permissions

- Retention 1..365 дней реализована по `backup_records.created_at`: `BackupService.php:222-239,471-475`; ошибка удаления обрабатывается небезопасно — FUB-06.
- Settings/full final filename содержит время только до секунды (`60-61,101-102`), а open использует `OVERWRITE`. Два параллельных backup одного типа в одну секунду могут разделить path/перезаписать файл — **потенциальный race**. Добавить UUID в final filename и exclusive create.
- Во время full backup существуют plaintext `.inner.zip` и `.sqlite` (`58-64,264-306`), удаляемые в `finally` (`90-94`). SIGKILL/power loss оставит их. File mode не устанавливается явно — **потенциальный риск локального раскрытия**, зависящий от umask/ACL.
- В проверенном package `storage`, `storage/imports`, `storage/backups`, `storage/backups/system` имеют mode `0755`. Installer создаёт `0770` только если каталога ещё нет и не chmod-ит существующий (`bin/install.php:144-147`, `InstallerController.php:70-75`), поэтому packaged `0755` сохраняется. Режим создаваемых ZIP/temp зависит от runtime umask; он неизвестен.
- `decrypt-backup.php` пишет plaintext inner archive через `file_put_contents()` без `0600` и с overwrite существующего пути: `41-44`. Это **hardening/потенциальный риск**, потому что фактический mode зависит от umask. Использовать `fopen('xb')`, `chmod(0600)`, private directory и явное предупреждение об удалении.

## 9. IMPORT: доверие SQLite, schema, collision, exhaustion

### Положительные контроли

- Owner + CSRF на analyze/recheck/import: `AdminController.php:1906-1962`.
- UUID paths, sanitized display filename, SHA-256 dedupe: `LegacyImportService.php:638-691`; `legacy_imports.source_hash` UNIQUE — `database/schema.sql:866-883`.
- ZIP extraction в фиксированный exclusive `*.sqlite`, не `extractTo`: `759-805`.
- `PRAGMA quick_check`, наличие real table `users`, пять required columns, max 50 000 users: `808-849`.
- Source connection включает `PRAGMA query_only=ON`: `852-863`.
- Merge identity использует точный numeric `telegram_id`; invalid/nonpositive пропускается: `207-215,416-462`.
- Target mutations выполняются в transaction; balances/recheck имеют dedupe bookkeeping: `191-385,493-521`; `legacy_import_users` имеет composite PK, `source_hash` UNIQUE.
- По успешному import staged files удаляются и paths очищаются: `406-407` (с оговоркой FUB-06).

### Доверие импортируемым данным

Импорт не выполняет SQL из legacy DB: запросы статичны. Однако семантически источник полностью доверен в пределах owner confirmation:

- `telegram_id` определяет target account;
- `partner_balance_rub` может увеличить баланс: `217-240`;
- future `subscription_end_date` создаёт/продлевает entitlement: `243-275,524-598`;
- `is_blocked` может заблокировать уже существующего пользователя при merge: `430-460`;
- referrals/accruals переносятся: `289-375`.

Происхождение SQLite не аутентифицируется. Это **потенциальный supply-chain/business-integrity риск**, а не отдельная подтверждённая уязвимость: операцию явно подтверждает owner, и назначение import — доверенно перенести эти значения. Нужны provenance/signature или как минимум подписанный preview с totals/deltas, отдельное подтверждение финансов/блокировок и immutable import evidence.

### Schema validation

Проверяются только пять columns (`telegram_id`, `subscription_end_date`, `is_active`, `invited_by`, `partner_balance_rub`), но preview явно выбирает и другие columns (`username`, `real_username`, `email`, `user_tag`, `is_blocked`, `created_at`, `limit_ip`, `total_bytes`, partner fields): `80-91,818-823`. База может пройти analyze, но упасть на preview/import из-за отсутствующего `created_at` в `ORDER BY` или других columns. Это подтверждённый robustness gap, но не самостоятельная security vulnerability. Валидировать полный schema contract, types, duplicate telegram IDs и optional table contracts до создания `analyzed` record.

### Malicious DB

`query_only` и статические queries — положительные контроли. Не установлены SQLite defensive mode, `trusted_schema=OFF`, version minimum и progress handler. Exploitability специально сформированной SQLite против конкретной bundled/native SQLite library без её версии не установлена — **отсутствие информации**. Обновлять runtime SQLite, открывать read-only/immutable where possible, включать defensive/trusted-schema controls и обрабатывать import в изолированном worker.

### Collision

- Одинаковый file SHA возвращает существующий unfinished record или блокируется после completion: `651-660`; DB UNIQUE дополнительно защищает race.
- Recheck требует exact original SHA: `717-720`.
- Баланс dedupe считается по уже импортированному target user (`217-220`), а accrual — по import/source id и payment tuple (`310-375`). Это предотвращает повторное начисление в happy path; existing tests это заявляют и проверяют на обычных данных: `tests/run.php:2021-2117`.
- Конкурентный import одного record не защищён отдельным row lock/compare-and-set: оба процесса могут прочитать `analyzed` до `status=importing`. Target constraints/transactions частично помогут, но поведение не протестировано — **потенциальный race**. Нужен atomic `UPDATE ... WHERE status IN (...)` с проверкой affected rows или advisory lock.

Resource exhaustion подтверждён отдельно в FUB-07.

## 10. Broadcast/news uploads и публичная выдача

### Что защищено

- `finfo` MIME allowlist: JPEG/PNG/WEBP/MP4; SVG/PHP отсутствуют: `BroadcastService.php:381-390`.
- Размер 10/50 МБ: `391-395`.
- Client filename полностью игнорируется; random filename создаётся из 18 cryptographic bytes (`Id::token(18)`) и server-selected extension: `400-405`, `src/Core/Id.php:23-25`.
- Файл находится вне `public/`, mode после move пытаются установить `0660`: `396-405`.
- Выдача принимает только random-looking filename + fixed extensions и выставляет fixed MIME: `WebController::newsMedia()`, `339-357`.
- Глобальный `X-Content-Type-Options: nosniff`: `public/index.php:17`.
- UI безопасно экранирует текст/title, filename URL-encode: `views/cabinet.php:168-176`.

### Остаточные риски

- `finfo` не декодирует изображение/video и не проверяет dimensions/frame count/container structure. Media polyglot или parser bomb может пройти MIME. Из-за хранения вне public, server extension, fixed MIME и `nosniff` PHP/HTML execution не подтверждён. Это **hardening**: re-encode images безопасной библиотекой с pixel limit; валидировать MP4 через sandboxed parser/ffprobe с time limit.
- `GET /news/media/{filename}` публичен и `Cache-Control: public, immutable`; `newsMedia()` не требует user/audience. Filename имеет высокую энтропию, но URL уходит Telegram и может быть переслан. Если media считается confidential для `active/expired` audience, это **потенциальный broken access-control risk**; требований конфиденциальности нет. Использовать authenticated/signed expiring URLs либо документировать public-by-link модель.
- Общая quota/retention отсутствует — FUB-10.
- Фактический result `chmod(0660)` подавлен. Ошибка не мешает публикации; проверять return и enforce permissions.

## 11. `bin/make-update.php`

Подтверждённые свойства:

- CLI-only и требует ext-zip: `5-10`.
- Валидирует version/minimum version и source directory: `12-22`.
- Нормализует relative slash, исключает `update.json`, `.env`, `.env.example`, `storage/`, `.git/`: `23-35`.
- SHA-256 создаётся для каждого файла; migrations определяются по path/suffix; manifest + files добавляются в ZIP: `34-50`.

Проблемы:

- нет signing — FUB-01;
- symlink escape — FUB-08;
- builder не исключает `uploads/`/`vendor/`, хотя installer их блокирует (`UpdateService.php:18,231-235`), поэтому способен создать пакет, который сам installer отвергнет;
- результаты `addFromString`, `addFile`, `close` не проверяются;
- `hash_file()` выполняется раньше deferred `ZipArchive::addFile()`: изменение source между hash и close создаст несогласованный package (TOCTOU). Такой package должен быть пойман installer SHA, но release artifact окажется испорчен.

## 12. `bin/decrypt-backup.php`

Положительные контроли:

- CLI-only и пароль не передаётся argv: `5-23`;
- требуется существующий archive, наличие `payload.enc`/manifest и совпадение payload SHA: `14-39`;
- AES-GCM tag проверяется `BackupService::decryptPayload()` — `41` и `BackupService.php:242-260`;
- inner ZIP не извлекается автоматически, поэтому Zip Slip отсутствует.

Проблемы/риски:

- terminal echo — FUB-09;
- `payload.enc` и result полностью находятся в PHP strings; нет input/uncompressed limits — потенциальный local DoS;
- outer manifest не проверяется по `format/type/product/cipher/kdf`, хотя decrypt использует встроенные constants; это format-hardening, а не bypass GCM;
- output path перезаписывается, mode не enforce `0600`, plaintext inner содержит DB и `.env` — потенциальный local disclosure/accidental overwrite;
- inner manifest и hashes не проверяются CLI. GCM гарантирует, что inner bytes не изменены после encryption, но не подтверждает, что backup creator включил полный/правильный набор файлов. Добавить optional verify/report mode.

## 13. Storage и `uploads`

- Реальные scoped roots: `storage/updates`, `storage/backups`, `storage/backups/system`, `storage/imports`, `storage/news`. Отдельного каталога `uploads/` в checkout нет; updater лишь запрещает его изменять (`UpdateService.php:18`).
- Bundled deployment template указывает document root `<project>/public` (`deploy/nginx-vpn-cabinet.conf:1-6`), поэтому `storage` должен быть вне web root. Это доказательство шаблона, не production deployment. Если aaPanel настроен на project root, backups/import DB могут стать web-accessible; live config не проверялась.
- `BackupService::validatedRecordPath()` использует `realpath` и boundary `storage/backups/system/`: `438-449` — хороший контроль download/send path.
- Update и import DB paths хранятся как absolute text в DB; direct user input в них не попадает. Import filename display обрезается/экранируется.
- Packaged directories имеют `0755`, installer не исправляет существующие mode; umask/owner/group/ACL production неизвестны. Рекомендация: startup/install check canonical ownership, directories `0750/0770` по модели группы, secret files `0600/0640`, запрет group/other write, отдельный private temp root, disk quota и alerting.

## 14. Потенциальные риски (не подтверждены как уязвимости)

1. Existing parent symlink в application tree может вывести updater write за `BASE_PATH`; текущий checkout symlink не содержит, runtime tree неизвестен.
2. Plaintext full-backup temporary `.inner.zip/.sqlite` может остаться после hard kill и быть читаемым при слабом umask/ACL.
3. Backup filenames с точностью до секунды создают collision при параллельном manual/scheduled create.
4. Legacy import семантически доверяет balances/expiry/block flags без source signature; owner confirmation является единственным provenance control.
5. Concurrent import одного record не имеет service-level lock/atomic state transition.
6. Media structurally не декодируется; возможны client/parser bombs, но server-side code execution не доказан.
7. Public immutable news URLs не enforce audience; confidentiality requirement отсутствует.
8. Update archive SHA не перепроверяется непосредственно перед install; локальный actor с write access к `storage/updates` потенциально создаёт TOCTOU. Права production неизвестны.
9. Telegram retention/access и удаление сообщений с backups не управляются приложением.
10. PBKDF2 password может быть слабым по выбору пользователя; minimum length не равен entropy.

## 15. Hardening-рекомендации

- Structural media validation/re-encoding, pixel/duration/codec limits и sandbox.
- Reject ZIP duplicate names, encrypted entries, unsupported methods, excessive central directory и compression ratio во всех ZIP consumers.
- Проверять `VERSION` внутри signed update и canonical manifest schema, включая format version.
- Streaming hash/copy update entries; проверять все return values ZipArchive/filesystem calls.
- Atomic/exclusive final filenames для backups/uploads и UUID в имени.
- Filesystem abstraction для тестируемого error handling; запрет подавления security-relevant `@unlink/@chmod/@file_put_contents`.
- Staged import retention и owner UI для безопасного удаления abandoned records.
- SQLite full schema/type contract, `trusted_schema=OFF`/defensive mode где доступно, current patched library, worker isolation.
- `decrypt-backup` no-echo, `xb`, `0600`, size limits, verify mode.
- Central storage quota, free-space reserve, metrics/alerts и disaster-recovery runbook.

## 16. Отсутствующая информация

- PHP version/extensions, `memory_limit`, `max_execution_time`, `upload_max_filesize`, `post_max_size`, libzip и SQLite versions.
- Фактические production document root/nginx locations, PHP-FPM user/group, umask, ACL, mount flags, disk quota/free space.
- Наличие filesystem symlink/bind mount в production tree.
- Официальный update distribution/release approval process и предполагаемый trust anchor.
- DB backup/PITR и проверенный restore procedure до migrations.
- Telegram chat membership, 2FA, retention/export policy, backup удаления сообщений.
- Требование конфиденциальности news media по audience.
- Runtime/concurrency behavior: PHP CLI отсутствует, HTTP instance не поднимался.

## 17. Передать следующему этапу

- Отдельно проверить authorization model секций admin (`content` и `system`) и аудит действий: в этом этапе использовались только route-level gates, полный RBAC-аудит не проводился.
- Проверить security headers/range handling/abuse protection публичного media endpoint как часть HTTP/CDN-аудита; здесь оценивался только file flow.
- Проверить rate limiting и fraud controls применения раскрытых promo codes в профильном business-logic этапе; факт bearer-доступа уже доказан, но полный promo-аудит не расширялся.
- Проверить безопасность конкретных PHP/libzip/SQLite builds и OS sandbox в deployment-аудите.

## 18. Приоритет исправлений

### P0

1. FUB-01: подписанный update format с pinned public key.
2. FUB-05: немедленно убрать promo codes из незашифрованного settings backup; оценить rotation ранее отправленных кодов.
3. FUB-03: документированный DB recovery и честное состояние partial rollback до следующих update.

### P1

4. FUB-02/FUB-07/FUB-10: единые resource/storage quotas и streaming/paged processing.
5. FUB-04: настоящий exclusive update lock, coordination с admin writes/cron, stale recovery.
6. FUB-08: запрет symlink и canonical containment в release builder.
7. FUB-06: проверяемое удаление и orphan accounting.

### P2

8. FUB-09 и безопасный plaintext output mode CLI.
9. Structural media validation, public media access decision, permissions enforcement.
10. Полный negative test corpus: traversal variants, Windows/UNC, duplicates, symlink flags, zip bombs, malformed SQLite, failure injection, concurrency.

## 19. Минимальный regression corpus для всего этапа

1. Upload: zero/limit/limit+1, forged client MIME/name, `.php`, `.svg`, double extension, Unicode/control chars, duplicate submission.
2. Media: valid/re-encoded JPEG/PNG/WEBP, malformed/truncated files, huge dimensions, polyglot, malformed MP4, quota concurrency.
3. ZIP paths: `../x`, `a/../../x`, `/abs`, `C:\\x`, `\\\\server\\share`, NUL, `./`, repeated slash, duplicate exact/case-folded names, symlink entries.
4. ZIP resources: entry count, central-directory size, per-entry/total uncompressed, compression ratio, nested archive as inert payload.
5. Update: missing/unknown/revoked/bad signature; manifest/entry tamper; `VERSION` mismatch; blocked paths; migration partial failure; backup write failure; parallel update/admin/cron; stale lock.
6. Backup: correct/wrong password, ciphertext/salt/IV/tag mutation, weak password policy, same-second concurrency, disk-full at each phase, Telegram failure, retention unlink failure, archive content secret scan.
7. Import: wrong magic, corrupt SQLite, incomplete schema, 50 000/50 001 users, accrual/cell/byte/time limits, duplicate telegram IDs, concurrent same record, deletion failure.
8. Builder/CLI: external symlink, in-tree symlink, source TOCTOU, ZipArchive call failure, hidden password prompt, exclusive `0600` output, refusal to overwrite.

До выполнения этих tests нельзя считать runtime/provider/deployment свойства подтверждёнными. Статический вывод этого отчёта относится только к указанному snapshot v0.3.42.
