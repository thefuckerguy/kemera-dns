# Финальный regression-аудит модернизации T01–T20

Дата проверки: 2026-08-28

Проверенный checkout: `vpn-cabinet-aaPanel-v0.3.42`, branch `codex/reg-03`, HEAD `fcff038`

Заявленная версия приложения: `0.4.0`

Заявленная версия схемы: `0.3.61`

## Executive summary

Проверка выполнена как независимый regression-аудит без исправления продукта. Сопоставлены все 52 finding-карточки исходного `audit/23-final-project-audit.md`, текущий код, обе canonical schema, migrations, доступная git history и тесты. Наличие нового класса или таблицы само по себе не принималось за исправление: статус `FIXED` присваивался только при воспроизводимом regression test либо при проверяемом техническом инварианте.

Итог по исходным findings:

| Severity | FIXED | PARTIALLY FIXED | NOT FIXED | REGRESSION | NO LONGER APPLICABLE | Всего |
|---|---:|---:|---:|---:|---:|---:|
| High | 9 | 4 | 0 | 0 | 0 | 13 |
| Medium | 24 | 1 | 5 | 0 | 0 | 30 |
| Low | 5 | 1 | 3 | 0 | 0 | 9 |
| **Итого** | **38** | **6** | **8** | **0** | **0** | **52** |

Модернизация существенно закрыла исходную P0-поверхность: canonical path/RBAC, installer bootstrap, SSRF/redirect/rebinding/response budgets, identity recovery, Telegram authorization, economic action/webhook/provisioning state machines, signed updater, backup/import safety, ticket conflicts и большую часть observability/security platform имеют исполняемые доказательства.

Тем не менее текущий checkout нельзя выпускать:

1. обязательный SQLite release gate красный на PHP 8.2 и PHP 8.3: `187 PASS / 5 FAIL` из 192 тестов; все пять отказов находятся в ZIP/updater suite;
2. `SCHEMA_VERSION=0.3.61`, но присутствует новая migration `0.3.62_broadcast_delivery_leases.sql`; release builder такую комбинацию отклоняет;
3. текущие MySQL 8.4 и MariaDB 11.4 suites не запущены из-за отсутствия тестовых DB-параметров; старые отчёты `21/21` предшествуют текущим изменениям broadcast/revoke и не доказывают этот checkout;
4. release provenance непригоден для выпуска: история начинается с импортированного post-modernization baseline, рабочее дерево содержит незакоммиченные изменения и untracked migration, release tag отсутствует, commit SHA в release metadata не зафиксирован.

### Границы доказательств

- Выполнены release gates на PHP 8.2.32 и PHP 8.3.31 с SQLite, lint всех 272 PHP-файлов и legacy suite.
- Оба legacy запуска: `OK: 350 tests`.
- SQLite: 13 из 14 именованных suites зелёные; единственный красный suite — `zip` (`37/42`). `db_sqlite`: `22/22`.
- MySQL/MariaDB: текущий результат — `NOT RUN`, а не `PASS`. Preflight корректно завершился ошибкой из-за отсутствия `TEST_MYSQL_*` и не сделал silent skip.
- Production DB, provider APIs, Telegram, реальные secrets, filesystem/aaPanel и нагрузка не проверялись. Использовались synthetic fixtures и fake/loopback providers.
- `git diff --check` прошёл; source scan не обнаружил private key, provider token или debug calls. Это не является проверкой production secrets или production logs.

## Исправленные High

