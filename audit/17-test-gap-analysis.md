# 17. Анализ пробелов test strategy

Дата: 2026-08-26  
Объект: VPN Cabinet v0.3.42  
Статус: анализ; тесты и production-код не изменялись

## 1. Объем и методика

Изучены только разрешенные текущей задачей материалы:

- `tests/run.php`;
- `audit/04-authentication-security.md`;
- `audit/05-authorization-access-control.md`;
- `audit/06-web-security.md`;
- `audit/07-database-business-logic.md`;
- `audit/08-payment-security.md`;
- `audit/09-3xui-integration-security.md`;
- `audit/10-subscription-device-security.md`;
- `audit/11-telegram-security.md`;
- `audit/12-file-update-backup-security.md`;
- `audit/13-infrastructure-deployment-security.md`;
- `audit/14-crypto-privacy-security.md`;
- `audit/15-concurrency-race-conditions.md`;
- `audit/16-code-quality-dependency-audit.md`.

README не использовался как доказательство реализации. Вывод о существующем покрытии делался только по исполняемым проверкам в `tests/run.php`; утверждения о маршрутах, методах, таблицах и UI ниже привязаны к доказательствам из этапов 04–16.

Текущий локальный контур не содержит команд `php`, `php8.2` и `mysql`. Поэтому `tests/run.php` в рамках этапа не запускался, а состояние MySQL не проверялось. Число `193` ниже — статическое число вызовов `$assert(...)`, а не результат успешного прогона. Это совпадает с ограничением, зафиксированным в `audit/16-code-quality-dependency-audit.md:35-62`.

## 2. Итог

Существующая стратегия — один самописный последовательный smoke/integration-скрипт без тестового фреймворка, изоляции сценариев и отчетов по именам тестов:

- счетчик и единичный callback `$assert` объявлены в `tests/run.php:56-62`;
- итог — только `OK: N tests` в `tests/run.php:2346`;
- значительная часть DB/service-проверок находится внутри условных блоков `extension_loaded('pdo_sqlite')` в `tests/run.php:122` и `tests/run.php:504`, поэтому при отсутствии драйвера может быть молча пропущена, а скрипт все равно завершится сообщением `OK`;
- часть поздних проверок читает PHP-файлы и ищет строки через `str_contains`, то есть доказывает наличие текста, но не достижимость ветки, корректность авторизации или безопасность поведения (`tests/run.php:1831-2020`; вывод также зафиксирован в `audit/16-code-quality-dependency-audit.md:52-62`);
- в проекте не обнаружено PHPUnit/Pest, coverage, CI-конфигурации, PHPStan/Psalm и отдельного MySQL job (`audit/16-code-quality-dependency-audit.md:250-269`).

Имеющийся runner полезен как локальный smoke-набор для happy path и отдельных идемпотентных повторов. Он не является достаточным security regression suite: отсутствуют HTTP-level отрицательные проверки, полноценная матрица ролей/владельцев, параллельные процессы с барьером, fault injection, реальные webhook entry points, вредоносные файлы/архивы, TLS/SSRF-контракт и последовательные миграции на SQLite и MySQL.

## 3. Что действительно покрыто

