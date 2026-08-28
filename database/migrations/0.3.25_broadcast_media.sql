ALTER TABLE broadcasts ADD COLUMN media_type VARCHAR(16) NULL;
ALTER TABLE broadcasts ADD COLUMN media_filename VARCHAR(190) NULL;
ALTER TABLE broadcasts ADD COLUMN channel_chat_id VARCHAR(64) NULL;
ALTER TABLE broadcasts ADD COLUMN channel_status VARCHAR(16) NOT NULL DEFAULT 'none';
ALTER TABLE broadcasts ADD COLUMN channel_message_id BIGINT NULL;
ALTER TABLE broadcasts ADD COLUMN channel_error TEXT NULL;
