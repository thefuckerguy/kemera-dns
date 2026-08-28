# T13: безопасные backup, legacy import и news media

## Применение migration

Примените `database/migrations/0.3.53_safe_backup_import_media.sql` штатным updater до запуска нового кода. Migration только добавляет nullable/default columns, indexes и таблицы `news_media*`; существующие backup/import/broadcast rows не переписываются. SQL подготовлен для SQLite и MySQL/MariaDB тем же migration runner, который используется остальными обновлениями.

## Forward recovery

Destructive rollback намеренно не предусмотрен: удаление checkpoint, lease и media-ledger уничтожило бы данные для восстановления. При частичном deploy верните T13-код, повторно запустите штатную подготовку migration и выполните CLI cron. Migration runner пропускает уже существующие columns/indexes/tables.

- `legacy_imports.status=importing` с истёкшим `lease_until` безопасно перехватывается следующим запуском и продолжается с `checkpoint_json`.
- `status=paused|failed` продолжается из подтверждённого checkpoint; повторное применение user/balance/subscription/accrual rows защищено business keys и транзакциями batch+checkpoint.
- `cleanup_status=failed` и `cleanup_error` сохраняют исходный путь до успешного retry; исправьте filesystem permissions/mount и снова выполните cron.
- Истёкшие `news_media.status=reserved` и старые unreferenced `ready|orphaned` удаляются `media_cleanup`. Актуальные/queued/repeating broadcasts сохраняют media; у terminal `sent|canceled` broadcasts старше retention ссылка на media очищается, после чего lease-based cleanup удаляет файл. Crash до или после `unlink` продолжается по `cleanup_pending` после истечения lease.
- Stale plaintext backup runs удаляются при следующем полном backup. `BACKUP_TEMP_ROOT` должен находиться вне `storage/backups/system`, принадлежать PHP/cron user и не быть symlink.

## Эксплуатационные настройки

Все новые limits имеют безопасные defaults и перечислены в `.env.example`. Для aaPanel используйте существующий CLI cron (`php bin/cron.php`); web-запросы и реальные provider calls для cleanup не нужны.

Перед изменением quota сначала оцените текущее `storage/news`: legacy-файлы регистрируются в ledger и учитываются в global quota. Не удаляйте строки `news_media` вручную без сверки `broadcasts.media_filename` и файла.