| Область | Реальное существующее покрытие | Граница доказательства |
|---|---|---|
| Базовые примитивы | Генерация ID, `Web::escape`, криптографический round-trip и несколько утилит (`tests/run.php:64-95`, `tests/run.php:317-320`). | Изолированные вызовы; это не HTTP/XSS/CSRF/Auth regression tests. |
| Router | Проверяется преобразование `HEAD` в `GET` (`tests/run.php:97-103`). | Тест фиксирует текущее поведение, но не отсутствие побочного эффекта; проблема `WEB-02` требует обратного security-инварианта (`audit/06-web-security.md:342-363`). |
| SQLite schema/migrations | Отдельные migration snippets и повторная обработка части DDL (`tests/run.php:122-262`, `tests/run.php:504-544`). | Только SQLite; основной сценарий сначала загружает актуальную schema, затем migrations и не моделирует реальное обновление старой БД (`audit/07-database-business-logic.md:135-143`). |
| 3X-UI | Fake transport: login/cookie/upstream CSRF, update/reset/delete happy paths (`tests/run.php:317-438`). | Нет SSRF, DNS rebinding, TLS identity, лимита ответа, credential binding и partial-failure tests (`audit/09-3xui-integration-security.md:427-439`). |
| Authentication/account | Happy paths Telegram reset, смены пароля/email и привязки Telegram (`tests/run.php:927-990`). | Нет adversarial login/OTP/reset/session tests; это прямо отмечено в `audit/04-authentication-security.md:254-260`. |
| Ownership | Есть отрицательная попытка переименования чужой подписки (`tests/run.php:893-899`). | Один resource/action не доказывает общую IDOR-защиту 145 маршрутов и всех ролей (`audit/05-authorization-access-control.md:158-170`). |
| Payment/domain idempotency | Повторные последовательные вызовы complete для traffic/renewal (`tests/run.php:1037-1054`, `tests/run.php:1137-1153`). | Нет вызовов webhook controllers/acceptors, конкурентного claim/complete, crash recovery и двух разных событий на один платеж (`audit/08-payment-security.md:7-16`). |
| Promo/referral | Один promo redemption; повторное последовательное начисление одной referral-комиссии не создает второй ledger row (`tests/run.php:703-709`, `tests/run.php:1102-1118`). | Нет параллельных транзакций, разных повторов, fault injection и проверки потерянного начисления (`audit/07-database-business-logic.md:99-109`, `audit/07-database-business-logic.md:145-157`). |
| Subscription/HWID | Формирование payload/token, deleted tombstone, стабильность одного HWID и последовательный device limit (`tests/run.php:1175-1239`, `tests/run.php:1304-1333`, `tests/run.php:2271-2285`). | Нет capability-boundary, token rotation/storage, spoofing и параллельного N+1 enrollment (`audit/10-subscription-device-security.md:118-174`). |
| Telegram | Happy paths membership gate и callback владельца тикета (`tests/run.php:1569-1651`, `tests/run.php:1731-1774`). | Нет forged secret, чужих callback IDs, forum actor authorization, replay, throttling и chat/thread collision (`audit/11-telegram-security.md:226-242`). |
| Import/backup | Happy path legacy import/recheck; создание/decrypt backup, исключение части секретов, wrong password и SQLite snapshot (`tests/run.php:2021-2179`). | Нет restore drill, поврежденного архива, исчерпания ресурсов, cleanup при падении и MySQL backup/restore (`audit/12-file-update-backup-security.md:409-447`, `audit/12-file-update-backup-security.md:648-653`). |
| UI/source contracts | Ряд проверок наличия строк/форм/маршрутов в PHP-исходниках (`tests/run.php:1831-2020`). | Не выполняют маршрут, authorization middleware, browser context или загрузку файла; не считать security coverage. |

## 4. Что фактически не покрыто

1. **HTTP security boundary.** Нет клиента, который делает реальные локальные запросы и проверяет status, redirect, cookie, session regeneration, CSRF и отсутствие побочных эффектов.
2. **Adversarial inputs.** Нет corpus для XSS, path confusion, ZIP traversal, malformed multipart, archive bombs, oversized provider responses, Unicode/case/token mutations.
3. **Параллельность.** Нет двух независимых соединений/процессов, детерминированного барьера и проверки итогового DB state. Последовательный двойной вызов не воспроизводит TOCTOU/lost update.
4. **Payment ingress.** Не вызываются реальные локальные webhook routes и методы приемки; поэтому не доказаны raw-body подпись, refetch/state matrix, replay, claim lease и exactly-once business effect.
5. **Authorization matrix.** Нет полного набора anonymous/user/operator/admin, owner/non-owner, raw/percent-encoded path, direct service call.
6. **Файлы и обновления.** Нет исполнения upload/update/import entry points с вредоносными fixture-файлами; нет проверки `UpdateService::validateArchive()` и unsafe ZIP paths (`audit/16-code-quality-dependency-audit.md:342-350`).
7. **Recovery.** Создание backup тестируется, но восстановление и проверка целостности после restore отсутствуют; для MySQL процедура вообще не доказана.
8. **Два DB-драйвера.** Нет MySQL job и нет upgrade-path matrix old schema → migrations → current schema для обоих драйверов.
9. **Fault injection.** Нет остановки после claim/списания/создания remote client/временного plaintext/decrypt и последующей проверки безопасного retry/cleanup.
10. **Наблюдаемость набора.** Нет имен тестов, per-test результата, skip/fail distinction, coverage и гарантии, что отсутствие `pdo_sqlite` не превратило run в ложный зеленый результат.

