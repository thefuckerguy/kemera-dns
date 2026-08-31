# Финальный regression-аудит модернизации T01–T20

Дата проверки: 2026-08-31  
Проверенный release candidate: `vpn-cabinet-aaPanel-v0.4.0-release-candidate`  
Tag / commit: `v0.4.0` / `a0208b4618891fc5eb914bc39ace1d40bb217049`  
Версия приложения / схемы: `0.4.0` / `0.3.62`

## Executive summary

Проверка проведена без исправления продукта и без production/external requests. Исходной точкой служили 52 finding-карточки `audit/23-final-project-audit.md`; далее проверялись tagged tree, фактический update payload, migrations, current code, test registration/evidence и безопасные disposable SQLite/MySQL/MariaDB стенды.

Наличие класса, таблицы или migration само по себе не считалось исправлением. Статус `FIXED` присваивался только при наличии regression test, ранее сохранённого machine-readable прогона либо проверяемого технического инварианта. Доказательства разделены так:

- **LIVE** — повторно выполнено 2026-08-31 на распакованном подписанном payload или disposable DB;
- **PRIOR LIVE** — сохранённый независимый прогон 2026-08-28 на том же commit `a0208b...` с файлами из фактического release `0.3.42`; использован только там, где реальный legacy-файл в текущем workspace остался iCloud `dataless`;
- **RETAINED** — machine-readable отчёт находится в tagged tree/payload и сообщает успешный прогон 2026-08-28;
- **CODE** — подтверждён текущим кодом/схемой/manifest-инвариантом;
- **NOT RUN** — в этом аудите динамически не выполнялось; такой результат не превращается в `PASS`.

Итог по исходным findings:

| Severity | FIXED | PARTIALLY FIXED | NOT FIXED | REGRESSION | NO LONGER APPLICABLE | Всего |
|---|---:|---:|---:|---:|---:|---:|
| High | 12 | 0 | 0 | 1 | 0 | 13 |
| Medium | 25 | 0 | 5 | 0 | 0 | 30 |
| Low | 5 | 1 | 3 | 0 | 0 | 9 |
| **Итого** | **42** | **1** | **8** | **1** | **0** | **52** |

Основные security/reliability проблемы T01–T20 действительно устранены: canonical RBAC, installer bootstrap, SSRF/redirect/rebinding/response budgets, identity/session revoke, Telegram authorization/replay/throttling, economic action/webhook/provisioning state machines, backup/import, ticket CAS, broadcast leases и recurring billing имеют исполняемые тестовые контракты. Но updater/migration contract не выдержал проверку на фактических входных данных `0.3.42` и классифицирован как `REGRESSION`.

Текущий tagged payload внутренне целостен: 311 manifest entries проверены без hash/size ошибок; embedded manifest, payload SHA-256 и canonical manifest digest совпали; все product files, кроме генерируемого `RELEASE-METADATA.json`, byte-for-byte соответствуют tag commit. PHP 8.3.33 lint: `214/214` product PHP files. Source/package scan не нашёл private keys, provider tokens, `.env`, debug dumps или sensitive key files.

Fresh latest schema подтверждена LIVE: SQLite, MySQL 8.4.11 и MariaDB 11.4.12 получили 92 таблицы; server engines — 128 foreign keys и 3 seed plans. Canonical test fixture `tests/Fixtures/0.3.42/` также проходит 20 migrations `0.3.43`–`0.3.62`. Однако эта fixture не совпадает с реально выпущенными `schema.sql`, `schema.sqlite.sql` и `seed.sql`. На реальных legacy-файлах PRIOR LIVE получено SQLite `17/22`, signed ZIP path `47/48`, MySQL/MariaDB `24/25`; ошибка SQLite — `database table is locked`. В текущем аудите реальный `schema.sql` отдельно повторно упал и на MySQL 8.4.11, и на MariaDB 11.4.12 на неэкранированных `row_number`/`column_number`. Сравнение resulting schemas для реального upgrade-path не достигнуто.

Сохранённые отчёты заявляют полный зелёный gate для tagged candidate: SQLite `198/198` на PHP 8.2.32 и PHP 8.3.31, MySQL 8.4.11 `25/25` на обоих PHP, MariaDB 11.4.12 `25/25` на обоих PHP. Однако эти JSON не содержат commit SHA/tree hash/manifest digest проверенного кода. Они сохранены в tag, но сами по себе не доказывают, что тестировали именно окончательный tree. Полный gate в текущем аудите не был повторно исполнен: часть test sources была недоступна как локальные iCloud `dataless` placeholders.

Релиз заблокирован regression в migration path и trust/evidence chain:

