# T03: outbound security policy

## Production defaults

- Outbound HTTP is disabled; TLS certificate and hostname verification are mandatory.
- HTTPS ports are restricted by `OUTBOUND_ALLOWED_HTTPS_PORTS`.
- Private, loopback, link-local, multicast and reserved addresses are denied before transport.
- A narrowly scoped private network can be enabled with `OUTBOUND_ALLOWED_PRIVATE_CIDRS`; loopback, link-local, multicast, documentation and reserved ranges remain denied.
- A private CA for a 3X-UI node must be a PEM file under `resources/certs/private/`; the node stores only its filename.

## Existing installations and forward recovery

Migration `0.3.44_outbound_security.sql` adds credential authority, authentication state and a monotonic security revision, and enables TLS verification on legacy rows. Existing secrets are bound to their current `base_url`; the application canonicalizes it before use. The revision makes endpoint/credential updates conditional, so a stale concurrent form submission cannot restore credentials after an authority change. The migration is compatible with SQLite and MySQL/MariaDB and is repeat-safe when installed through `UpdateService`, which skips columns that already exist.

Dropping these columns is intentionally not the recovery path because SQLite cannot do so consistently across supported versions. If deployment fails after the migration, restore application files from the update backup and roll forward by reinstalling the same or a newer package. The added nullable/defaulted columns do not prevent the previous application version from reading or writing `vpn_nodes`.

If a node changes scheme, hostname or port, old secrets are erased, the node is made inactive and `auth_state` becomes `reauth_required`. Open the node form, verify the new HTTPS endpoint, enter fresh credentials and save. A manually copied database row whose stored `credential_authority` differs from `base_url` is rejected before any transport call.
