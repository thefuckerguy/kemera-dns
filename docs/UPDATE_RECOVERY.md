# Forward recovery подписанного updater

Updater выполняет verified file rollback только до начала migrations. После
checkpoint `migrations_started` автоматический DB rollback не заявляется:
`app_updates.recovery_state` становится `manual_recovery_required`, DB claim и
`storage/maintenance.lock` сохраняются, а mutating HTTP/cron/webhook операции
получают 503.

Порядок recovery на maintenance-копии/сервере:

1. Не удаляйте `storage`, `.env`, signed archive, `backup_path` и `stage_path` из
   `app_updates.recovery_artifact`.
2. Зафиксируйте `app_updates.id`, `phase`, ошибку, фактический `VERSION`, schema и
   checksums файлов. Снимите отдельный DB snapshot штатными средствами SQLite
   или MySQL/MariaDB.
3. Предпочтительный путь — forward recovery: исправьте/довыполните repeat-safe
   migration, оставьте staged new code, затем выполните DB и file smoke checks.
4. Restore DB допустим только из snapshot, созданного до установки, и только с
   последующей проверкой schema, critical row counts/relations и `SELECT 1`.
   Один файловый backup updater не является DB backup.
5. Лишь после подтвержденного совпадения code/schema зафиксируйте outcome в
   `app_updates`: для forward recovery — `status='installed'`,
   `phase='recovered'`, `recovery_state='forward_recovered'`; для verified DB
   restore вместе с файловым restore — `status='rolled_back'`,
   `phase='recovered'`, `recovery_state='verified_db_restore'`. Затем удалите
   singleton row `update_install_claims.lock_name='global'` и последним шагом
   удалите `storage/maintenance.lock`. До изменения статуса updater блокирует
   любой следующий релиз.

Нельзя менять `manual_recovery_required` на `rolled_back`, если восстановлены
только файлы либо schema/данные не были сравнены с verified DB snapshot.