1. реальный путь `0.3.42 → 0.4.0` не проходит обязательные SQLite/MySQL/MariaDB gates, а canonical fixtures маскируют несовместимость;
2. tagged release workflow запускает только SQLite и не зависит от full DB matrix из общего CI;
3. update package подписан `rc-0.4.0-local-evidence`; документация прямо называет этот Ed25519 key synthetic и не production publishing key, production public keyring отсутствует;
4. `git verify-tag v0.4.0` завершился `error: no signature found`;
5. финальный mandatory gate не имеет machine report, привязанного к commit/tree/manifest digest подписанного production tag;
6. `docs/T07_RELEASE_GATE.md` противоречит текущим evidence: в нём остались `179`, `38`, `21` и «DB matrix не запускалась», тогда как retained JSON/DB proof заявляют `198`, `48`, `22` и `25/25` на двух server engines.

## Исправленные High

| Finding | Статус | Доказательство |
|---|---|---|
| AUTH-01 — pre-hijacking через Telegram email | FIXED | Identity linking разделяет receipt и verified identity; auth regression исключает merge/side effect для неподтверждённого email. |
| AUTHZ-001 / WEB-01 — encoded-path RBAC bypass | FIXED | HTTP corpus проверяет canonical, encoded и double-encoded paths; deny не вызывает handler side effect. |
| AUTHZ-002 — fail-open operator permissions | FIXED | `Auth::canAdmin()` и route policy deny zero-row operator; owner остаётся единственным явным bypass. |
| DB-BL-01 / DB-BL-02 / PAY-04 / PAY-05 / PAY-01 (audit/15) — lost paid entitlement | FIXED | Economic action ID, additive deltas, subscription lock order и durable outbox; RETAINED SQLite и two-process InnoDB scenarios сохраняют add-ons/renewals. |
| 3XUI-01 / PR-05 — stored SSRF | FIXED | Central outbound policy блокирует private/reserved IPv4/IPv6, redirects, mixed DNS, rebinding и oversized responses до business side effects. |
| 3XUI-02 — credential reuse / downgrade | FIXED | Credentials bound к canonical authority; authority change требует re-auth, HTTP/TLS downgrade и credential forwarding запрещены. |
| 3XUI-04 — expiry без гарантированного revoke | FIXED | Durable desired/applied version, revocation lease и reconciliation; RETAINED SQLite/MySQL/MariaDB revoke contract проходит. |
| TG-02 — forum topic без chat scope | FIXED | Exact `(forum_chat_id, forum_topic_id)`, active staff mapping и quarantine legacy ambiguity; Telegram/support tests fail closed. |
| FUB-01 — update без publisher authenticity | FIXED | Ed25519 envelope, external keyring requirement, key lifecycle, manifest/payload/file hashes и anti-rollback; ZIP suite `48/48` RETAINED. Production key provisioning остаётся release blocker, но unsigned package больше не принимается. |
| INFRA-01 — unauthenticated web installer | FIXED | Fresh anonymous installer закрыт; one-time expiring bootstrap token хранится только как hash и не даёт state mutation при invalid/replay. |
| REL-01 — неатомарный import claim | FIXED | Conditional lease claim, checkpoints, bounded batches и stale recovery; RETAINED two-process import claim имеет одного владельца. |
| VPN-01 — parallel provisioning | FIXED | Per-access lease, stable remote idempotency key, desired-version fencing и notification guard; RETAINED server-engine test даёт один remote effect. |

## Оставшиеся High

| Finding | Статус | Доказательство |
|---|---|---|
| UPD-01 / FUB-03 / FUB-04 — updater serialization/atomicity | REGRESSION | Новый lock/checkpoint/signature code существует и canonical fixture проходит. Но фактические release-файлы `0.3.42` отличаются от fixture: реальный SQLite upgrade/signed-package path падает с `database table is locked`, а реальный server DDL не принимается MySQL/MariaDB из-за `row_number`/`column_number`. Обязательный production migration path не завершён, resulting schema не сравнима. |

Среди исходных 13 High нет `PARTIALLY FIXED` или `NOT FIXED`, но один High получил `REGRESSION`. Это самостоятельный production blocker, а не только недостаток release-процесса.

## Medium/Low

### Medium findings