| Finding | Статус | Доказательство |
|---|---|---|
| AUTH-01 — pre-hijacking через Telegram email | FIXED | Identity-linking требует подтверждённого контекста; regression tests проверяют конфликт, generic flow и отсутствие неверного merge/side effect. |
| AUTHZ-001 / WEB-01 — encoded-path RBAC bypass | FIXED | HTTP corpus проходит canonical, encoded и double-encoded paths; deny даёт 403 и не вызывает handler side effect. |
| AUTHZ-002 — fail-open operator permissions | FIXED | Zero-row operator закрывается deny-by-default; owner policy отделена, отрицательные side effects проверены. |
| 3XUI-01 / PR-05 — stored SSRF | FIXED | Outbound corpus блокирует private/reserved IPv4/IPv6, mixed DNS, redirect, rebinding и remote subscription URL; разрешённый loopback transport контролируется fixture. |
| 3XUI-02 — reuse credentials / transport downgrade | FIXED | Credentials bound к authority; TLS-off и cross-authority redirects отклоняются, credential forwarding запрещён. |
| TG-02 — forum topic без chat scope | FIXED | Авторизация использует composite `(chat_id, topic_id)`; ambiguous legacy mapping fail-closed, actor записывается. |
| FUB-01 — update без publisher authenticity | FIXED | Positive Ed25519 envelope, unknown/revoked/wrong key, unsigned и modified payload tests проходят. Пять текущих ZIP failures не обходят подпись и fail-closed, но блокируют T11 gate отдельно. |
| INFRA-01 — unauthenticated web installer | FIXED | Fresh `/install` без bootstrap закрыт; bootstrap одноразовый/сроковый, invalid request не меняет состояние. |
| REL-01 — неатомарный legacy import claim | FIXED | Claim/recovery выполнены короткими conditional transitions; concurrent import claim и stale recovery имеют regression tests. |

## Оставшиеся High

Ни одна исходная High-карточка не доказана как полностью неисправленная, но четыре имеют только частичное доказательство для текущего release candidate.

| Finding | Статус | Почему не FIXED |
|---|---|---|
| DB-BL-01 / DB-BL-02 / PAY-04 / PAY-05 / PAY-01 (audit/15) — lost paid entitlement | PARTIALLY FIXED | SQLite tests подтверждают action ID, additive delta, outbox, parallel add-ons/renewal/promo и crash recovery. Текущий MySQL/MariaDB concurrency/fault suite не выполнен, поэтому production-engine guarantee отсутствует. |
| 3XUI-04 — expiry без гарантированного revoke | PARTIALLY FIXED | Desired-version lease, `revocation_pending`, retry/reconcile и пятисценарный process-shared fake проходят на SQLite. Обновлённый revoke contract не прогнан на MySQL/MariaDB. |
| VPN-01 — parallel provisioning | PARTIALLY FIXED | На SQLite два исполнителя дают один remote effect и одну notification; stale/after-remote recovery проходит. MySQL conditional-update/locking parity текущего checkout не проверена. |
| UPD-01 / FUB-03 / FUB-04 — updater serialization/atomicity | PARTIALLY FIXED | Signature, OS+DB lock, staged install, recovery state и fault checkpoints проходят. Но обязательный updater/ZIP suite имеет пять failures, version/migration contract нарушен, а DB-install path на текущих MySQL/MariaDB не проверен. |

## Medium/Low

### Medium findings