## 5. Приоритеты

- **P0** — необходим до следующего security-релиза: защищает authentication/authorization boundary, деньги, выполнение обновления, внешние интеграции с High-impact и восстановимость данных.
- **P1** — следующий security sprint: Medium/Low findings, глубина negative coverage и существенные business races.
- **P2** — hardening, operational assurance и полнота контракта при уже имеющемся основном контроле.

Priority не переопределяет Severity finding из этапов 04–16: это очередность добавления regression test.

## 6. Матрица пробелов

| Scenario | Existing test | Missing | Priority | Proposed test |
|---|---|---|---|---|
| Authentication | Только успешные Telegram reset, password/email change и Telegram link (`tests/run.php:927-990`). Маршруты `/login`, `/register`, `/admin/login`, `/operator/login`; таблицы `users`, `email_accounts`, `sessions` описаны в `audit/04-authentication-security.md:27-41`. | Pre-hijacking `AUTH-01`, login rate limit `AUTH-02`, enumeration `AUTH-03`, user/admin/operator negative matrix, session fixation/expiry/revoke. | P0 | Локальный HTTP test: создать attacker/victim identities; подтвердить email жертвой; ожидать отказ takeover; проверить одинаковый внешний ответ для существующего/несуществующего email; лимит отдельно по account и source; regeneration session ID и revoke всех сессий после security event. |
| OTP brute force | Только один валидный reset flow (`tests/run.php:927-940`). | Неверные OTP, лимит попыток, TTL, one-time use, повторная отправка и два параллельных issuance; finding `AUTH-04` (`audit/04-authentication-security.md:115-132`). | P0 | Fake clock + две DB-сессии: N неверных кодов → блокировка/`429`; истекший и уже использованный код отклоняются; два одновременных issuance не оставляют два валидных OTP; лог не содержит код. |
| Reset | Happy path смены пароля и Telegram password reset (`tests/run.php:927-965`). | Re-authentication, revoke старых sessions/tokens, повтор reset request, старый ввод password/OTP; findings `AUTH-05`, `AUTH-06`, `CSPR-05`, `CSPR-06`. | P0 | Две активные сессии + subscription token: выполнить reset; старая сессия, старый пароль/OTP и ранее выданный чувствительный capability больше не работают; новая сессия работает; повторный callback идемпотентен. |
| IDOR | Только foreign-user subscription rename (`tests/run.php:893-899`). | Owner/non-owner matrix для subscriptions, devices, payments, tickets, referrals, profile, admin service calls; риск управления по bearer-token (`audit/05-authorization-access-control.md:107-148`). | P1 | Табличный тест по route/action/resource: подставить ID второго пользователя в path/form/query/callback; ожидать `403/404` и нулевое изменение всех целевых таблиц и remote fake. Отдельно вызвать service method без controller guard. |
| RBAC | Поведенческого RBAC-теста нет. | Percent-encoded path bypass `AUTHZ-001/WEB-01`, fail-open operator `AUTHZ-002`, полный permission matrix; `Auth::canAdmin` и `admin_permissions` описаны в `audit/05-authorization-access-control.md:35-57`. | P0 | Для anonymous/user/operator(no permission)/operator(with permission)/admin прогнать raw и `%2F`/double-encoded варианты защищенных paths; router и permission resolver должны канонизировать одинаково; пустой permission set — deny; проверить отсутствие DB side effect. |
| CSRF | Fake 3X-UI проверяет только upstream CSRF header (`tests/run.php:322-392`); application CSRF behavioral tests нет. | Missing/wrong/reused token для 91 обычного POST route; separation webhook exceptions; login CSRF/GET side effect. Контроль `Web::requireCsrf` инвентаризирован в `audit/06-web-security.md:49-190`. | P1 | Автоматически сформировать список state-changing local routes: без token/с чужим token → `403` и zero side effect; валидный token → допустимый переход. Webhook routes проверять только их собственным auth. GET/HEAD не должны менять state. |
| XSS | Один unit-вызов `Web::escape` (`tests/run.php:73`); ряд source-presence assertions. | Stored/reflected/contextual XSS в HTML attribute, text, URL, JSON/script, Telegram/admin content; browser DOM verification. Sink matrix есть в `audit/06-web-security.md:192-215`, подтвержденной XSS там нет. | P1 | Вставить payload corpus через разрешенные локальные формы и напрямую в fixture DB; отрендерить пользовательские/admin pages; проверить DOM как text, отсутствие новых executable nodes/handlers/`javascript:` URL и корректные CSP/no-sniff headers. Это validation потенциального риска, не утверждение о новой уязвимости. |
| Webhook replay | Последовательные domain-level complete tests есть, но `acceptCryptoWebhook()`/`acceptYooKassaWebhook()` не вызываются (`audit/08-payment-security.md:7-16`). | Raw-body signature, provider refetch/state matrix, duplicate event, forged premature event `PAY-02`, stale claim `PAY-03`, crash/retry. | P0 | Локальные webhook routes + fake providers: invalid signature/unknown payment/wrong amount/currency/status → no mutation; одинаковый event N раз → один business effect; stop после claim и fake clock после lease → безопасный retry; raw body должен совпадать с подписанным. |
| Double payment webhook | Повтор traffic/renewal complete вызывается последовательно (`tests/run.php:1037-1054`, `tests/run.php:1137-1153`). | Два процесса, два event IDs на один provider payment, одновременный callback; exact ledger/entitlement/referral count. | P0 | Барьер после read/claim: отправить два валидных callback параллельно; ожидать один `payments` terminal transition, одну проводку/entitlement/referral/outbox запись. Для двух разных оплаченных orders ожидать два отдельных эффекта, чтобы дедупликация не была чрезмерной. |
| Simultaneous checkout | Free duplicate проверяется последовательно (`tests/run.php:2305-2338`). | Два одновременных обычных checkout создают два orders/invoices при отсутствии request idempotency; зафиксировано в `audit/15-concurrency-race-conditions.md:272-301`. | P1 | Два HTTP-запроса с одной client idempotency key и барьером перед insert → один order и один provider invoice; повтор возвращает тот же результат. Разные keys → два orders. Fake provider считает вызовы. |
| Promo double redemption | Только одно применение promo (`tests/run.php:1102-1118`). | Повтор/параллельное применение одного кода, renewal+promo interleaving, consumed/expiry invariants; `DB-BL-02` (`audit/07-database-business-logic.md:99-109`). | P0 | Два DB-процесса применяют один код одному user с барьером после eligibility read; один success, один deterministic conflict; ровно одна redemption/extension. Отдельно renewal и promo параллельно — обе законные дельты сохранены. SQLite и MySQL. |
| Referral double accrual | Последовательный повтор `accrueCommission` оставляет одну запись (`tests/run.php:703-709`). | Параллельный double accrual, retry после transient failure, missed accrual/outbox, разные orders; риск описан в `audit/07-database-business-logic.md:145-157`. | P1 | Два worker на один paid order → одна commission/ledger/outbox и корректный balance; crash между payment complete и referral accrual → повтор восстанавливает ровно одно начисление; два разных orders → два начисления. |
| Subscription token | Happy payload/raw/HTML, expired/deleted behavior и tombstone (`tests/run.php:1175-1239`, `tests/run.php:2271-2285`). | Token rotation/revocation, case/mutation, DB/cache plaintext exposure, bearer-token device-management boundary; `SUB-02`, `SUB-03` (`audit/10-subscription-device-security.md:125-174`). | P0 | Случайно изменить каждый сегмент token → deny; rotate → старый deny, новый allow; deleted/expired → no payload/no cache leak. Raw subscription bearer не может выполнять management mutation без отдельной auth capability. Просканировать test DB/cache/log fixtures на исходный token. |
| HWID limit | Стабильность вычисленного HWID и последовательный limit (`tests/run.php:1181-1190`, `tests/run.php:1304-1333`). | Spoof/reuse identity, параллельный N+1 enrollment, remove/add race, связь с реальным устройством; `SUB-01`, а concurrency model — `audit/15-concurrency-race-conditions.md:289-294`. | P1 | N разрешенных devices + два одновременных новых HWID с барьером: final count ≤ limit. Один произвольный spoofed HWID не должен считаться доказательством владения устройством после исправления протокола. Проверить remove/add race и audit event. |
| ZIP traversal | Нет вызова archive validator; updater tests ограничены migration-string preparation (`audit/16-code-quality-dependency-audit.md:342-350`). | `../`, absolute Unix/Windows paths, backslash, encoded/double separator, symlink, duplicate name, NUL, nested blocked dir, size/count bomb. Positive controls `UpdateService::assertSafePath`/manifest flow описаны в `audit/12-file-update-backup-security.md:409-447`. | P0 | Сгенерировать локальный fixture corpus; вызвать `UpdateService::validateArchive()` и install в temp root; каждый bad archive отвергается до write, canary вне root не меняется, temp очищен. Валидный minimal package проходит. |
| Malicious upload | Есть только source-presence/UI assertions; multipart upload не выполняется. | `.php`, `.phtml`, `.phar`, `.svg`, double extension, MIME/polyglot, truncated image, oversized/count/quota, filename/path, unauthorized user. Upload controls инвентаризированы в `audit/12-file-update-backup-security.md:392-405`. | P1 | Локальный multipart test через каждый upload route: corpus выше → deterministic reject, файл не появляется в public/runtime roots, DB row не создается; валидный маленький fixture проходит; cleanup проверяется после parser exception. |
| SSRF | 3X-UI fake покрывает только корректный base URL (`tests/run.php:317-438`). | Loopback/private/link-local/metadata/IPv6, redirect chain, mixed DNS answers, DNS rebinding, URL userinfo; confirmed `3XUI-01` (`audit/09-3xui-integration-security.md:55-131`). | P0 | Inject resolver + HTTP fake: запрещенные literal/resolved IP и redirect в private range отклоняются до отправки credentials; public allowlisted address проходит; адрес повторно проверяется/пинится на connect. Никакого обращения к внешней сети. |
| Node TLS | Happy fake не моделирует сертификат или host identity. | `verify_peer`, `verify_peer_name`, hostname mismatch, expired/self-signed cert, custom CA scope, credentials after redirect; confirmed `3XUI-02` и тестовый план `audit/09-3xui-integration-security.md:133-203`. | P0 | Локальные TLS fixtures: trusted correct host succeeds; mismatch/expired/untrusted fail closed; node-specific CA не расширяет global trust; auth cookies/credentials не отправляются до успешной identity verification и на другой host после redirect. |
| Telegram forged callback | Gate и owner callback happy paths (`tests/run.php:1569-1651`, `tests/run.php:1731-1774`). Кодовый контроль webhook secret и owner scoping отмечен в `audit/11-telegram-security.md:51-70`. | Wrong/missing webhook secret, foreign user callback IDs, altered callback payload, duplicate `update_id`, forum sender role, `(chat_id, thread_id)` collision; `TG-01`–`TG-03`. | P0 | POST локальному Telegram webhook: missing/wrong secret → reject и no side effect; valid secret + foreign entity → deny; duplicate update → one effect. Для forum action разрешать только configured admin identity и правильную пару chat/thread; forged sender/member/admin status → deny. |
| Backup restore | Создание/decrypt ZIP, wrong password и SQLite snapshot (`tests/run.php:2130-2179`). | В приложении не доказан restore workflow; нет MySQL restore, integrity reconciliation, wrong-version/corrupt backup и disaster drill (`audit/12-file-update-backup-security.md:447`, `audit/12-file-update-backup-security.md:648-653`). | P0 | В полностью изолированную temp DB восстановить encrypted backup документированной процедурой; сравнить schema, row counts, checksums и критические связи; выполнить app smoke. Повторить SQLite/MySQL, wrong key, truncated/corrupt/wrong-version; исходная DB не меняется при failure. Если restore не реализован — тест должен быть pending с явным owner, а не pass/skip. |
| Migrations SQLite/MySQL | SQLite snippets и migration preparation (`tests/run.php:122-262`, `tests/run.php:504-544`). | Нет MySQL; нет каждой поддержанной старой версии → current; свежая schema скрывает drift/FK; нет rollback/failure/retry/repeat-safe contract; `DB-INT-01` (`audit/07-database-business-logic.md:135-143`). | P0 | Для каждого release fixture поднять старую SQLite/MySQL DB, применить реальные migrations один раз и повторно, сравнить канонический schema contract, FK/index/default/data transformations; inject failure между DDL/DML, затем безопасный retry. Отдельно fresh-install parity. |
| HEAD side effects | Runner явно ожидает dispatch `HEAD` как `GET` (`tests/run.php:97-103`). | Отсутствие мутаций для GET handlers с side effect; `WEB-02` (`audit/06-web-security.md:342-363`). | P1 | Snapshot DB/session/outbox, выполнить GET и HEAD на все state-changing candidates; status/body semantics допустимы, но snapshot и внешние fake calls неизменны. Исправленный router test должен проверять safe method contract. |
| Updater authenticity, rollback and resource limits | Только строковые migration tests; archive execution не покрыт. | Подпись/manifest/hash, version/downgrade, archive bombs, rollback, partial write, backup-before-update, current updater recovery; gaps в `audit/12-file-update-backup-security.md:409-447`, `audit/12-file-update-backup-security.md:686-697`. | P0 | Signed fixture matrix: valid, altered file, altered manifest, wrong key, replay/downgrade, oversized/count/depth bomb. Fault point после каждого install phase: восстановить прежние code/storage invariants, сохранить recovery artifact и не смешать runtime secrets. |
| Backup confidentiality and cleanup | Проверяется encrypted ZIP и wrong password (`tests/run.php:2130-2179`). | Plaintext temp lifetime/mode, decrypt output permissions, secret echo/process args, name collision, exception cleanup; `CSPR-02`–`CSPR-04` и backup race (`audit/14-crypto-privacy-security.md:151-187`, `audit/15-concurrency-race-conditions.md:272-301`). | P1 | Перехватать filesystem events в temp dir: mode до записи, отсутствие world-readable plaintext, cleanup на success/exception/signal. Два backup одновременно получают разные safe paths. Пароль отсутствует в argv/output/log fixtures. |
| Installer / first-run access | Нет HTTP test. | Неаутентифицированный web installer `INFRA-01`, повторный запуск после install, partial setup (`audit/13-infrastructure-deployment-security.md:135-154`). | P0 | Fresh temp install: remote-style HTTP request без one-time bootstrap proof отклоняется; CLI/explicit local bootstrap проходит; после completion web installer навсегда locked; failed transaction не оставляет admin/secret в частично созданном состоянии. |
| Proxy, cache and secret transport | Нет runtime header tests. | Forwarded-header spoof, sensitive response cache headers, cron secret in URL/log, env/backup file modes; `INFRA-02`–`INFRA-05` (`audit/13-infrastructure-deployment-security.md:156-329`). | P1 | Trusted/untrusted proxy matrix; spoofed headers не меняют scheme/IP/security decision. Auth/subscription/admin responses содержат `Cache-Control: no-store`. Cron auth передается не в URL; access log fixture не содержит secret. Проверить file modes в package/deploy smoke. |
| Provider response limits | Happy 3X-UI fake возвращает малые ответы. | Oversized/slow/malformed JSON, timeout, redirect budget, memory bound; `3XUI-03` (`audit/09-3xui-integration-security.md:205-253`). | P1 | Fake transport stream превышает byte/time/redirect limit: fail closed до JSON decode/DB mutation; нормальный ответ на границе проходит; error/log не содержит credentials или полный provider body. |
| Provisioning partial failure | Fake 3X-UI happy reset/delete есть. | Remote success + local failure, revoke on all nodes, retry/outbox, exactly-once transition; `3XUI-04` и concurrency findings (`audit/09-3xui-integration-security.md:255-313`, `audit/15-concurrency-race-conditions.md:30-49`). | P0 | Fault injection после remote create/update/delete и перед local commit; retry reconciles desired/actual state; удаление проверяется на всех fake nodes; order не становится terminal success при неполной выдаче. |
| Telegram replay, throttling and audit | Owner callback happy path. | Duplicate updates/callbacks, burst flood, concurrent CAPTCHA, actor identity in audit; `TG-03`–`TG-05` (`audit/11-telegram-security.md:129-166`). | P1 | Fake clock + parallel requests: один `update_id`/callback применяется один раз; burst достигает deterministic `429/drop`; CAPTCHA consume atomic; audit row содержит Telegram actor и target, секреты отсутствуют. |
| Import concurrency and recovery | Legacy import happy/recheck/idempotency (`tests/run.php:2021-2117`). | Два importer, stale claim, crash after partial merge, malicious/oversized legacy DB, transaction rollback; concurrency matrix `audit/15-concurrency-race-conditions.md:272-301`. | P1 | Два worker на один import artifact с barrier; только один claim/merge. Fault injection после каждой phase; retry не дублирует users/subscriptions/payments. Invalid schema/oversize rejected before merge; target DB unchanged. |
| CI/runtime matrix and skip discipline | Один runner; нет CI/framework/coverage (`audit/16-code-quality-dependency-audit.md:250-269`). | PHP 8.2 и current supported PHP, SQLite/MySQL, warnings→fail, per-test names, skip reason, parallel/fault jobs, coverage artifact. | P0 | CI jobs: lint всех PHP-файлов; runner с `E_ALL`; SQLite и MySQL integration; security corpus; deterministic concurrency. Отсутствующий обязательный driver/fixture должен завершать job failure, а не печатать общий `OK`. |