| Finding | Статус | Regression test или техническое доказательство |
|---|---|---|
| AUTH-02 — login rate limit | FIXED | Atomic application limiter и N+1 deny без auth side effect. |
| AUTH-04 — OTP cooldown/mail abuse | FIXED | Atomic issuance/cooldown и parallel quota contract; лишняя отправка не создаётся. |
| AUTH-05 — recovery email без recent re-auth | FIXED | Mutation требует свежий re-auth proof; stale proof отклоняется. |
| AUTH-06 / CSPR-05 — reset не отзывает sessions/magic links | FIXED | `auth_epoch`, session registry и one-time capabilities делают старые sessions/tokens недействительными. |
| AUTH-07 / WEB-02 — auth mutation по GET/HEAD | FIXED | POST+CSRF обязателен; GET/HEAD не меняют auth state. |
| PAY-01 — webhook amplification | FIXED | Body/rate/provider-call budgets и duplicate webhook state machine. |
| PAY-02 — nonterminal поглощает terminal event | FIXED | Recoverable webhook принимает последующий terminal event и финализирует один раз. |
| PAY-03 — stale webhook claim | FIXED | Lease token/TTL и conditional stale takeover. |
| DB-BL-03 — duplicate catalog fulfilment | FIXED | Unique source order/economic action/outbox identity даёт один business effect при replay. |
| 3XUI-03 / DOS-02 — oversized HTTP response | FIXED | Bounded transport отклоняет limit+1 до JSON/business processing. |
| SUB-01 — self-declared HWID | NOT FIXED | Current `SubscriptionService` продолжает доверять client-controlled device headers; hash не делает источник доверенным. |
| SUB-02 — bearer token управляет devices | NOT FIXED | POST `/s/{token}/devices/{deviceId}/delete` остаётся доступным по subscription bearer context без user auth/step-up. |
| SUB-03 — plaintext subscription credentials | NOT FIXED | `vpn_accesses.raw_links` и `remote_subscription_url` сохраняются plaintext в DB/cache path. |
| TG-01 — forum sender role | FIXED | Active mapped staff + support grant проверяются fail closed. |
| TG-04 — Telegram throttling | FIXED | Per-user/action/callback quotas, concurrent N+1 deny и audit. |
| FUB-02 — ZIP resource exhaustion | FIXED | Entry/count/individual/total/ratio budgets, traversal/symlink/case-conflict corpus. |
| FUB-05 — settings backup раскрывает promo markers | FIXED | Safe settings export исключает secret markers; permission and manifest checks. |
| FUB-07 — oversized valid legacy SQLite | FIXED | File/table/row/cell/logical-byte/time budgets и resumable checkpoints. |
| FUB-08 — builder следует symlink | FIXED | Builder rejects symlink/outside-tree/special entries before artifact creation. |
| FUB-10 — media accumulation | FIXED | Durable reservation, global/admin count/byte/free-space quotas и reference-aware cleanup. |
| INFRA-02 / CSPR-07 — cron capability в URL/UI | FIXED | CLI cron primary path; legacy secret скрыт/hashed/revocable и invalid request не запускает jobs. |
| INFRA-03 / CSPR-01 — unsafe `.env` permissions | FIXED | Exclusive regular non-symlink create, mode 0600 verification, no secret stdout. |
| CSPR-02 — plaintext backup intermediates | FIXED | 0700 per-run private temp, 0600 files, normal/fault/stale cleanup. |
| CSPR-03 — unsafe decrypt output | FIXED | Existing/symlink targets refused; exclusive 0600 output; wrong password/partial failure leaves no plaintext. |
| BCAST-01 — broadcast delivery без atomic claim | FIXED | Migration `0.3.62`, conditional lease claim/finalize и RETAINED two-process server-engine test. Telegram Bot API ambiguity остаётся документированным at-least-once boundary, а не отсутствием atomic claim. |
| TICKET-01 — stale ticket snapshot | FIXED | Versioned state transition; close/reply race имеет одного победителя, loser conflict без message/notification. |
| DOS-01 — unbounded ticket history | FIXED | Cursor pagination, hard cap и quotas. |
| CRON-01 — нет wall-clock budget | NOT FIXED | `CronRunner::run()` всё ещё последовательно обходит общий task list под одним lock без общего deadline/cancellation budget. |
| ADMIN-01 — lost concurrent admin change | NOT FIXED | `adjustDays()`, `setExpiration()` и `updateLimits()` не принимают expected version/ETag; stale admin form может перетереть конкурентное решение. |
| BACKUP-01 — backup-name collision | FIXED | Random/UUID suffix и exclusive target; same-second backups получают разные paths. |

### Low findings