| Finding | Статус | Regression test или техническое доказательство |
|---|---|---|
| AUTH-02 — login rate limit | FIXED | Application limiter и race-safe quota проверены; N+1 блокируется без auth side effect. |
| AUTH-04 — OTP cooldown/mail abuse | FIXED | Atomic issuance/cooldown и parallel issuance tests проходят; лишняя отправка не создаётся. |
| AUTH-05 — recovery email без recent re-auth | FIXED | HTTP/service tests требуют recent re-auth и отклоняют stale proof. |
| AUTH-06 / CSPR-05 — reset не отзывает sessions/magic links | FIXED | `auth_epoch`, session registry и one-time capability tests подтверждают revoke старых sessions/tokens. |
| AUTH-07 / WEB-02 — auth mutation по GET/HEAD | FIXED | Route tests требуют POST+CSRF; GET/HEAD не меняют auth state. |
| PAY-01 — webhook resource amplification | FIXED | Body/rate/provider budgets и duplicate webhook tests ограничивают verification work. |
| PAY-02 — nonterminal поглощает terminal event | FIXED | Recoverable state machine принимает последующий terminal event и финализирует один раз. |
| PAY-03 — stale webhook claim | FIXED | Lease/stale takeover conditional tests проходят. |
| DB-BL-03 — duplicate catalog fulfilment | FIXED | Unique fulfilment/action/outbox path подтверждает один business effect при replay. |
| 3XUI-03 / DOS-02 — oversized response | FIXED | Bounded HTTP transport отклоняет oversized body до обработки. |
| SUB-01 — self-declared HWID | NOT FIXED | `SubscriptionService::registerDevice()` по-прежнему принимает client-controlled identifier headers; hash не превращает самодекларацию в доверенный device identity. |
| SUB-02 — bearer token управляет devices | NOT FIXED | Device deletion остаётся доступным через subscription bearer context без отдельной user authentication/step-up. CSRF не исправляет bearer authorization boundary. |
| SUB-03 — plaintext subscription credentials | NOT FIXED | `vpn_accesses.raw_links` и remote subscription material остаются plaintext в DB/cache contract. |
| TG-01 — forum sender role | FIXED | Active support grant + Telegram actor mapping проверяются fail-closed. |
| TG-04 — Telegram throttling | FIXED | Per-user/action quotas, concurrent N+1 и deny audit проходят. |
| FUB-02 — ZIP resource exhaustion | FIXED | Entry/count/size/ratio budgets и ZIP bomb corpus проходят. |
| FUB-05 — settings backup раскрывает promo markers | FIXED | Safe settings export excludes secret markers; encrypted path/permissions tests проходят. |
| FUB-07 — oversized valid legacy SQLite | FIXED | Import size/table/row budgets и bounded validation tests проходят. |
| FUB-08 — builder следует symlink | FIXED | Symlink/outside-tree builder corpus отклоняется. |
| FUB-10 — media accumulation | FIXED | Quota/retention/cleanup inventory tests подтверждают bounded storage. |
| INFRA-02 / CSPR-07 — cron capability в URL/UI | FIXED | CLI cron является основным path; legacy secret hidden/hashed/revocable, invalid web request не запускает jobs. |
| INFRA-03 / CSPR-01 — небезопасные `.env` permissions | FIXED | Installer использует restrictive create/permission checks; технический mode invariant проверяется tests. |
| CSPR-02 — plaintext backup intermediates | FIXED | Private temp lifecycle, no-follow/exclusive files, 0600 и fault cleanup tests проходят. |
| CSPR-03 — unsafe decrypt output | FIXED | Exclusive/no-follow output и permissions tests исключают overwrite/symlink target. |
| BCAST-01 — broadcast delivery без atomic claim | PARTIALLY FIXED | Текущий незакоммиченный lease state machine даёт один send при двух workers и восстанавливает stale claim. После `Telegram accepted → timeout/crash` fake фиксирует два accepted sends: delivery остаётся at-least-once. Кроме того, migration `0.3.62` не согласована с version/release path и MySQL не прогнан. |
| TICKET-01 — stale ticket snapshot | FIXED | Close/reply race имеет одного победителя; проигравший получает conflict/409 без message/notification side effect. |
| DOS-01 — unbounded ticket history | FIXED | Cursor pagination и bounded history tests проходят. |
| CRON-01 — нет wall-clock budget | NOT FIXED | `CronRunner::run()` по-прежнему выполняет task list последовательно под одним lock без общего deadline/cancellation budget. |
| ADMIN-01 — lost concurrent admin change | NOT FIXED | `SubscriptionAdminService::adjustDays()`, `setExpiration()` и `updateLimits()` не принимают expected version/CAS; absolute updates могут перетереть конкурентное решение. |
| BACKUP-01 — backup-name collision | FIXED | Имена содержат случайный/UUID suffix, target создаётся exclusive; коллизия одной секунды не переиспользует файл. |

### Low findings

| Finding | Статус | Regression test или техническое доказательство |
|---|---|---|
| AUTH-03 — enumeration | FIXED | Generic auth/recovery responses проходят comparison tests. |
| TG-03 — replay/idempotency | FIXED | UNIQUE `update_id`, retry semantics и duplicate update one-effect tests проходят. |
| TG-05 — Telegram actor audit | FIXED | Allow/deny audit attributed к actor и не содержит raw payload/secrets. |
| FUB-06 — cleanup error скрывает orphan | FIXED | Cleanup failure формирует явный recovery/inventory state и повторяемую очистку. |
| FUB-09 / CSPR-04 — password отображается в TTY | PARTIALLY FIXED | CLI использует `stty -echo`, shutdown restore и password FD, но отсутствует PTY/signal regression test, доказывающий восстановление echo при interruption. |
| INFRA-04 — trust любого X-Forwarded-For | NOT FIXED | `Web::ip()` доверяет первому XFF при общем `TRUST_PROXY`; allowlist trusted proxy CIDR отсутствует. |
| CSPR-06 — OTP в `_old_input` | NOT FIXED | `Web::filterOldInput()` фильтрует `_`, `password`, `token`, `secret`, `api_key`, но не общие `code`, `otp`, `pin`, `verification_code`. |
| PRIV-01 — raw HWID storage/display | NOT FIXED | Raw client identifier продолжает сохраняться как device label; минимизированный hash существует отдельно и не устраняет raw value. |
| DOS-03 — unbounded Crypto Pay log | FIXED | Webhook logging переведён на bounded/redacted structured logging с rotation/size controls; regression test не допускает raw body. |

