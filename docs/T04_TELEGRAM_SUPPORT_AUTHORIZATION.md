# T04 Telegram support authorization

## Migration behavior

Migration `0.3.45_telegram_support_authorization.sql` adds a unique Telegram
user ID mapping to `admins` and changes ticket forum identity to the composite
key `(forum_chat_id, forum_topic_id)`.

Legacy tickets only contain `forum_topic_id`. The original chat cannot be
proven from that row, so every such mapping is set to `quarantined`. A
quarantined mapping remains visible in ticket history, but Telegram forum
messages, replies, templates and `/close` cannot use it.

## Forward recovery

1. In the staff screen, assign each support employee's numeric Telegram user
   ID and keep the `support` grant only for employees who may act as support.
2. For each quarantined ticket that must remain connected, verify the topic in
   Telegram and the forum chat independently.
3. In a maintenance window, set the verified `forum_chat_id` and change
   `forum_mapping_status` to `active`. Do this one ticket at a time. The unique
   composite index rejects a duplicate mapping.
4. Leave unverifiable rows quarantined. New tickets receive an active composite
   mapping automatically when their topic is created.

The migration is additive. Rolling application code back leaves harmless
columns and indexes in place, but rollback to vulnerable code re-enables the
old topic-only behavior and is not a security recovery. Prefer forward repair.

If a customized installation already added conflicting Telegram mappings or
duplicate composite topic mappings, unique-index creation fails closed. Resolve
the duplicate rows locally, keep topic-only tickets quarantined, and rerun the
same update. The updater skips columns/indexes that were already created, while
the quarantine update is safe to repeat.