| Finding | Статус | Regression test или техническое доказательство |
|---|---|---|
| AUTH-03 — enumeration | FIXED | Generic observed responses для known/unknown account. |
| TG-03 — replay/idempotency | FIXED | UNIQUE `update_id`, callback action key и duplicate-update one-effect contract. |
| TG-05 — Telegram actor audit | FIXED | Allow/deny attribution хранит actor/action/reason без raw update/body/secrets. |
| FUB-06 — cleanup скрывает orphan | FIXED | Failure сохраняет path/retry evidence; успешный повтор удаляет тот же artifact. |
| FUB-09 / CSPR-04 — password отображается в TTY | PARTIALLY FIXED | CLI скрывает echo, поддерживает protected FD и не пишет password в обычный transcript, но PTY/signal regression для гарантированного восстановления echo после interruption отсутствует. |
| INFRA-04 — доверие любому X-Forwarded-For | NOT FIXED | `Web::ip()` при общем `TRUST_PROXY` всё ещё принимает первый XFF без trusted-proxy CIDR/chain policy. |
| CSPR-06 — OTP в `_old_input` | NOT FIXED | Recursive filter не deny-list’ит общие `code`, `otp`, `pin`, `verification_code`. |
| PRIV-01 — raw HWID storage/display | NOT FIXED | Raw client identifier продолжает сохраняться в `device_registrations.label` и доступен admin/backup path. |
| DOS-03 — unbounded Crypto Pay log | FIXED | Structured redaction/rotation/disk budget; raw invalid webhook body не логируется linearly. |

`REGRESSION` присвоен одной исходной High-карточке; `NO LONGER APPLICABLE` не присвоен ни одной карточке. Новые release-process проблемы перечислены отдельно и не подменяют исходную классификацию.

## T01–T20 status

Обозначения: `PASS*` — RETAINED machine report на canonical fixture; `PASS LIVE` — повторено 2026-08-31; `PRIOR FAIL` — сохранённый независимый прогон того же commit на реальном release `0.3.42`; `N/A` — измерение не относится к инварианту. Green canonical result не перекрывает failure реального migration input.

| Task | Implemented | Tests | SQLite | MySQL | Concurrency | Fault injection | Definition of Done | Status |
|---|---|---|---|---|---|---|---|---|
| T01 canonical path/RBAC | Yes | HTTP/RBAC PASS* | PASS* | schema PASS* | N/A | deny/no-side-effect PASS* | Доказан локально | VERIFIED |
| T02 bootstrap/cron capabilities | Yes | installer/cron PASS* | PASS* | schema PASS* | cron lock PASS* | invalid/replay PASS* | Доказан локально | VERIFIED |
| T03 outbound policy | Yes | SSRF/TLS/size corpus PASS* | N/A | N/A | DNS rebind PASS* | redirect/oversize PASS* | Доказан | VERIFIED |
| T04 Telegram support auth | Yes | Telegram/support PASS* | PASS* | schema PASS* | exact scope/quota PASS* | deny/no-effect PASS* | Server schema parity есть | VERIFIED |
| T05 identity/session recovery | Yes | auth/security PASS* | PASS* | schema PASS* | OTP/recovery races PASS* | revoke/retry PASS* | Server schema parity есть | VERIFIED |
| T06 finance/health truth | Yes | finance/observability PASS* | PASS* | schema PASS* | bounded reads PASS* | dependency 503 PASS* | Валюты не суммируются | VERIFIED |
| T07 P0 CI/release gate | Yes | Canonical: SQLite 198/198 ×2, DB 25/25 ×4; real legacy: 17/22, 47/48, 24/25 | PRIOR FAIL | PRIOR FAIL MySQL+MariaDB | canonical critical matrix PASS* | canonical deadlock/exhaustion PASS* | Реальный upgrade красный; tagged release workflow SQLite-only | FAILED GATE |
| T08 economic action ledger | Yes | payments/concurrency PASS* | PASS* | critical PASS* | add-ons/renew/promo PASS* | verify/commit crash PASS* | Один action/effect | VERIFIED |
| T09 webhook/catalog state machine | Yes | payments/concurrency PASS* | PASS* | critical PASS* | duplicate/stale PASS* | verification/commit PASS* | Recoverable/idem | VERIFIED |
| T10 provision/revoke leases | Yes | three_x_ui/concurrency PASS* | PASS* | critical PASS* | provision/revoke PASS* | remote/revoke crashes PASS* | Version fenced | VERIFIED |
| T11 signed/recoverable updater | Yes | Canonical ZIP 48/48 PASS*; real legacy signed path 47/48 PRIOR FAIL | PRIOR FAIL | Real DDL FAIL LIVE | updater lock PASS* | canonical checkpoints PASS* | Реальный upgrade не завершён; production key отсутствует | REGRESSION / FAILED GATE |
| T12 Telegram inbox/throttle/audit | Yes | Telegram 9/9 PASS* | PASS* | duplicate-update critical PASS* | replay/quota PASS* | retry/deny PASS* | Raw payload не хранится | VERIFIED |
| T13 backup/import/media | Yes | ZIP subset PASS* | PASS* | import claim critical PASS* | import/path claims PASS* | backup/import cleanup PASS* | Нет PTY signal proof | PARTIALLY VERIFIED |
| T14 financial register | Yes | finance 8/8 PASS* | PASS* | schema/parity PASS* | consistent read PASS* | CSV/rollback PASS* | 5 payable kinds, currency-safe | VERIFIED |
| T15 support queue | Yes | support 9/9 PASS* | PASS* | close/reply critical PASS* | close/reply PASS* | outbox failure PASS* | 409/no loser effect | VERIFIED |
| T16 observability | Yes | observability 5/5 PASS* | PASS* | schema PASS* | bounded metrics PASS* | heartbeat/SQLite busy PASS* | Bounded/redacted | VERIFIED |
| T17 product activation | Yes | product 11/11 PASS* | PASS* | schema PASS* | duplicate event PASS* | retry-after-commit PASS* | Sensitive context denied | VERIFIED |
| T18 subscription formats/rules | Yes | subscriptions 6/6 PASS* | PASS* | schema PASS* | version save PASS* | atomic rollback PASS* | Golden outputs stable | VERIFIED |
| T19 2FA/sessions/audit/API design | Yes | security 7/7 PASS* | PASS* | schema PASS* | recovery one-winner PASS* | invalid/revoke PASS* | API remains route-closed | VERIFIED |
| T20 recurring billing pilot | Yes | recurring 16/16 PASS* | PASS* | duplicate-cron critical PASS* | duplicate charge PASS* | timeout/crash/grace PASS* | Feature default-off; real provider NOT RUN | VERIFIED PILOT / EXTERNAL LIMITATION |