`REGRESSION` и `NO LONGER APPLICABLE` среди исходных 52 findings не присвоены: новые release regressions перечислены отдельно ниже и не подменяют исходную классификацию.

## T01–T20 status

Обозначения: `PASS` — проверено в этом checkout; `NOT RUN` — тест существует, но текущий запуск отсутствует; `N/A` — отдельный engine/concurrency/fault dimension не требуется для заявленного инварианта; `PARTIAL` — часть DoD доказана, но release-grade evidence неполно.

| Task | Implemented | Tests | SQLite | MySQL | Concurrency | Fault injection | Definition of Done | Status |
|---|---|---|---|---|---|---|---|---|
| T01 canonical path/RBAC | Yes | HTTP/RBAC corpus PASS | PASS | NOT RUN | N/A | deny side effects PASS | Yes, local | VERIFIED |
| T02 bootstrap/cron capabilities | Yes | installer/cron PASS | PASS | NOT RUN | cron lock PASS | invalid/replay PASS | Yes, local | VERIFIED |
| T03 outbound policy | Yes | SSRF/TLS/size corpus PASS | N/A | N/A | DNS rebind PASS | redirect/oversize PASS | Yes | VERIFIED |
| T04 Telegram support auth | Yes | Telegram auth PASS | PASS | NOT RUN | quota/replay PASS | deny/no-effect PASS | Partial: DB parity absent | PARTIALLY VERIFIED |
| T05 identity/session recovery | Yes | auth/security PASS | PASS | NOT RUN | OTP/recovery races PASS | revoke/retry PASS | Partial: DB parity absent | PARTIALLY VERIFIED |
| T06 finance/health truth | Yes | finance/observability PASS | PASS | NOT RUN | action reads PASS | dependency 503 PASS | Partial: DB parity absent | PARTIALLY VERIFIED |
| T07 P0 CI/regression gate | Yes | 187/192; 5 FAIL | **FAIL** | **NOT RUN** | harness PASS | harness PASS | **No** | **FAILED GATE** |
| T08 economic action ledger | Yes | payments/concurrency PASS | PASS | NOT RUN | add-on/renew/promo PASS | verify/commit crash PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T09 webhook/catalog state machine | Yes | payments/concurrency PASS | PASS | NOT RUN | duplicate/stale PASS | verification/commit PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T10 provision/revoke leases | Yes | provisioning/concurrency PASS | PASS | NOT RUN | provision/revoke PASS | remote/revoke crashes PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T11 signed/recoverable updater | Yes | zip 37/42 | **FAIL** | NOT RUN | updater locks PASS | phase checkpoints PASS | **No** | **FAILED GATE** |
| T12 Telegram inbox/throttle/audit | Yes | Telegram suite PASS | PASS | NOT RUN | replay/quota PASS | retry/deny PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T13 backup/import safety | Yes | backup/import tests PASS | PASS | N/A | unique claim/path PASS | backup/import cleanup PASS | Partial: no PTY signal proof | PARTIALLY VERIFIED |
| T14 financial register | Yes | finance/export PASS | PASS | NOT RUN | ledger consistency PASS | CSV/rollback PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T15 support queue | Yes | support/HTTP PASS | PASS | NOT RUN | close/reply PASS | outbox failure PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T16 observability | Yes | observability PASS | PASS | NOT RUN | bounded metrics PASS | heartbeat/SQLite busy PASS | Yes, local | VERIFIED |
| T17 product activation | Yes | product suite PASS | PASS | NOT RUN | duplicate event PASS | retry-after-commit PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T18 subscription formats/rules | Yes | golden/rules PASS | PASS | NOT RUN | version save PASS | atomic rollback PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T19 2FA/sessions/audit/API design | Yes | security/HTTP PASS | PASS | NOT RUN | recovery one-winner PASS | invalid/revoke PASS | Partial: MySQL absent | PARTIALLY VERIFIED |
| T20 recurring billing pilot | Yes | recurring tests PASS | PASS | NOT RUN | duplicate charge PASS | timeout/crash/grace PASS | Partial: MySQL absent | PARTIALLY VERIFIED |