## 7. Security regression tests, которые отсутствуют в первую очередь

Минимальный P0-набор до релиза:

1. Auth pre-hijacking, OTP issuance/attempt limits и reset/session revocation.
2. Canonicalized-path RBAC и operator fail-closed.
3. Полный webhook acceptance/replay/concurrent-complete/crash-retry набор для Crypto Pay и ЮKassa.
4. Параллельные promo redemption и payment/referral effects с итоговыми DB-инвариантами.
5. Subscription-token capability/rotation/storage и HWID enrollment race.
6. SSRF/DNS/TLS identity/credential-binding contract для nodes.
7. Telegram forged callback/forum actor/chat-thread/replay contract.
8. ZIP traversal/signature/resource/rollback corpus и provisioning fault injection.
9. Реальный backup restore drill и последовательные SQLite/MySQL migration jobs.
10. CI, в котором отсутствие обязательного runtime/DB driver является явным failure.

## 8. Требования к будущей реализации тестов

Тесты на этом этапе не реализованы. При следующем этапе рекомендуется соблюдать следующие условия:

- все активные проверки выполнять только локально с fake provider/Telegram/3X-UI endpoints;
- не обращаться к production или чужим серверам;
- security test должен проверять не только HTTP status, но и отсутствие/ровно один DB, filesystem, outbox и remote-fake side effect;
- race test должен использовать независимые соединения или процессы и детерминированный barrier, а не два последовательных вызова;
- SQLite и MySQL должны использовать один набор бизнес-инвариантов;
- fixture-секреты должны быть тестовыми и не попадать в отчет/логи;
- каждый тест должен иметь имя, finding/scenario ID, preconditions, expected result и понятный skip/fail reason;
- source-presence проверки можно сохранить только как contract/lint tests и нельзя учитывать как поведенческое security coverage.