`Implemented=Yes` не означает production approval. T07 и T11 не выполнили Definition of Done на фактическом legacy input; T13 имеет отдельное ограничение PTY/signal proof.

## Regression findings

### REG-FINAL-01 — canonical legacy fixtures маскируют broken production upgrade

- Severity: **High / исходный finding REGRESSION / release blocker**.
- `tests/Fixtures/0.3.42/` отличается от фактического release `0.3.42` для `schema.sql`, `schema.sqlite.sql` и `seed.sql`; совпадает только `seed.sqlite.sql`.
- Canonical fixture проходит, но с реальными файлами PRIOR LIVE: SQLite DB suite `17/22`, signed ZIP path `47/48`, MySQL и MariaDB `24/25`; SQLite фиксирует `database table is locked` после начала DB-фазы.
- В текущем аудите отдельно повторено: фактический legacy `schema.sql` не инициализируется ни на MySQL 8.4.11, ни на MariaDB 11.4.12 (`ERROR 1064`) из-за неэкранированных `row_number`/`column_number`.
- Следствие: заявленный min app version `0.3.42` не имеет проходящего production migration path; High `UPD-01 / FUB-03 / FUB-04` классифицирован как `REGRESSION`.

### REG-FINAL-02 — tagged release workflow не требует full DB matrix

- Severity: **High / release blocker**.
- Общий `.github/workflows/ci.yml` корректно имеет финальный job, зависящий от SQLite и MySQL-family matrix.
- Но `.github/workflows/release.yml`, который строит artifact по tag, запускает только `php tests/release-gate.php --target=sqlite` и не имеет dependency на MySQL/MariaDB gate.
- Дополнительно clean-environment запуск `tests/ci/run-database-compose.sh` для одного engine зависит от Compose variables второго engine; воспроизводимый локальный server gate требует предварительно выставленного окружения.

### REG-FINAL-03 — production publisher trust chain отсутствует

- Severity: **High / release blocker**.
- `release.json.key_id = rc-0.4.0-local-evidence`.
- `docs/RELEASE_PROVENANCE.md` прямо указывает, что key synthetic и не production publishing key.
- В workspace/payload нет внешнего trusted production keyring; Ed25519 signature текущего outer package независимо проверить невозможно.
- Updater fail-closed, поэтому это не signature bypass. Это отсутствие готового production trust anchor и production-signed artifact.

### REG-FINAL-04 — tag не имеет криптографической подписи

- Severity: **High / release blocker**.
- Tag `v0.4.0` annotated и указывает на нужный commit, но `git verify-tag v0.4.0` возвращает `error: no signature found`.
- Это противоречит задокументированному workflow `git tag -s` и не даёт publisher provenance для production publication.