Вывод по матрице: кодовые deliverables T01–T20 присутствуют, но формула «Implemented = DoD» неверна. T07 и T11 имеют фактически красный DoD; все DB-зависимые задачи без текущего MySQL/MariaDB прогона имеют только частичную release-верификацию.

## Regression findings

### REG-01 — schema/migration/release contract рассинхронизирован

- Severity: **High / release blocker**.
- `SCHEMA_VERSION` содержит `0.3.61`.
- Последняя migration — `database/migrations/0.3.62_broadcast_delivery_leases.sql`.
- Fresh canonical schemas уже содержат broadcast lease columns.
- `bin/make-update.php` отклоняет migration новее заявленной schema version; воспроизведён результат `builder_would_reject=yes`.
- Migration `0.3.62` untracked, поэтому содержимое рабочего дерева и commit `fcff038` различаются.

Это broken release migration path, даже если ручное применение всех SQL-файлов на SQLite даёт структурно корректную схему.

### REG-02 — обязательный updater/ZIP regression suite красный

- Severity: **Medium / release blocker по политике gate**.
- На PHP 8.2 и 8.3 одинаково падают пять тестов: modified envelope manifest, payload/manifest mismatch, declared smaller size, declared larger size и legacy hash-only fixture.
- Фактическая ошибка во всех воспроизведённых ветках наступает раньше ожидаемой: `Manifest digest не соответствует canonical file manifest`.
- Причина локализована в test fixture `SignedUpdateFixture::replaceManifest()`: fixture меняет файлы, но не пересчитывает envelope `manifest_digest`/embedded build metadata. Это не показало bypass; updater fail-closed. Однако intended branches больше не достигаются, а mandatory gate остаётся красным.

### REG-03 — release provenance не соответствует выпускаемому дереву

- Severity: **release process blocker**.
- Доступна только история из двух commits; первый commit прямо является импортом post-modernization baseline, поэтому git diff T01–T20 относительно 0.3.42 восстановить нельзя.
- Product tree, не считая данного отчёта, содержит 11 modified tracked files и 4 untracked files, включая migration.
- Release tag отсутствует; metadata содержит незаполненный/недоказуемый commit provenance.

### Проверка заданных классов регрессий

| Класс | Результат |
|---|---|
| Authorization bypass | Не воспроизведён: encoded/canonical RBAC и Telegram permission corpus зелёные. Production config не проверен. |
| Broken migration | **Подтверждён REG-01** на уровне version/builder/artifact contract. |
| Duplicated payment | На SQLite не воспроизведён; duplicate webhook/action/recurring tests зелёные. MySQL/MariaDB — неизвестно. |
| Lost entitlement | На SQLite не воспроизведён; суммы parallel deltas сохраняются. MySQL/MariaDB — неизвестно. |
| Provisioning race | На SQLite не воспроизведён; один remote effect. MySQL/MariaDB — неизвестно. |
| Leaked secret | Source/test scan не нашёл real private key/provider token/raw sensitive log. Production filesystem/logs не проверены. |
| Deadlock | SQLite tests не зависли; busy/finalizer retry проходит. MySQL/MariaDB deadlock behavior не проверен. |
| SQLite/MySQL parity | Static schema intent близок, SQLite upgrade совпал; dynamic parity текущего checkout не доказана и нарушен release version contract. |
| Incompatible subscription output | Не воспроизведён: Mihomo, sing-box, Xray golden outputs byte-stable; invalid format не даёт side effect. |
| Telegram regression | Core auth/replay/throttle/ticket tests зелёные. Broadcast после remote accept + timeout остаётся at-least-once и может отправить дважды. |
| Performance degradation | Не доказано ни наличие, ни отсутствие: load/latency/query-plan baseline не запускался. Исходный CRON-01 остаётся. |

## Migration status

### Fresh install → latest schema