## 9. Классификация выводов

- **Подтвержденные уязвимости:** этот этап не создает новых findings и не переоценивает Severity. P0/P1-тесты для подтвержденных проблем привязаны к ID из отчетов 04–15, где уже приведены CWE, OWASP, условия эксплуатации, последствия, кодовое доказательство и remediation.
- **Потенциальные риски:** IDOR в неохваченных ресурсах, контекстный XSS и часть upload/restore вариантов остаются предметом отрицательной проверки; отсутствие теста само по себе не доказывает уязвимость.
- **Hardening-рекомендации:** coverage/CI, fail-on-skip, resource budgets, proxy/cache/file-mode contract и полнота audit trail.
- **Отсутствие информации:** production reverse proxy/TLS/cache, реальные права файлов, provider settings, MySQL runtime и подтвержденная процедура disaster restore не проверялись; локальный package test не может доказать их production-состояние.

## 10. Передать следующему этапу

Новых проблем вне области test strategy в ходе этого этапа не квалифицировано. Следующему этапу передать реализацию тестового контура в таком порядке: сначала PHP/SQLite/MySQL CI и fail-on-skip, затем P0 HTTP/concurrency/fault-injection suite, после этого P1/P2 corpus. До появления локального PHP runtime и MySQL job нельзя считать ни один из предложенных сценариев пройденным.