### REG-FINAL-05 — retained gate evidence не идентифицирует tested tree

- Severity: **Medium / release blocker по Definition of Done**.
- Шесть aggregate JSON находятся в tag и имеют manifest hash тестового набора, но не содержат commit SHA, Git tree hash или release manifest digest.
- Они доказывают, что какой-то tree с тем же test manifest прошёл заявленные runtimes, но не дают независимой криптографической связи с окончательным commit `a0208b...`.
- Нужен повтор gate от подписанного production tag либо reports с explicit commit/tree/manifest identity.

### REG-FINAL-06 — release-gate документация устарела и противоречива

- Severity: **Medium / documentation regression**.
- `docs/T07_RELEASE_GATE.md` заявляет `179` SQLite tests, ZIP `38/38`, DB SQLite `21/21` и отсутствие DB matrix.
- `docs/evidence/0.4.0/*.json` и `docs/DB_RUNTIME_PROOF.md` заявляют `198`, `48`, `22` и server DB `25/25`.
- Код/manifest не сломан, но оператор не может однозначно определить authoritative release evidence.

### Git history/diff boundary

Portable candidate содержит один root commit без parent. Tag annotation и `docs/RELEASE_PROVENANCE.md` честно фиксируют, что pre-RC T01–T20 history unavailable. Поэтому реальный modernization diff `0.3.42 → T01…T20` из этого git repository восстановить нельзя. Проверка выполнена finding-by-finding по исходному audit, current code, migrations и tests; отсутствие history не заменено вымышленными commits.

### Проверка заданных классов регрессий

| Класс | Результат |
|---|---|
| Authorization bypass | Не воспроизведён; canonical/RBAC и Telegram permission corpus PASS*. |
| Broken migration | **ВОСПРОИЗВЕДЁН / REGRESSION.** Canonical fixture зелёная, реальный `0.3.42` SQLite upgrade падает с `database table is locked`; фактический server `schema.sql` падает на MySQL/MariaDB на `row_number`/`column_number`. |
| Duplicated payment | Не воспроизведён в duplicate webhook/economic action/recurring tests*. |
| Lost entitlement | Не воспроизведён; additive deltas/renewals PASS* на SQLite и server DB. |
| Provisioning race | Не воспроизведён; one remote effect/notification PASS*. |
| Leaked secret | Package/source scan чист; production filesystem/logs NOT RUN. |
| Deadlock | RETAINED InnoDB report заявляет реальный deadlock, bounded retry/rollback/exhaustion; текущий live rerun NOT RUN. |
| SQLite/MySQL parity | Fresh latest parity подтверждена. Реальный legacy-to-latest parity **FAIL/NOT REACHED**: ни SQLite, ни server path не достигают сравнимого latest schema. |
| Incompatible subscription output | Mihomo/sing-box/Xray golden outputs `6/6` PASS*. |
| Telegram regression | Auth/replay/throttle/ticket/atomic broadcast claim PASS*; ambiguous `Telegram accepted → response lost` остаётся at-least-once limitation. |
| Performance degradation | Не доказано и не опровергнуто: load/latency/query-plan baseline отсутствует. CRON-01 остаётся NOT FIXED. |

## Migration status

### Fresh install → latest schema

| Engine | Result | Evidence |
|---|---|---|
| SQLite 3.51.0 | PASS LIVE | Canonical schema+seed применены дважды: 92 tables, FK errors 0, integrity `ok`, 3 plans. |
| MySQL 8.4.11 | PASS LIVE | Canonical schema+seed применены дважды: 92 tables, non-InnoDB 0, 128 FK, 3 plans. |
| MariaDB 11.4.12 | PASS LIVE | Canonical schema+seed применены дважды: 92 tables, non-InnoDB 0, 128 FK, 3 plans. |

`VERSION=0.4.0`, `SCHEMA_VERSION=0.3.62`, latest migration `0.3.62_broadcast_delivery_leases.sql` и signed manifest согласованы.

### 0.3.42 → все новые migrations → latest schema

Есть два разных входа, которые нельзя смешивать:

| Input | SQLite | MySQL 8.4.11 | MariaDB 11.4.12 | Resulting schema vs fresh |
|---|---|---|---|---|
| Canonical `tests/Fixtures/0.3.42/` | PASS LIVE: 20 migrations дважды, 92 tables, FK 0, integrity `ok`, synthetic business row сохранён | 25/25 PASS* | 25/25 PASS* | SQLite semantic diff 0; server parity PASS* |
| Фактические release-файлы `0.3.42` | PRIOR FAIL: DB `17/22`, signed ZIP `47/48`, `database table is locked` | FAIL LIVE: legacy initialization `ERROR 1064` у `row_number`/`column_number`; PRIOR gate `24/25` | FAIL LIVE: та же DDL ошибка; PRIOR gate `24/25` | **NOT REACHED** |

