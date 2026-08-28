# T08: economic action ledger and atomic entitlement

## Invariants

1. Каждая подтверждённая оплаченная economic action имеет стабильный уникальный
   `action_id`. Повторный webhook или retry использует тот же идентификатор.
2. Одна action изменяет локальный entitlement максимум один раз. Это обеспечивают
   `economic_actions.action_id`, уникальная пара `(source_type, source_order_id)` и
   переход `pending -> applied` под DB lock.
3. Разные actions одной подписки складываются. Device и traffic используют
   атомарный SQL increment, а renewal/promo extension — lock подписки и
   conditional update по `entitlement_version`.
4. Retry не вычисляет и не сохраняет новую дельту: `delta_type` и `delta_value`
   берутся из заблокированной source-записи и сверяются с уже созданным ledger row.
5. Source status `paid`, локальная дельта, `economic_actions.applied_at` и ordered
   outbox создаются одной транзакцией. После commit локально не существует нового
   `paid` source с неприменённой action.
6. Remote sync не выполняется внутри финансовой транзакции. Каждая action создаёт
   один outbox row с монотонным `entitlement_version`; rows одной подписки
   обрабатываются только по порядку.
7. Падение после DB commit оставляет локальный entitlement применённым один раз и
   outbox в retryable состоянии. Повторная обработка синхронизирует текущее desired
   state и не применяет локальную дельту повторно.
8. Reconciliation автоматически ремонтирует только source rows с явным
   `economic_action_id`. Исторические `paid` rows, созданные до T08, остаются без
   pointer и не переигрываются автоматически.

## Existing data flow

- Routes `/cabinet/subscriptions/*` и payment webhooks вызывают
  `DeviceUpgradeService`, `TrafficAddonService` и
  `SubscriptionRenewalService`; promo extension идёт через
  `PromoCodeService::redeem()`.
- До T08 device/renewal сохраняли абсолютные target snapshots, traffic сохранял
  target при первом completion, а promo вычислял абсолютный expiry. Remote 3X-UI
  update выполнялся до финального source status. Два разных source order могли
  записать один и тот же target и потерять оплаченную дельту.
- `Database::transaction()` использует `BEGIN IMMEDIATE` для SQLite и транзакцию с
  `SELECT ... FOR UPDATE` для MySQL/MariaDB.

## Planned change

- `subscriptions.entitlement_version` — монотонная версия desired entitlement.
- `economic_actions` — action identity, source, subscription, delta, status и
  timestamps.
- `economic_action_outbox` — ровно один ordered remote-sync effect на action.
- Nullable `economic_action_id` в трёх payable source tables и
  `promo_redemptions` отделяет новые repair-safe rows от legacy history.
- `EconomicActionService` применяет дельту и обрабатывает ordered outbox.
- `EconomicActionReconciler` восстанавливает pointer-backed
  `paid-but-entitlement-not-applied`, retry pending actions/outbox и запускается из
  cron.

## Compatibility and recovery

- Migration аддитивна; старый код игнорирует новые tables/columns.
- Existing paid history не backfill-ится дельтами и не меняет entitlement.
- SQLite и MySQL/MariaDB используют одинаковые action/status/delta contracts.
- Destructive rollback не требуется. Forward recovery: оставить аддитивную схему,
  повторно развернуть T08 code, затем запустить `bin/cron.php`; pending outbox и
  pointer-backed reconciliation будут повторены безопасно.
- `traffic_reset` не является складываемой entitlement-дельтой и остаётся в своём
  существующем idempotency flow. Durable exactly-once remote reset требует
  отдельного provider-aware design.

## Regression matrix

- two device deltas;
- two traffic deltas;
- two renewals;
- renewal plus promo extension;
- duplicate completion and invalid delta;
- ownership denied before action creation;
- remote failure/crash after DB commit and retry;
- paid source pointer without ledger reconciliation;
- concurrent SQLite workers;
- the same ledger/action contract on MySQL/MariaDB.
