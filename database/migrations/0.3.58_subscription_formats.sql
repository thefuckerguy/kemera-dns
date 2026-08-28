-- T18: versioned subscription templates and declarative response rules.
--
-- This additive migration is shared by SQLite and MySQL/MariaDB. Template
-- revisions are immutable; rollback only switches a set's active_version.
-- Rules are declarative JSON validated by application allowlists. No template
-- or rule contains executable PHP/JavaScript.
--
-- Forward recovery after a partial deploy: keep these tables, redeploy T18 and
-- rerun the migration through the updater. Deterministic keys make the default
-- rows repeat-safe. Old application code ignores all three tables. Destructive
-- rollback is intentionally omitted because dropping them would erase template
-- history, rollback targets and the administrative audit trail they reference.

CREATE TABLE IF NOT EXISTS subscription_template_sets (
    template_key VARCHAR(64) PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    format VARCHAR(16) NOT NULL,
    active_version INTEGER NULL,
    version_counter INTEGER NOT NULL DEFAULT 0,
    revision INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
);
CREATE INDEX idx_subscription_template_sets_format ON subscription_template_sets (format, template_key);

CREATE TABLE IF NOT EXISTS subscription_template_versions (
    id VARCHAR(36) PRIMARY KEY,
    template_key VARCHAR(64) NOT NULL,
    version INTEGER NOT NULL,
    config_json TEXT NOT NULL,
    created_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    UNIQUE (template_key, version),
    FOREIGN KEY (template_key) REFERENCES subscription_template_sets(template_key) ON DELETE CASCADE,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX idx_subscription_template_versions_key ON subscription_template_versions (template_key, version);

CREATE TABLE IF NOT EXISTS subscription_response_rules (
    id VARCHAR(36) PRIMARY KEY,
    rule_key VARCHAR(64) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    priority INTEGER NOT NULL DEFAULT 100,
    is_active INTEGER NOT NULL DEFAULT 1,
    match_json TEXT NOT NULL,
    action_json TEXT NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1,
    created_by_admin_id BIGINT UNSIGNED NULL,
    updated_by_admin_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    FOREIGN KEY (created_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    FOREIGN KEY (updated_by_admin_id) REFERENCES admins(id) ON DELETE SET NULL
);
CREATE INDEX idx_subscription_response_rules_eval ON subscription_response_rules (is_active, priority, id);

INSERT INTO subscription_template_sets (template_key,name,format,active_version,version_counter,revision,created_at,updated_at)
SELECT 'mihomo-default','Mihomo default','mihomo',1,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_template_sets WHERE template_key='mihomo-default');
INSERT INTO subscription_template_sets (template_key,name,format,active_version,version_counter,revision,created_at,updated_at)
SELECT 'singbox-default','Sing-box default','singbox',1,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_template_sets WHERE template_key='singbox-default');
INSERT INTO subscription_template_sets (template_key,name,format,active_version,version_counter,revision,created_at,updated_at)
SELECT 'xray-default','Xray default','xray',1,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_template_sets WHERE template_key='xray-default');

INSERT INTO subscription_template_versions (id,template_key,version,config_json,created_by_admin_id,created_at)
SELECT '00000000-0000-4000-8000-000000000171','mihomo-default',1,'{"mixed_port":7890,"allow_lan":false,"mode":"rule","log_level":"info","proxy_group":"PROXY"}',NULL,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_template_versions WHERE template_key='mihomo-default' AND version=1);
INSERT INTO subscription_template_versions (id,template_key,version,config_json,created_by_admin_id,created_at)
SELECT '00000000-0000-4000-8000-000000000172','singbox-default',1,'{"listen":"127.0.0.1","listen_port":2080,"log_level":"warn","selector_tag":"proxy","route_final":"proxy"}',NULL,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_template_versions WHERE template_key='singbox-default' AND version=1);
INSERT INTO subscription_template_versions (id,template_key,version,config_json,created_by_admin_id,created_at)
SELECT '00000000-0000-4000-8000-000000000173','xray-default',1,'{"socks_listen":"127.0.0.1","socks_port":10808,"loglevel":"warning","routing_domain_strategy":"AsIs"}',NULL,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_template_versions WHERE template_key='xray-default' AND version=1);

UPDATE subscription_template_sets SET active_version=1,version_counter=1,revision=CASE WHEN revision<1 THEN 1 ELSE revision END
WHERE template_key IN ('mihomo-default','singbox-default','xray-default') AND active_version IS NULL;

INSERT INTO subscription_response_rules (id,rule_key,name,priority,is_active,match_json,action_json,revision,created_by_admin_id,updated_by_admin_id,created_at,updated_at)
SELECT '00000000-0000-4000-8000-000000000181','explicit-mihomo','Explicit Mihomo format',10,1,'{"explicit_format":["mihomo"],"subscription_state":["active"]}','{"generator":"mihomo","template_key":"mihomo-default","headers":{"X-Subscription-Format":"mihomo"},"status":200}',1,NULL,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_response_rules WHERE rule_key='explicit-mihomo');
INSERT INTO subscription_response_rules (id,rule_key,name,priority,is_active,match_json,action_json,revision,created_by_admin_id,updated_by_admin_id,created_at,updated_at)
SELECT '00000000-0000-4000-8000-000000000182','explicit-singbox','Explicit Sing-box format',11,1,'{"explicit_format":["singbox"],"subscription_state":["active"]}','{"generator":"singbox","template_key":"singbox-default","headers":{"X-Subscription-Format":"singbox"},"status":200}',1,NULL,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_response_rules WHERE rule_key='explicit-singbox');
INSERT INTO subscription_response_rules (id,rule_key,name,priority,is_active,match_json,action_json,revision,created_by_admin_id,updated_by_admin_id,created_at,updated_at)
SELECT '00000000-0000-4000-8000-000000000183','explicit-xray','Explicit Xray format',12,1,'{"explicit_format":["xray"],"subscription_state":["active"]}','{"generator":"xray","template_key":"xray-default","headers":{"X-Subscription-Format":"xray"},"status":200}',1,NULL,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP
WHERE NOT EXISTS (SELECT 1 FROM subscription_response_rules WHERE rule_key='explicit-xray');
