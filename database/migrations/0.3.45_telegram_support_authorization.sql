-- T04: bind staff identities to Telegram and scope support topics by chat.
-- Existing topic-only rows cannot prove which forum chat owns the topic and
-- are therefore quarantined. Old application versions ignore these additive
-- columns, so code rollback does not require destructive schema rollback.
ALTER TABLE admins ADD COLUMN telegram_id BIGINT NULL;
CREATE UNIQUE INDEX uq_admins_telegram_id ON admins (telegram_id);

ALTER TABLE tickets ADD COLUMN forum_chat_id BIGINT NULL;
ALTER TABLE tickets ADD COLUMN forum_mapping_status VARCHAR(16) NOT NULL DEFAULT 'unmapped';

UPDATE tickets
SET forum_mapping_status = 'quarantined'
WHERE forum_topic_id IS NOT NULL
  AND forum_chat_id IS NULL;

CREATE UNIQUE INDEX uq_tickets_forum_chat_topic ON tickets (forum_chat_id, forum_topic_id);