- Fresh SQLite canonical schema загружается: 92 tables, `PRAGMA foreign_key_check` — 0 ошибок.
- Fresh MySQL canonical schema в текущем аудите не развёрнута на реальном MySQL 8.4/MariaDB 11.4.
- Формально fresh schema содержит изменения `0.3.62`, но metadata объявляет `0.3.61`; поэтому «latest» не имеет единого version identity.

Статус: **структурно PASS на SQLite, release contract FAIL**.

### 0.3.42 → все migrations → latest schema

- На SQLite fixture 0.3.42 последовательно проведена через migrations.
- Результат: 92 upgraded tables против 92 fresh tables; после нормализации — 0 schema differences; foreign key errors — 0.
- Repeat-safe migration, preservation business rows, orphan-abort atomicity и сохранение custom index/trigger проходят в `db_sqlite` (`22/22`).
- SQLite repair test читает текущую canonical schema и потому способен раньше времени добавить будущие columns; это маскирует отсутствующую `0.3.62` в version contract и не заменяет реальный release-builder test.
- На MySQL/MariaDB путь 0.3.42 → latest для текущего дерева не выполнен.

Статус: **SQLite manual migration PASS; official package path FAIL; MySQL/MariaDB NOT RUN**.

## SQLite/MySQL status

| Контур | Текущий результат | Допустимый вывод |
|---|---|---|
| PHP 8.2 + SQLite release gate | 187 PASS, 5 FAIL из 192; lint 272 PASS | Release gate красный. |
| PHP 8.3 + SQLite release gate | 187 PASS, 5 FAIL из 192; lint 272 PASS | Ошибка воспроизводима между PHP versions. |
| SQLite DB suite | 22/22 PASS | Fresh/upgrade structural evidence для SQLite есть. |
| Legacy suite PHP 8.2/8.3 | 350/350 PASS на каждом | Legacy behavior в охваченном контуре не сломан. |
| Current MySQL 8.4 | NOT RUN: отсутствуют `TEST_MYSQL_*`/service | Нельзя объявлять PASS или parity. |
| Current MariaDB 11.4 | NOT RUN: отсутствуют `TEST_MYSQL_*`/service | Нельзя объявлять PASS или parity. |
| Старые DB reports | 21/21 PASS до текущих broadcast/revoke edits | Только историческая справка, не evidence текущего checkout. |

Отдельно: текущий DB contract содержит 23 MySQL tests, включая расширенный revoke concurrency contract; старые 21-test отчёты объективно не покрывают текущий набор.

## Concurrency status

| Сценарий | SQLite/fake evidence | MySQL/MariaDB | Вывод |
|---|---|---|---|
| Duplicate webhook | PASS: one terminal/business effect | NOT RUN | Partial release proof |
| Parallel add-ons | PASS: все device/traffic deltas сохранены | NOT RUN | Partial release proof |
| Parallel renewal | PASS: two renewals `+60`; renewal+promo additive | NOT RUN | Partial release proof |
| Parallel provisioning | PASS: one remote effect/notification | NOT RUN | Partial release proof |
| Parallel revoke | PASS: пятисценарный process-shared contract | NOT RUN | Partial release proof |
| Telegram replay | PASS: duplicate update one effect | NOT RUN | Partial DB proof |
| Broadcast workers | PASS для simultaneous claim/stale lease; two accepted sends после remote timeout/crash | NOT RUN | Atomic claim fixed, exactly-once не доказан |
| Ticket close/reply | PASS: one winner, loser conflict без side effects | NOT RUN | Partial release proof |
| Updater lock | PASS: in-process, OS/DB и separate-process lock | NOT RUN | Gate всё равно красный |
| Import claim | PASS: one claim, stale recovery | NOT RUN | Partial release proof |

Deadlock/lock-wait budgets для MySQL/MariaDB не проверены. Отсутствие зависания в SQLite не переносится автоматически на InnoDB.

## Fault injection status

| Точка падения | Результат на SQLite/fakes | Остаточный риск |
|---|---|---|
| После payment verification | PASS: recoverable state, no duplicate effect | MySQL not run |
| После payment DB commit | PASS: retry/reconcile идемпотентен | MySQL not run |
| Во время provisioning | PASS: lease/retry сохраняет desired state | MySQL not run |
| После remote provisioning | PASS: remote ID/reconcile не дублирует notify | MySQL not run |
| Во время revoke | PASS: pending/partial/stale retry closes desired nodes | MySQL not run |
| Во время backup | PASS: plaintext-ready/cleanup failure учитываются и recoverable | Production filesystem not run |
| Во время updater | Phase checkpoints PASS и состояние честно recoverable | Пять иных updater tests FAIL; package contract broken |
| Во время recurring charge | PASS: timeout/local crash/grace/reconcile, duplicate charge исключён в fake | Real provider/MySQL not run |

