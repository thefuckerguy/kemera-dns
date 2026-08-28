# Operational health v1

## Контракт endpoint

- `GET|HEAD /health/live` проверяет только то, что PHP-процесс способен обработать запрос. Он не обращается к БД и внешним сервисам, отвечает `200` со статусом `healthy` и возвращает canonical `app_version`/`schema_version`.
- `GET|HEAD /health/ready` проверяет DB, реальную запись во `storage`, cron heartbeat, очередь, обязательные PHP extensions, maintenance state и согласованность `RELEASE-METADATA.json` с canonical version files. Только полностью `healthy` ответ имеет HTTP `200`; `degraded`, `unknown` и `failed` отвечают HTTP `503`.
- `/health` сохранён для обратной совместимости как alias `/health/ready`. Старый безусловный plain-text `ok` намеренно удалён.

Ответ содержит только статусы, обезличенные причины, release identity/provenance
и ограниченные счётчики/возраст. DSN, URL узлов, provider endpoint, credentials,
payload задания и exception message не возвращаются.

Health не выполняет синхронные внешние HTTP-запросы. Для 3X-UI dashboard использует сохранённый результат ограниченной cron/manual-проверки и переводит его в `unknown`, когда запись устарела. Платёжные шлюзы остаются `unknown`, пока отдельной bounded runtime-проверки нет. Это не даёт медленному provider превратить readiness в DoS/SSRF-контур.

## Статусы и пороги

- `healthy` — проверка успешна и свежа;
- `degraded` — сервис продолжает работать, но есть failed jobs, повышенный queue lag или ошибки последнего cron;
- `unknown` — проверка ещё не выполнялась, устарела для внешнего recorded state или недоступна из-за другого failed check;
- `failed` — критичная локальная проверка не пройдена, cron stale/stuck либо queue lag/stuck достиг критичного порога.

Пороги задаются `HEALTH_CRON_*`, `HEALTH_QUEUE_*` и `HEALTH_EXTERNAL_RECORD_STALE_SECONDS`. Значения по умолчанию рассчитаны на запуск cron каждую минуту.

## Migration и recovery

Migration `database/migrations/0.3.47_truthful_dashboard_health.sql` добавляет только telemetry-таблицу `operational_heartbeats` и безопасно повторяется на SQLite/MySQL/MariaDB через `CREATE TABLE IF NOT EXISTS`. Fresh-install схемы содержат ту же таблицу.

Автоматический destructive rollback не нужен: более старый код таблицу игнорирует. При частичном deployment используйте forward recovery:

1. повторно примените migration штатным updater;
2. запустите `php bin/cron.php` локально от пользователя сайта;
3. убедитесь, что `/health/ready` показывает свежий `cron` и writable `storage`;
4. если heartbeat остаётся `unknown`, проверьте права DB и наличие таблицы, не удаляя runtime data.

Удалять таблицу при откате файлов не требуется. В ней нет денежных, entitlement или credential данных.