Fixture provenance check: `schema.sql`, `schema.sqlite.sql` и `seed.sql` в test fixture не совпадают с реальным release archive; совпал только `seed.sqlite.sql`. Поэтому зелёный canonical path не является доказательством upgrade с объявленного `min_app_version=0.3.42`.

Статус migration path: **FAIL**. Fresh install latest проходит, но обязательный released `0.3.42 → 0.4.0` не проходит ни SQLite gate, ни server-engine gate; resulting schemas для реального пути сравнить невозможно.

## SQLite/MySQL status

| Контур | Результат | Proof boundary |
|---|---|---|
| Product PHP 8.3.33 lint | 214/214 PASS LIVE | Реальный payload без tests. |
| PHP 8.2.32 + SQLite mandatory | 198/198 PASS* | RETAINED, не live; report не содержит commit/tree identity. |
| PHP 8.3.31 + SQLite mandatory | 198/198 PASS* | RETAINED, не live; report не содержит commit/tree identity. |
| SQLite fresh/repeat latest | PASS LIVE | 92 tables; FK 0; integrity `ok`. |
| SQLite canonical fixture upgrade | PASS LIVE | 92 tables; 0 schema diff/FK errors; business row preserved; не фактический release input. |
| SQLite real `0.3.42` upgrade | 17/22 FAIL; signed path 47/48 FAIL (PRIOR LIVE) | `database table is locked`; latest/resulting-schema comparison NOT REACHED. |
| MySQL 8.4.11 fresh/repeat | PASS LIVE | 92 InnoDB tables; 128 FK; seed stable. |
| MariaDB 11.4.12 fresh/repeat | PASS LIVE | 92 InnoDB tables; 128 FK; seed stable. |
| MySQL 8.4.11 canonical DB gate | 25/25 × PHP 8.2/8.3 PASS* | RETAINED exact versions; current live full suite NOT RUN. |
| MariaDB 11.4.12 canonical DB gate | 25/25 × PHP 8.2/8.3 PASS* | RETAINED exact versions; current live full suite NOT RUN. |
| MySQL 8.4.11 real legacy input | FAIL LIVE; PRIOR gate 24/25 | Legacy `schema.sql` syntax error; upgrade/latest parity NOT REACHED. |
| MariaDB 11.4.12 real legacy input | FAIL LIVE; PRIOR gate 24/25 | Legacy `schema.sql` syntax error; upgrade/latest parity NOT REACHED. |

Итог SQLite/MySQL parity: **fresh latest PASS; released legacy upgrade FAIL**. Retained canonical reports не закрывают реальный release path.

## Concurrency status

Все строки `PASS*` ниже основаны на RETAINED process-level reports/docs; они не были повторно запущены в текущем turn.

| Сценарий | SQLite/fake | MySQL 8.4 / MariaDB 11.4 | Вывод |
|---|---|---|---|
| Duplicate webhook | PASS* | PASS* | Один terminal/business effect. |
| Parallel add-ons | PASS* | PASS* | Device/traffic deltas не теряются. |
| Parallel renewal | PASS* | PASS* | Два renewal `+60`; renewal+promo additive. |
| Parallel provisioning | PASS* | PASS* | Один remote effect/notification. |
| Parallel revoke | PASS* | PASS* | Desired-version/five-scenario contract. |
| Telegram replay | PASS* | PASS* | Один update/action effect. |
| Broadcast workers | PASS* | PASS* | Непересекающиеся claims; stale lease reclaim. Exactly-once после ambiguous remote accept невозможен. |
| Ticket close/reply | PASS* | PASS* | Один winner; loser без side effects. |
| Updater lock | PASS* | DB claim schema PASS* | In-process, OS/DB и separate-process serialization. |
| Import claim | PASS* | PASS* | Один claim; stale recovery. |

Retained InnoDB proof также заявляет deterministic deadlock, rollback каждого failed attempt, ровно 3 attempts, отсутствие duplicate increment и durable `retry_exhausted` для driver code 1205.

## Fault injection status

