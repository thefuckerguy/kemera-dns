ALTER TABLE vpn_nodes ADD COLUMN credential_authority VARCHAR(500) NULL;
ALTER TABLE vpn_nodes ADD COLUMN auth_state VARCHAR(32) NOT NULL DEFAULT 'ready';
ALTER TABLE vpn_nodes ADD COLUMN security_revision BIGINT NOT NULL DEFAULT 0;
ALTER TABLE vpn_nodes ADD COLUMN tls_ca_file VARCHAR(255) NULL;

UPDATE vpn_nodes
SET credential_authority = base_url
WHERE credential_authority IS NULL
  AND (api_token_encrypted IS NOT NULL OR username_encrypted IS NOT NULL OR password_encrypted IS NOT NULL);

UPDATE vpn_nodes SET verify_tls = 1 WHERE verify_tls <> 1;
