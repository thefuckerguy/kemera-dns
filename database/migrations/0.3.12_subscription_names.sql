CREATE TABLE IF NOT EXISTS subscription_names (
    subscription_id BIGINT NOT NULL PRIMARY KEY,
    user_id BIGINT NOT NULL,
    display_name VARCHAR(80) NOT NULL,
    updated_at DATETIME NOT NULL
);