| Точка падения | Результат | Остаточный риск |
|---|---|---|
| После payment verification | PASS* — recoverable state, no duplicate effect | Final signed-tag rerun required. |
| После payment DB commit | PASS* — retry/reconcile idempotent | Real provider NOT RUN. |
| Во время provisioning | PASS* — lease/desired state survives | Real 3X-UI NOT RUN. |
| После remote provisioning | PASS* — remote id/reconcile avoids duplicate notify | Provider ambiguity remains deployment-dependent. |
| Во время revoke | PASS* — pending/partial/stale recovery | Real 3X-UI NOT RUN. |
| Во время backup | PASS* — private temp/checkpoint/cleanup recovery | Production filesystem/aaPanel NOT RUN. |
| Во время updater | Canonical checkpoint faults PASS*; real legacy signed path FAIL | Production migration input, key/trust chain и tagged full-matrix gate не закрыты. |
| Во время recurring charge | PASS* — timeout/crash/grace/reconcile | Real YooKassa recurring capability NOT RUN; feature default-off. |

## Security status

| Corpus | Result |
|---|---|
| Encoded paths / canonical path | PASS* |
| RBAC deny-by-default / no side effect | PASS* |
| SSRF private/reserved IPv4/IPv6/mixed DNS | PASS* |
| Redirects / credential authority | PASS* |
| DNS rebinding / IP pinning | PASS* |
| Oversized HTTP response | PASS* |
| ZIP traversal / absolute/backslash / symlink / case duplicate / bomb | PASS* (`48/48` ZIP suite aggregate) |
| Session revoke / auth epoch / one-time capabilities | PASS* |
| OTP throttling / concurrent issuance | PASS* |
| Telegram roles / composite forum scope / audit | PASS* |
| Package private key/token/debug scan | PASS LIVE — candidates 0 |
| Production secrets/logs/proxy/aaPanel | NOT RUN |

## Release blockers

1. **RB-FINAL-01 — broken released `0.3.42 → 0.4.0` migration path.** Реальный SQLite input падает с `database table is locked`; фактический server DDL не принимается MySQL/MariaDB из-за `row_number`/`column_number`. Исправить production migration/init path и добиться fresh/repeat/upgrade/schema-parity на фактических release-файлах; отсутствие DB service должно быть FAIL, не SKIP.
2. **RB-FINAL-02 — legacy test fixtures не представляют release `0.3.42`.** Заменить/перегенерировать fixture из проверяемого release archive, закрепить hashes/provenance и повторить SQLite signed-package path, MySQL 8.4.11 и MariaDB 11.4.12. Canonical-only green reports недействительны как upgrade proof.
3. **RB-FINAL-03 — tagged release workflow не требует full DB matrix.** Artifact-build job должен зависеть от успешных PHP 8.2/8.3 × SQLite/MySQL/MariaDB gates; текущий `.github/workflows/release.yml` запускает только SQLite. Clean-environment Compose wrapper также должен запускать каждый engine без неявных variables другого engine.
4. **RB-FINAL-04 — нет production publisher key chain.** Создать/использовать offline production Ed25519 publishing key, provision trusted external public keyring, пересобрать и независимо проверить package. Synthetic `rc-0.4.0-local-evidence` недопустим как production key.
5. **RB-FINAL-05 — tag `v0.4.0` unsigned.** Выпуск должен исходить из криптографически подписанного production tag/ref; `git verify-tag` обязан пройти. Нельзя молча объявить текущий unsigned tag production provenance.
6. **RB-FINAL-06 — final gate не привязан к выпускаемому tree.** Повторить mandatory matrix от подписанного production tag и сохранить reports с commit SHA, tree hash или release manifest digest. Нужны 0 FAIL, 0 SKIP, 0 XFAIL/XPASS.
7. **RB-FINAL-07 — contradictory release evidence documentation.** Перед публикацией согласовать `docs/T07_RELEASE_GATE.md`, `docs/DB_RUNTIME_PROOF.md` и machine reports; authoritative counts, fixture provenance и runtime status должны быть однозначны.

Оставшиеся исходные Medium/Low — SUB-01, SUB-02, SUB-03, CRON-01, ADMIN-01, INFRA-04, CSPR-06, PRIV-01 и partial FUB-09/CSPR-04 — не скрыты. После снятия release blockers они потребуют отдельного письменного risk acceptance; recurring billing должен оставаться default-off до provider/deployment validation.

## Можно ли выпускать production release

Нет. Модернизация устранила 12 из 13 исходных High, но updater/migration finding получил `REGRESSION`: заявленный released `0.3.42 → 0.4.0` path не проходит. Дополнительно отсутствуют обязательная full-DB dependency tagged workflow, production authenticity и привязанная к выпускаемому tree evidence chain. До закрытия RB-FINAL-01–RB-FINAL-07 выпускать `0.4.0` как production release нельзя.

NOT RELEASE READY
