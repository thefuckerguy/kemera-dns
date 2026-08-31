# Формат подписанного ZIP-обновления

Release envelope v2 использует контейнер из трех entries:

- `release.json` — signed envelope с `key_id`, `issued_at`, `app_version`, `schema_version`, build metadata, manifest digest, SHA-256 `payload.zip` и canonical manifest;
- `release.sig` — detached Ed25519 signature в base64;
- `payload.zip` — `update.json` и файлы релиза.

Каждый file spec в signed envelope v2 обязан содержать `sha256`, точный `size`
и допустимый `mode`. Legacy hash-only string specs отклоняются fail-closed: без
точного размера они не могут пройти обязательную per-entry size validation.

Подпись вычисляется над canonical JSON объекта с domain
`vpn-cabinet-release-v2`, `key_id`, `trust_level`, production tag, public-key
fingerprint, `issued_at`, обеими версиями, build metadata, ordered migration
hashes, manifest digest, manifest и payload SHA-256. Поэтому SHA-256
внутри manifest больше не является самоподписанным доказательством: package
принимается только при действительном pinned public key.

## Keyring и ротация

Public-key keyring provision-ится отдельно от релиза и обязан находиться вне
`BASE_PATH`. Путь задается `UPDATE_KEYRING_PATH`. Пример:

```json
{
  "product": "vpn-cabinet",
  "keys": [
    {
      "key_id": "release-2026-q3",
      "trust_level": "production",
      "public_key": "base64:PUBLIC_ED25519_KEY",
      "active_from": "2026-07-01T00:00:00Z",
      "retired_at": null,
      "revoked_at": null
    }
  ]
}
```

При плановой ротации сначала добавьте новый public key, затем начните подписывать
им релизы. Поле `retired_at` завершает verification window старого ключа:
после этой даты он не принимается даже для backdated envelope. `revoked_at`
блокирует ключ безусловно и немедленно, включая старые пакеты. Уже
установленный/high-water `app_version` повторить или понизить нельзя.
`schema_version` хранится отдельно: schema downgrade также запрещён, но более
высокая schema version не разрешает установить старый application release.

Private signing key никогда не размещается на application server и не входит в
репозиторий/архив. Builder читает 32-byte seed или 64-byte Ed25519 secret key из
base64-файла с mode `0600`.

## Сборка

Release source повторяет структуру проекта и обязательно содержит canonical
`VERSION` и `SCHEMA_VERSION`. Target application version не передаётся вторым
источником через CLI:

```bash
php bin/make-update.php \
  /secure/staging/changed-files \
  /secure/releases/vpn-cabinet-update-0.4.0.zip \
  0.3.42 \
  release-2026-q3 \
  /secure/offline/release-ed25519.key \
  production
```

Builder отклоняет file/directory symlink и special entries, проверяет canonical
containment, snapshot-ит одни и те же bytes для hash и ZIP, проверяет каждый
результат ZIP API, затем повторно открывает payload и внешний package для
self-check. Он генерирует `RELEASE-METADATA.json`, фиксирует timestamp, Git
commit/state или явную `history_unavailable` boundary и связывает metadata с
signed manifest digest. Все migration-файлы должны иметь уникальную semantic
version, идти в canonical порядке, а версия последней migration обязана
точно совпадать с `SCHEMA_VERSION`; builder и updater отклоняют mismatch.
`.env`, `.env.example`, `.git`, `.github`, `audit`, `build`, `storage`,
uploads, `tests`, `vendor` и `compose.test-databases.yml` не попадают в
production payload. Поэтому synthetic test credentials и generated local test
state отсутствуют в артефакте.

## Reproducibility contract

Для сборки из tagged commit задаётся `SOURCE_DATE_EPOCH` равный commit time.
Builder сортирует canonical file manifest, фиксирует timestamp и Unix mode
каждого entry во внутреннем и внешнем ZIP и использует deterministic Ed25519
signature. Один commit, одинаковый `SOURCE_DATE_EPOCH`, minimum app version,
key ID и signing key должны дать одинаковые:

- canonical `manifest_digest`;
- SHA-256 `payload.zip`;
- SHA-256 внешнего signed package (byte-for-byte identity).

`RELEASE-METADATA.json` внутри payload содержит `app_version`,
`schema_version`, реальный `commit_sha`, `build_timestamp`, `clean_tree=true`,
`manifest_digest` и `signing_key_id`. Builder не заменяет clean-tree gate:
release source перед запуском обязан иметь пустой `git status --porcelain`.

Подробная production key/tag процедура: `docs/PRODUCTION_RELEASE_SIGNING.md`.

## ZIP budgets

До staging проверяются entry count, individual/total uncompressed bytes,
compression ratio, duplicate/case-conflicting paths, absolute/traversal paths,
symlink/special entries и forbidden locations. Лимиты настраиваются переменными
`MAX_UPDATE_*` из `.env.example`.

SQL migrations должны быть repeat-safe и совместимы с SQLite и MySQL/MariaDB.
Updater применяет только migration-версии выше установленного `SCHEMA_VERSION`;
для legacy 0.3.42 он сначала repeat-safe создаёт signed updater-state из migration
`0.3.51`, чтобы дальше вести install через DB claim и recovery state.
После начала DB-фазы updater не утверждает, что схема откатилась: любая ошибка
переходит в `manual_recovery_required` по процедуре `docs/UPDATE_RECOVERY.md`.