## Security status

| Corpus | Результат |
|---|---|
| Encoded paths / canonical path | PASS |
| RBAC deny-by-default / zero-side-effect | PASS |
| SSRF IPv4/IPv6/private/reserved/mixed DNS | PASS |
| Redirects / authority credential stripping | PASS |
| DNS rebinding | PASS |
| Oversized HTTP response | PASS |
| ZIP traversal / symlink / bomb | PASS |
| Session revoke / auth epoch / one-time links | PASS |
| OTP throttling / concurrent issuance | PASS |
| Telegram roles / composite forum scope / audit | PASS |
| Updater manifest mutation branch corpus | **FAIL: 5 fixture branches не достигают ожидаемых checks** |

Новые exploitable authorization, SSRF, ZIP traversal или secret-leak bypass в проверенном локальном контуре не обнаружены. Это ограниченный отрицательный результат, а не доказательство безопасности production deployment.

## Release blockers

1. **RB-01: обязательный release gate не зелёный.** Исправить или корректно пересобрать пять updater fixture tests и получить полный PASS на обеих поддерживаемых PHP versions.
2. **RB-02: broken schema version/package path.** Согласовать `SCHEMA_VERSION`, canonical schemas и `0.3.62_broadcast_delivery_leases.sql`; release builder должен принять полный migration set, а package upgrade test — пройти из 0.3.42.
3. **RB-03: отсутствует текущий MySQL/MariaDB evidence.** Запустить свежие install/upgrade, 23 DB tests, concurrency и fault injection на заявленных MySQL 8.4 и MariaDB 11.4; missing service не является skip/pass.
4. **RB-04: checkout не является воспроизводимым release artifact.** Закоммитить согласованное дерево, включить migration/docs/tests, получить clean status, release tag и проверяемый commit provenance. Историю T01–T20 задним числом не реконструировать; provenance limitation оставить явной.

До снятия RB-01–RB-04 нельзя утверждать SQLite/MySQL parity, полный Definition of Done T07/T11 или готовность обновления 0.3.42 → 0.4.0.

## Можно ли выпускать production release

Нет. Основные security boundaries в SQLite/fake контуре существенно улучшены и большая часть исходных High закрыта, но выпускаемый артефакт сейчас не проходит собственный mandatory gate, имеет противоречивую schema/migration version, не доказан на production DB engines и не соответствует чистому идентифицируемому commit.

NOT RELEASE READY

---

## Release-candidate closure addendum — 2026-08-28

The findings and `NOT RUN` values above are the pre-RB-03/RB-04 audit snapshot.
They remain as historical evidence and are not silently rewritten. The current
0.4.0 candidate supersedes that release decision with these verified results:

- PHP 8.2.32 and 8.3.31 mandatory SQLite gates: `198/198 PASS`, zero skips on
  each runtime;
- MySQL 8.4.11 mandatory DB gate: `25/25 PASS`, zero skips on each PHP runtime;
- MariaDB 11.4.12 mandatory DB gate: `25/25 PASS`, zero skips on each PHP
  runtime;
- fresh initialization, repeated initialization and real 0.3.42 upgrade match
  the fresh current schema on both server engines;
- all required two-process concurrency scenarios pass on both engines;
- deterministic deadlock, bounded retry, rollback, no duplicate effect and
  explicit retry exhaustion pass on both engines;
- package builder records real tagged commit provenance and produces a stable
  canonical manifest/payload contract from a clean tree.

Machine-readable evidence is retained under `docs/evidence/0.4.0/`; the exact
runtime and coverage explanation is in `docs/DB_RUNTIME_PROOF.md`.

The pre-RC T01-T20 history limitation still applies. No artificial commits were
created to reconstruct it. The portable candidate repository begins with one
honest root snapshot commit and documents the unavailable earlier history.

RB-03 and RB-04 are closed for the tagged local release candidate. This does not
assert production deployment, production provider or production-secret
validation.

RELEASE CANDIDATE READY
