# 22. Итоговый security report VPN Cabinet

Дата: 2026-08-26  
Версия: 0.3.42  
Checkout: /Users/denis/Documents/ChatGPT/VPN/vpn-cabinet-aaPanel-v0.3.42

## 1. Executive summary

Отчёт собран только из audit/03-threat-model.md, audit/04-authentication-security.md, audit/05-authorization-idor.md, audit/06-web-security.md, audit/07-database-business-logic.md, audit/08-payment-security.md, audit/09-3xui-security.md, audit/10-subscription-device-security.md, audit/11-telegram-security.md, audit/12-files-update-backup-security.md, audit/13-infrastructure-security.md, audit/14-crypto-secrets-privacy.md, audit/15-concurrency-reliability.md, audit/16-code-quality-supply-chain.md и audit/18-dynamic-validation.md. README не использовался как доказательство реализации. Повторный полный просмотр проекта не выполнялся; доказательства кода ниже перенесены из перечисленных этапов и дедуплицированы.

После объединения одинаковых первопричин получено 52 самостоятельные подтверждённые security-находки: 13 High, 30 Medium и 9 Low. Critical не подтверждены. Дополнительно сохранены подтверждённые дефекты качества/целостности, hardening-рекомендации и гипотезы, которым не присвоен статус уязвимости.

Наиболее опасные кластеры:

1. обход и fail-open административного RBAC;
2. pre-hijacking учётной записи и отсутствие полноценного session lifecycle;
3. stored SSRF и утечка 3X-UI credentials при смене endpoint;
4. потеря оплаченных entitlement при конкурентном завершении заказов;
5. неподписанный и неатомарный механизм обновлений;
6. доверие к Telegram support forum без проверки сотрудника и chat scope;
7. разрыв между локальным expiry и фактическим отзывом доступа на 3X-UI.

Динамическая проверка audit/18 выполнялась на временной копии, PHP 8.2.31, одноразовой SQLite-БД и loopback/fake providers. Успешно выполнены lint 114 PHP-файлов и штатный runner OK: 193 tests. Реальные Telegram, платёжные провайдеры, 3X-UI и production не вызывались. Статус NEEDS EXTERNAL ENVIRONMENT ниже означает необходимость отдельного локального MySQL/multi-worker/fault-injection стенда, а не разрешение тестировать чужую систему.

### Методика Severity и CVSS

Severity сохранён из профильных этапов. Если один и тот же дефект был оценён по-разному, использована более поздняя объединённая оценка audit/15 с явной оговоркой в карточке. CVSS 4.0 не рассчитывался: исходные этапы не содержат верифицированных vectors, а для корректной оценки многих findings нужны deployment-specific Attack Requirements, privileges и Subsequent System impacts. Чтобы не создавать ложную точность, поле CVSS 4.0 оставлено как «не рассчитан»; перед внешней публикацией отчёта рекомендуется отдельная согласованная scoring-сессия.

### Карта дедупликации

| Итоговая карточка | Объединённые ID |
|---|---|
| Encoded-path RBAC bypass | AUTHZ-001, WEB-01 |
| State change по GET/HEAD | AUTH-07, WEB-02 |
| Потеря оплаченных entitlement | DB-BL-01, DB-BL-02, PAY-04, PAY-05, PAY-01 из audit/15 |
| Stored SSRF | 3XUI-01, PR-05 из audit/10 |
| Неатомарный updater | UPD-01, FUB-03, FUB-04, DB-INT-02, CQSC-02 |
| Unbounded HTTP response | 3XUI-03, DOS-02 |
| Password reset без revoke | AUTH-06, CSPR-05 |
| Cron capability disclosure | INFRA-02, CSPR-07 |
| Небезопасный mode .env | INFRA-03, CSPR-01 |
| Видимый backup password | FUB-09, CSPR-04 |
| Plaintext subscription data | SUB-03; PRIV-01 оставлен отдельно из-за иной модели данных и исправления |

## 2. Critical

Подтверждённых Critical findings нет.

## 3. High

### AUTH-01 — Pre-hijacking через неподтверждённый email Telegram-профиля

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; требуется согласовать Attack Requirements и Subsequent System impact.
- **CWE / OWASP:** CWE-287; A07:2021 Identification and Authentication Failures.
- **Компонент:** EmailAuthService::verifyRegistration(), UserService::setEmail()/createLoginLink(), BotService; POST /register, POST /register/verify, GET /auth/tg/{token}; users, email_accounts, email_verification_codes; views/register.php и views/verify-email.php.
- **Описание:** verified email account автоматически присоединяется к строке users, найденной по ранее самодекларированному и неподтверждённому Telegram receipt email.
- **Attack scenario:** атакующий записывает email будущей жертвы в свой Telegram-профиль у бота; жертва позднее подтверждает этот email и создаёт пароль; email_accounts привязывается к Telegram identity атакующего.
- **Impact:** устойчивый доступ к кабинету, подпискам, покупкам и поддержке жертвы через Telegram magic links.
- **Evidence:** src/Telegram/BotService.php:226-244,340-343,1272-1280; src/Domain/UserService.php:72-82,161-182; src/Domain/EmailAuthService.php:24-52,65-127; database/schema.sql:63-81,699-718.
- **Dynamic validation:** CONFIRMED, DV-AUTH-01: email_accounts.user_id был перенесён на Telegram user в disposable SQLite.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** разделить receipt email и verified login identity; убрать автоматический merge по users.email; выполнять identity linking только через flow, подтверждающий обе стороны.
- **Regression test:** Telegram user с victim@example.test и email_verified_at=NULL не должен получить новый email_accounts жертвы, а его magic link не должен открывать её кабинет.

### AUTHZ-001 / WEB-01 — Обход RBAC и host-разделения через encoded path

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; результат зависит от доступных оператору исходных прав и состава admin host.
- **CWE / OWASP:** CWE-863; A01:2021 Broken Access Control.
- **Компонент:** front-controller и Router::dispatch(); административные маршруты, включая /admin/users/{id}; UI карточки пользователя.
- **Описание:** public/index.php применяет host/RBAC guard к undecoded path, а Router затем выполняет rawurldecode; одна строка запроса получает две разные security-интерпретации.
- **Attack scenario:** operator с system, но без users, запрашивает /admin%2Fusers/1; guard не распознаёт секцию users, Router декодирует slash и вызывает users handler.
- **Impact:** чтение и вызов административных функций вне разрешённой секции, включая связанные подписки, платежи, устройства, ключи и рефералы.
- **Evidence:** public/index.php:22,42-105; src/Core/Router.php:27-60; маршрут /admin/users/{id} и views/admin/user.php.
- **Dynamic validation:** CONFIRMED, DV-AUTHZ-02: canonical path вернул 403, encoded path — 200.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** канонизировать path ровно один раз до host/RBAC/routing; отклонять encoded separators, double encoding и неоднозначные формы; сохранить method-level authorization.
- **Regression test:** матрица canonical, percent-encoded и double-encoded путей всегда выбирает одну секцию и возвращает одинаковый 403 без вызова handler.

### AUTHZ-002 — Fail-open RBAC для оператора без admin_permissions

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; требуется зафиксировать provisioning и реальную роль operator.
- **CWE / OWASP:** CWE-862; A01:2021 Broken Access Control.
- **Компонент:** Auth::canAdmin(), admin section middleware; admin_permissions; все admin UI кроме staff.
- **Описание:** отсутствие permission rows трактуется как разрешение всех секций, кроме staff, вместо deny-by-default.
- **Attack scenario:** создаётся active operator, для которого строки permission не записались либо были удалены; он открывает /admin/users/1 и /admin/settings.
- **Impact:** доступ к пользовательским данным, VPN control plane, платежной и system-конфигурации вне выданных прав.
- **Evidence:** src/Core/Auth.php:61-77; public/index.php:81-105; database/schema.sql:3-21.
- **Dynamic validation:** CONFIRMED, DV-AUTHZ-01: operator с нулём permission rows получил HTTP 200 на users и settings.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** owner сделать единственным явным bypass; для operator отсутствие grant всегда означает deny; создавать staff и permissions атомарно.
- **Regression test:** новый operator без rows получает 403 на каждую секцию; удаление последнего grant не расширяет доступ.

### DB-BL-01 / DB-BL-02 / PAY-04 / PAY-05 / PAY-01 (audit/15) — Потеря оплаченных entitlement

- **Severity:** High по объединённой оценке audit/15; audit/07 и audit/08 оценивали отдельные ветки как Medium. **Класс:** подтверждённая уязвимость бизнес-логики.
- **CVSS 4.0:** не рассчитан; финансовый impact и требования к параллельности нуждаются в отдельном scoring.
- **CWE / OWASP:** CWE-362; A04:2021 Insecure Design.
- **Компонент:** DeviceUpgradeService::create()/complete(), SubscriptionRenewalService::complete(), PromoCodeService::redeem(), SubscriptionAdminService::updateLimits()/setExpiration(); device_upgrade_orders, subscription_renewal_orders, subscriptions; кабинетные purchase routes/UI.
- **Описание:** оплаченные действия сохраняют либо применяют абсолютный snapshot лимита/срока вне одной транзакции с subscription row; два действия могут схлопнуться в одно.
- **Attack scenario:** пользователь создаёт два addon/renewal заказа до завершения первого, оба оплачиваются и завершаются одновременно или почти одновременно.
- **Impact:** оплаченная единица устройства, трафика или период подписки теряется; возможны chargeback, спор и ручное восстановление.
- **Evidence:** src/Payment/DeviceUpgradeService.php:24-76,97-133; src/Payment/SubscriptionRenewalService.php:25-111,198-252; src/Domain/PromoCodeService.php:103-199; src/Vpn/SubscriptionAdminService.php:46-77; database/schema.sql:670-697,731-811.
- **Dynamic validation:** PARTIALLY CONFIRMED: DV-PAY-04 дал итог 2 вместо 3 для двух device addon; renewal interleaving остаётся NEEDS EXTERNAL ENVIRONMENT на локальном multi-worker MySQL/fake-3X-UI стенде.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** хранить экономическую дельту; блокировать order и subscription в одной транзакции; атомарно increment/extend; фиксировать action_id; remote sync вынести в durable ordered outbox.
- **Regression test:** два параллельных addon дают сумму обеих дельт; два 30-day renewal дают +60 дней; повтор completion идемпотентен; порядок завершения не влияет на итог на SQLite и MySQL/MariaDB.

### 3XUI-01 / PR-05 (audit/10) — Stored SSRF в 3X-UI и remote subscription URL

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от прав operator и доступных серверу внутренних сетей.
- **CWE / OWASP:** CWE-918; A10:2021 Server-Side Request Forgery.
- **Компонент:** AdminController::saveNode(), InboundSyncService::sync(), ThreeXUiClient::request()/fetchPublicSubscription(), SubscriptionService::visibleLinks(), HttpClient::request(); vpn_nodes.base_url, subscription_url_template, vpn_accesses.remote_subscription_url; /admin/nodes* и публичный subscription fetch.
- **Описание:** URL проверяются как синтаксические HTTP URL, но не проходят scheme/port/resolved-IP policy; loopback/private/link-local и DNS rebinding не блокируются.
- **Attack scenario:** operator с vpn сохраняет node или template на внутренний адрес либо в БД уже находится remote_subscription_url на loopback; запрос выполняется при save/sync/provisioning/cron/view.
- **Impact:** доступ сервером к localhost, metadata и private services, внутреннее сканирование, частичное раскрытие ответов/ошибок.
- **Evidence:** src/Http/AdminController.php:472-559; src/Vpn/InboundSyncService.php:15-67; src/Vpn/ThreeXUiClient.php:617-772,896-904; src/Core/HttpClient.php:15-91; src/Vpn/SubscriptionService.php:153-213,245-284,339-375.
- **Dynamic validation:** CONFIRMED, DV-3XUI-01 и DV-SUB-05 доставили loopback URL в fake transport.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** единый OutboundUrlPolicy на каждый connect: production HTTPS, allowlist ports, запрет non-global IP всех A/AAAA, pin resolved IP с сохранением SNI, проверка redirects/rebinding; private endpoints — только explicit owner allowlist и egress firewall.
- **Regression test:** corpus loopback/RFC1918/link-local/ULA/CGNAT/IPv4 variants/redirect/rebinding отклоняется до transport; разрешённый public host pin-ится и проходит TLS hostname validation.

### 3XUI-02 — Повторное использование credentials после смены endpoint и transport downgrade

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от прав operator и сетевой позиции.
- **CWE / OWASP:** CWE-522, CWE-319, CWE-295; A02:2021 Cryptographic Failures.
- **Компонент:** AdminController::saveNode(), ThreeXUiClient::request()/ensureLogin(), HttpClient; encrypted credential columns vpn_nodes; POST /admin/nodes/{id}; node form UI.
- **Описание:** пустые secret fields при смене scheme/host/port сохраняют старые token/login/password и сразу отправляют их новому endpoint; UI также допускает HTTP и verify_tls=false.
- **Attack scenario:** operator меняет только base_url существующего узла на свой endpoint и оставляет secret fields пустыми либо использует HTTP/TLS-disable через MITM-путь.
- **Impact:** кража API token или login/password 3X-UI и захват удалённой панели в пределах их прав.
- **Evidence:** src/Http/AdminController.php:472-547; views/admin/nodes/form.php:25-50; src/Vpn/ThreeXUiClient.php:741-813; src/Core/HttpClient.php:41-49,65-71; database/schema.sql:163-179.
- **Dynamic validation:** CONFIRMED, DV-3XUI-02: после смены base_url старый synthetic token сохранился и расшифровался.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** привязать credentials к canonical authority; при его изменении очистить secrets и отключить node до owner re-entry; запретить downgrade и verify_tls=false в production; поддержать private CA bundle.
- **Regression test:** смена host/scheme/port без повторного secret оставляет credentials NULL и не вызывает transport; смена display name сохраняет их; HTTP/self-signed endpoint отклоняется.

### 3XUI-04 — Локальный expiry не гарантирует удалённый revoke

- **Severity:** High. **Класс:** подтверждённая статическим data-flow уязвимость.
- **CVSS 4.0:** не рассчитан; нужен provider-state сценарий и оценка срока сохранения доступа.
- **CWE / OWASP:** CWE-672; A01:2021 Broken Access Control.
- **Компонент:** SubscriptionAdminService::adjustDays()/setExpiration()/syncRemote(), ProvisioningService::expireDue()/disableSubscription(), ThreeXUiClient; subscriptions и vpn_accesses; admin subscription routes и публичные /s/{token}.
- **Описание:** local subscription переводится в expired до подтверждения disable на всех nodes; failed access получает error и больше не попадает в обычный expiry retry.
- **Attack scenario:** admin устанавливает прошлый expires_at, один node timeout/отклоняет auth, а пользователь продолжает использовать ранее импортированный raw key.
- **Impact:** кабинет скрывает подписку, но удалённый VPN access остаётся активным без автоматического восстановления revoke.
- **Evidence:** src/Vpn/SubscriptionAdminService.php:27-71,288-324; src/Vpn/ProvisioningService.php:187-200,400-420; src/Vpn/ThreeXUiClient.php:97-128; src/Http/SubscriptionController.php:25-68,103-118.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: нужен stateful local fake node с first-fail/second-success; статический статус исходного finding не изменён.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** двухфазный revocation_pending; durable per-access jobs с lease/backoff и verification; terminal expired только после всех nodes либо отдельный local/remote status.
- **Regression test:** при падении второго node public access сразу закрыт, но durable retry остаётся; после восстановления node отключается, повтор job идемпотентен, error accesses также подбираются.

### TG-02 — Forum topic ID не scoped по chat ID

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от смены support forum и Telegram topic reuse.
- **CWE / OWASP:** CWE-639; A01:2021 Broken Access Control.
- **Компонент:** BotService::handleForumMessage(), TicketService::findByTopic(); Telegram webhook; tickets.forum_topic_id; support/admin ticket UI.
- **Описание:** Telegram message_thread_id уникален только внутри chat, но приложение хранит и ищет его как глобальный ключ без forum chat ID.
- **Attack scenario:** после смены support forum в новой группе создаётся topic с ID старого ticket; reply или /close направляется в чужой старый ticket.
- **Impact:** cross-user disclosure, закрытие не того обращения и нарушение целостности истории поддержки.
- **Evidence:** src/Telegram/BotService.php:80-83,488-515; src/Domain/TicketService.php:57-77,247-251; database/schema.sql:467-500; src/Http/AdminController.php:2019-2068,2407-2443.
- **Dynamic validation:** CONFIRMED, DV-TG-01: два tickets с одинаковым topic ID маршрутизировались без chat scope.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** хранить composite forum_chat_id + forum_topic_id, создать UNIQUE composite index, мигрировать legacy mappings с quarantine ambiguous rows.
- **Regression test:** одинаковый topic ID в двух chats адресует только точный composite key; ambiguous legacy row не принимает reply/close.

### FUB-01 — Update package не подтверждает publisher authenticity

- **Severity:** High. **Класс:** подтверждённая уязвимость supply chain.
- **CVSS 4.0:** не рассчитан; exploit требует owner upload/compromised delivery channel.
- **CWE / OWASP:** CWE-345, CWE-494; A08:2021 Software and Data Integrity Failures.
- **Компонент:** UpdateService::validateArchive()/installArchive(), bin/make-update.php; POST /admin/updates; app_updates и update UI.
- **Описание:** SHA-256 находятся в том же недоверенном update.json и доказывают лишь внутреннюю согласованность, но не личность издателя.
- **Attack scenario:** атакующий подменяет канал релиза или убеждает owner загрузить self-authored ZIP с корректно пересчитанными hashes.
- **Impact:** произвольная запись PHP-файлов и выполнение migration SQL с правами приложения; полный compromise code/DB.
- **Evidence:** src/Update/UpdateService.php:81-183; bin/make-update.php:24-50; src/Http/AdminController.php:1748-1768; database/schema.sql:647-660.
- **Dynamic validation:** CONFIRMED, DV-UPDATE-01: unsigned ZIP версии 0.3.43 принят validateArchive().
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** detached Ed25519 signature над canonical manifest и archive digest; pinned public keys вне обновляемых путей; key rotation/revocation и anti-rollback policy; проверка до extraction/DB record.
- **Regression test:** unsigned, wrong-key, modified и replayed package отклоняются без lock/file/SQL side effects; trusted active key принимается.

### INFRA-01 — Неаутентифицированный web-installer новой инсталляции

- **Severity:** High. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от окна публикации fresh instance.
- **CWE / OWASP:** CWE-306; A01:2021 Broken Access Control.
- **Компонент:** early installer branch public/index.php и InstallerController; GET/POST /install; install UI, .env и owner bootstrap.
- **Описание:** при APP_INSTALLED=false установочная форма доступна первому Internet-клиенту без out-of-band bootstrap authorization.
- **Attack scenario:** новая aaPanel site опубликована до завершения установки; удалённый посетитель первым задаёт domains/owner/bootstrap state.
- **Impact:** захват новой инсталляции и её control plane.
- **Evidence:** public/index.php:22-33; src/Http/InstallerController.php:27-121,163-208; install routes/UI.
- **Dynamic validation:** CONFIRMED, DV-INFRA-02: anonymous GET /install вернул 200 и форму; destructive POST не выполнялся.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** CLI-only bootstrap либо одноразовый out-of-band token/local network allowlist; после setup route должен быть недоступен на уровне web-server и приложения.
- **Regression test:** fresh /install без bootstrap token получает 403; token одноразовый, expiring и не попадает в logs; после install любые запросы отклоняются.

### REL-01 — Неатомарный claim и длинная SQLite write-транзакция legacy import

- **Severity:** High. **Класс:** подтверждённый security-relevant reliability/DoS defect, не переименованный в классическую уязвимость.
- **CVSS 4.0:** не рассчитан; условия зависят от DB driver и размера import.
- **CWE / OWASP:** CWE-362, CWE-400; A04:2021 и API4:2023.
- **Компонент:** LegacyImportService::import(), Database::transaction(); POST /admin/backups/imports/{id}; legacy_imports и legacy_import_users; backups UI.
- **Описание:** status проверяется до отдельной записи importing, затем до 50 000 users и N+1 операции выполняются в одной BEGIN IMMEDIATE; catch может перезаписать чужой успешный status.
- **Attack scenario:** owner делает двойной submit либо два owner-процесса запускают import; параллельно другие запросы пытаются писать SQLite.
- **Impact:** повторный import, SQLITE_BUSY, блокировка платежей/tickets/jobs/devices и ошибочный итоговый failed.
- **Evidence:** src/Import/LegacyImportService.php:121-127,152-155,188-412,638-697,759-863; src/Core/Database.php:35-38,61-89; public/index.php:245-247.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: two-worker import и большая валидная SQLite fixture не запускались.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** atomic conditional claim с lease/attempt; resumable batches/checkpoints; pagination вместо fetchAll; условный finalize только владельцем lease.
- **Regression test:** два запуска одного id дают один claim; короткий concurrent writer укладывается в budget; resume не дублирует balance/subscription/provisioning.

### VPN-01 — Provisioning одного доступа выполняется несколькими исполнителями

- **Severity:** High. **Класс:** подтверждённый security-relevant concurrency defect.
- **CVSS 4.0:** не рассчитан; требуется multi-worker provider-state test.
- **CWE / OWASP:** CWE-362; A04:2021 Insecure Design.
- **Компонент:** ProvisioningService::provisionOrder()/provisionTarget(), ThreeXUiClient, PaymentService::markPaid(); subscriptions, vpn_accesses; payment webhooks, provision_order job и admin retry.
- **Описание:** локальная subscription уникальна по order, но внешняя provisioning-фаза не имеет lease; второй executor может выполнить тот же 3X-UI create/update до finalize первого.
- **Attack scenario:** webhook retry, stale job recovery и ручной retry пересекаются при медленном fake/3X-UI ответе.
- **Impact:** повторный create/update, перетирание remote state, неверный local status, двойное уведомление и возможная коллизия client_email между subscriptions.
- **Evidence:** src/Vpn/ProvisioningService.php:31-84,204-243,300-398,529-566; src/Vpn/ThreeXUiClient.php:27-94; src/Payment/PaymentService.php:388-415; database/schema.sql:345-366,399-418.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: требуется synchronized multi-worker stateful fake node.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** per-subscription/access lease_token + lease_until; finalize только owner lease; UNIQUE(node_id, normalized client_email); stable remote idempotency UUID; не provision при unchanged paid transition вне recovery flow.
- **Regression test:** два executors дают один remote call/notify; stale lease response не меняет state; crash recovery завершает существующую сущность.

### UPD-01 / FUB-03 / FUB-04 — Updater не сериализован и неатомарен относительно БД

- **Severity:** High по audit/15; FUB-03 и FUB-04 отдельно были Medium. **Класс:** подтверждённая security/integrity проблема.
- **CVSS 4.0:** не рассчитан; требует различать ошибочный trusted update и malicious owner-supplied archive.
- **CWE / OWASP:** CWE-362, CWE-703/CWE-755; A04:2021 и A08:2021.
- **Компонент:** UpdateService::installArchive()/restoreBackup(), public maintenance gate; POST /admin/updates; app_updates, filesystem и migrations.
- **Описание:** maintenance marker не является долгоживущим mutex, admin mutations не блокируются, а rollback восстанавливает только files и всё равно может сообщить rolled_back.
- **Attack scenario:** два owner update пересекаются либо первая SQL migration проходит, следующая падает.
- **Impact:** смешанные версии файлов, повтор/частичное применение SQL, старая codebase с новой schema и неработоспособное приложение.
- **Evidence:** src/Update/UpdateService.php:20-77,124-212; public/index.php:54-58,236-247; database/schema.sql:647-660. Игнорируются результаты части ZIP/write операций: UpdateService.php:127-141,186-212.
- **Dynamic validation:** PARTIALLY CONFIRMED, DV-UPDATE-03: files восстановлены и status rolled_back, но probe table осталась; parallel mutex-часть NEEDS EXTERNAL ENVIRONMENT.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** удерживаемый OS flock + DB active-install claim; блок mutating admin/cron; staged release switch; проверенный DB snapshot/restore или forward-only recovery; status rollback_failed/manual_recovery_required при неполноте.
- **Regression test:** второй installer получает update_in_progress до side effects; fail migration N возвращает точные file hashes и schema либо честно оставляет manual recovery lock/artifact; fault injection на каждой ZIP/write операции.

## 4. Medium

### AUTH-02 — Отсутствует application-level rate limiting login

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; вероятность takeover зависит от качества реальных credentials и edge controls.
- **CWE / OWASP:** CWE-307; A07:2021 Identification and Authentication Failures.
- **Компонент:** EmailAuthService::login(), WebController user login, AdminController::login(); POST /login/email и POST /admin/login; users/email_accounts/admins; login forms.
- **Описание:** user/admin login ограничен только usleep(500000); persisted IP/account bucket, backoff, 429 и lock policy отсутствуют.
- **Attack scenario:** Internet-клиент получает собственную session/CSRF и параллельно выполняет brute force или credential stuffing.
- **Impact:** takeover пользователя или admin при подборе/повторно используемом пароле; нагрузка на password hashing/PHP workers.
- **Evidence:** src/Domain/EmailAuthService.php:130-141; src/Http/WebController.php:95-105; src/Http/AdminController.php:93-109; public/index.php:109-110,154-155; deploy/nginx-vpn-cabinet.conf:4-15; login-attempt storage отсутствует в schema.
- **Dynamic validation:** CONFIRMED, DV-AUTH-02: 6 user и 6 admin failures вернули 302 без 429/Retry-After.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** atomic limiter по normalized identifier + IP, отдельный IP/global bucket, exponential backoff, Retry-After и admin alerting; MFA для admin; не использовать длительный username-only lockout.
- **Regression test:** N+1 попытка получает одинаковый generic 429; параллельные requests не обходят bucket; успешный login и другой IP следуют документированной политике.

### AUTH-04 — OTP issuance допускает mail abuse и неатомарный cooldown

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; impact зависит от SMTP quota и concurrency.
- **CWE / OWASP:** CWE-799; A04:2021 Insecure Design.
- **Компонент:** EmailAuthService registration/reset/email-change issuance; POST /register, /password/forgot, /cabinet/profile/email/request; email_verification_codes; auth/profile forms.
- **Описание:** registration не имеет cooldown, а reset/email-change делают SELECT cooldown и UPSERT/send вне atomic compare-and-set.
- **Attack scenario:** неаутентифицированный клиент повторно регистрирует один email или несколько workers одновременно проходят старый cooldown.
- **Impact:** email flood, расход SMTP quota, репутационный ущерб и инвалидирование предыдущего OTP последним request.
- **Evidence:** src/Domain/EmailAuthService.php:24-62,231-279,366-400; src/Http/WebController.php:115-129,175-193,360-394; database/schema.sql:709-718.
- **Dynamic validation:** CONFIRMED для registration: DV-AUTH-04 отправил два письма; concurrent reset на SQLite MITIGATED сериализацией и требует MySQL retest.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** единый atomic issuance limiter/cooldown по email/IP/purpose, event counter и send только победителю conditional claim.
- **Regression test:** sequential и concurrent batch создаёт и отправляет не более одного OTP в окне; previous code не инвалидируется без успешной новой issuance.

### AUTH-05 — Смена recovery email без recent re-authentication

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; exploit предполагает украденную active session.
- **CWE / OWASP:** CWE-620; A07:2021 Identification and Authentication Failures.
- **Компонент:** EmailAuthService::beginEmailChange()/verifyEmailChange(); profile email routes/UI; email_verification_codes и email_accounts.
- **Описание:** possession нового email OTP достаточно для смены recovery credential; текущий пароль, MFA или recent-auth marker не требуются.
- **Attack scenario:** атакующий с украденной user session инициирует смену на контролируемый email и подтверждает собственный mailbox.
- **Impact:** временный session hijack превращается в постоянный account takeover и recovery control.
- **Evidence:** src/Domain/EmailAuthService.php:231-319; src/Http/WebController.php:360-394; public/index.php:123-124; database/schema.sql:699-718.
- **Dynamic validation:** CONFIRMED, DV-AUTH-05 изменил email synthetic user без current password.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** требовать current password либо недавнюю MFA/re-auth до issuance и verify; уведомлять старый email и позволять revoke.
- **Regression test:** valid OTP без recent-auth не меняет email_accounts.email; expired recent-auth требует повторного подтверждения.

### AUTH-06 / CSPR-05 — Password reset не отзывает sessions и magic links

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от срока жизни PHP session/login token.
- **CWE / OWASP:** CWE-613; A07:2021 Identification and Authentication Failures.
- **Компонент:** EmailAuthService::resetPassword(), Auth::user()/logout(), UserService login tokens; password reset и GET /auth/tg/{token}; PHP sessions и login_tokens.
- **Описание:** reset обновляет password_hash и удаляет OTP, но не повышает auth epoch, не отзывает другие sessions и unused login tokens.
- **Attack scenario:** владелец сбрасывает пароль после кражи cookie или magic link, но атакующий продолжает использовать прежний credential.
- **Impact:** reset не прекращает compromise; доступ сохраняется до внешнего session GC/expiry.
- **Evidence:** src/Domain/EmailAuthService.php:179-221; src/Core/Auth.php:11-38,87-96; src/Domain/UserService.php:161-183; database/schema.sql:540-559.
- **Dynamic validation:** CONFIRMED, DV-AUTH-06: старая session и unused login token остались пригодны после reset.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** users.auth_epoch/password_changed_at и проверка на каждом request; revoke user sessions и login/link tokens в той же транзакции reset; UI revoke-all.
- **Regression test:** две sessions и outstanding token до reset после commit дают 401/login redirect; новый пароль работает, старый нет.

### AUTH-07 / WEB-02 — Auth state меняется по GET и HEAD

- **Severity:** Medium по AUTH-07; глобальная HEAD-проблема отдельно была Low. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от browser/prefetch behavior и владения login link.
- **CWE / OWASP:** CWE-352, CWE-650; A01:2021 и A04:2021.
- **Компонент:** Router::dispatch(), WebController::telegramLogin(), UserService::consumeLoginToken(); GET/HEAD /auth/tg/{token}; login_tokens.
- **Описание:** Router маршрутизирует HEAD в GET handler, а magic-link GET сразу меняет session и consumes token без confirmation/CSRF.
- **Attack scenario:** attacker заставляет браузер, crawler или prefetcher открыть собственный bearer link; HEAD уже логинит session в аккаунт атакующего.
- **Impact:** login CSRF/session swapping, ошибочные покупки/тикеты в чужом аккаунте и преждевременное уничтожение одноразовой ссылки.
- **Evidence:** src/Core/Router.php:27-33; public/index.php:119; src/Http/WebController.php:84-93; src/Domain/UserService.php:161-182; src/Core/Auth.php:33-38.
- **Dynamic validation:** CONFIRMED, DV-AUTH-07/DV-WEB-01: HEAD установил auth session и used_at; generic HEAD вызвал GET handler.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** HEAD всегда side-effect-free; GET показывает no-store interstitial; завершение login только POST с session-bound CSRF и явным подтверждением.
- **Regression test:** HEAD/GET не меняют session/used_at; POST без CSRF — 419; valid POST consumes token один раз и регенерирует session ID.

### PAY-01 — Неаутентифицированная resource amplification через YooKassa webhook

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от provider rate/quota и edge limits.
- **CWE / OWASP:** CWE-400; API4:2023 Unrestricted Resource Consumption, A04:2021.
- **Компонент:** WebhookController::yooKassa(), PaymentService::acceptYooKassaWebhook(), YooKassaGateway::getPayment(); POST /webhooks/yookassa; webhook_events/payment tables.
- **Описание:** неизвестный event ID без локальной аутентификации вызывает server-to-server provider lookup; application-level body/request budget отсутствует.
- **Attack scenario:** внешний клиент отправляет множество синтаксически допустимых неизвестных IDs и заставляет сервер делать по одному дорогому GET к YooKassa.
- **Impact:** исчерпание outbound quota/workers, замедление webhook processing и DoS.
- **Evidence:** src/Http/WebhookController.php:53-66; src/Payment/PaymentService.php:269-300; src/Payment/YooKassaGateway.php:86-105; public/index.php:144.
- **Dynamic validation:** CONFIRMED, DV-PAY-01: 5 неизвестных IDs породили 5 fake provider GET; 2 MiB body дошло до app без 413.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** edge/app limiter и body limit, дешёвая schema validation, bounded queue/provider lookup budget, dedupe до network where safe.
- **Regression test:** burst неизвестных IDs ограничивается; provider fake получает не больше budget; oversized body отклоняется 413 до JSON/provider call.

### PAY-02 — Нефинальное YooKassa событие поглощает финальный webhook

- **Severity:** Medium. **Класс:** подтверждённая уязвимость бизнес-логики.
- **CVSS 4.0:** не рассчитан; требуется подтвердить provider event-key semantics.
- **CWE / OWASP:** CWE-345, CWE-841; A04:2021 Insecure Design.
- **Компонент:** PaymentService webhook claim/finalize; POST /webhooks/yookassa; webhook_events.processed_at и order tables.
- **Описание:** idempotency row помечается processed после первого нефинального события; последующий succeeded/canceled с тем же key подавляется.
- **Attack scenario:** pending/нефинальный provider event приходит раньше terminal update с тем же event key.
- **Impact:** оплаченный order остаётся pending/невыданным либо cancellation не применяется.
- **Evidence:** src/Payment/PaymentService.php:269-300,418-439; database/schema.sql:576-584.
- **Dynamic validation:** CONFIRMED, DV-PAY-02: pending поставил processed_at, final replay был подавлен.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** разнести received, verified и finalized states; terminal idempotency завершать только после фактической terminal transition; хранить provider object revision/status.
- **Regression test:** pending → succeeded и pending → canceled одного key выполняют terminal transition ровно один раз.

### PAY-03 — Stale unfinished webhook claim не имеет lease/recovery

- **Severity:** Medium. **Класс:** подтверждённая уязвимость надёжности платежного workflow.
- **CVSS 4.0:** не рассчитан; зависит от crash point и reconciliation SLA.
- **CWE / OWASP:** CWE-703; A04:2021 Insecure Design.
- **Компонент:** PaymentService webhook claim; webhook_events.
- **Описание:** row с processed_at IS NULL считается занятым бессрочно; lease owner/expiry, retry count и stale recovery отсутствуют.
- **Attack scenario:** worker падает после INSERT claim и до finalize/cleanup; provider повторяет valid event.
- **Impact:** законное событие постоянно подавляется, заказ остаётся незавершённым.
- **Evidence:** src/Payment/PaymentService.php:418-439; database/schema.sql:576-584.
- **Dynamic validation:** CONFIRMED, DV-PAY-03: заранее вставленный stale claim не был перехвачен и остался незавершённым.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** lease_token, lease_until, attempts и conditional takeover; reconciliation для stale claims; idempotent downstream completion.
- **Regression test:** expired claim перехватывается одним worker и завершается один раз; active lease не крадётся.

### DB-BL-03 — Повторное fulfilment заказа каталога

- **Severity:** Medium. **Класс:** подтверждённая статическим data-flow уязвимость бизнес-логики.
- **CVSS 4.0:** не рассчитан; фактический impact зависит от ручного fulfilment процесса.
- **CWE / OWASP:** CWE-841; A04:2021 Insecure Design.
- **Компонент:** CatalogService::complete(), TicketService::create(); POST /cabinet/catalog/{code}/{provider}; catalog_orders, tickets, ticket_messages; catalog UI.
- **Описание:** order переводится в processing, затем ticket создаётся в отдельной транзакции, и только после этого ticket_id/paid записываются обратно; уникального source link нет.
- **Attack scenario:** crash после TicketService::create() или два concurrent completion из processing повторяют создание ticket.
- **Impact:** одна оплата создаёт несколько обращений и потенциально несколько ручных выдач товара/услуги.
- **Evidence:** src/Payment/CatalogService.php:120-164; src/Domain/TicketService.php:24-77; database/schema.sql:827-846; public/index.php:133.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: требуется deterministic failpoint между ticket create и order link либо synchronized workers.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** уникальный fulfilment/action key и catalog_order_id на ticket; создавать/link-ить в одной транзакции либо через idempotent outbox.
- **Regression test:** failpoint и parallel completion оставляют один root ticket/message, один ticket_id и paid.

### 3XUI-03 / DOS-02 — Неограниченный размер внешнего HTTP response

- **Severity:** Medium. **Класс:** подтверждённая уязвимость resource consumption.
- **CVSS 4.0:** не рассчитан; зависит от достижимости/контроля upstream endpoint.
- **CWE / OWASP:** CWE-400; A04:2021 и API4:2023.
- **Компонент:** HttpClient::request(); ThreeXUiClient, TelegramApi, SubscriptionService и payment integrations.
- **Описание:** CURLOPT_RETURNTRANSFER и автоматическая decompression собирают весь body в PHP string, после чего JSON decode создаёт второе representation; hard byte cap отсутствует.
- **Attack scenario:** compromised/misconfigured configured endpoint возвращает большой chunked/gzip body до timeout.
- **Impact:** memory exhaustion PHP worker/cron, starvation и повторяющийся DoS.
- **Evidence:** src/Core/HttpClient.php:15-91; src/Vpn/ThreeXUiClient.php:238-425,677-737; src/Telegram/TelegramApi.php:22-41,136-149; src/Vpn/SubscriptionService.php:153-221.
- **Dynamic validation:** CONFIRMED, DV-3XUI-03: 2 MiB body полностью оказался в памяти, delta около 2.1 MiB.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** streaming write callback с лимитом decompressed bytes; per-use-case budgets, header/content-type limits, JSON depth/item bounds и controlled exception.
- **Regression test:** limit принимается, limit+1/chunked/gzip прерывается с bounded memory и без state changes; cron продолжает другие nodes.

### SUB-01 — Самодекларируемый HWID позволяет обход и исчерпание device limit

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от выбранного client/protocol и значения device limit.
- **CWE / OWASP:** CWE-290, CWE-345; A04:2021 Insecure Design.
- **Компонент:** SubscriptionController::show(), SubscriptionService::registerDevice(); GET /s/{token} с X-HWID/другими headers; device_registrations.
- **Описание:** client-controlled header считается идентичностью устройства без подписи или activation credential.
- **Attack scenario:** bearer holder повторяет один ID для обхода физической уникальности либо генерирует разные IDs и занимает все slots.
- **Impact:** device-limit не соответствует устройствам; легитимному владельцу можно отказать в регистрации нового устройства.
- **Evidence:** src/Http/SubscriptionController.php:25-68; src/Vpn/SubscriptionService.php:453-503; database/schema.sql:420-432; config/app.php:51-53.
- **Dynamic validation:** CONFIRMED, DV-SUB-01: два произвольных X-HWID были приняты как два устройства.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** не считать header proof; использовать signed client activation/device credential; ограничить length/format и дать owner revoke/rename flow.
- **Regression test:** произвольная смена header не создаёт trusted slot; forged/oversized identifiers отклоняются, valid activation идемпотентна.

### SUB-02 — Subscription bearer token даёт анонимное управление устройствами

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; exploit требует утечки subscription capability.
- **CWE / OWASP:** CWE-863; A01:2021 Broken Access Control.
- **Компонент:** SubscriptionController::view()/deleteDevice(); /s/{token}/view и POST /s/{token}/devices/{deviceId}/delete; device_registrations; subscription UI.
- **Описание:** один bearer используется и для чтения VPN config, и как management credential; user authentication не требуется.
- **Attack scenario:** получив sub-link, атакующий открывает view, получает CSRF той же anonymous session и удаляет device row.
- **Impact:** нарушение доступа/лимита владельца и расширение blast radius утечки read capability.
- **Evidence:** src/Http/SubscriptionController.php:71-169; public/index.php:148-150; src/Vpn/SubscriptionService.php device lookup/delete; database/schema.sql:420-432.
- **Dynamic validation:** CONFIRMED, DV-SUB-03: device удалён bearer+CSRF без user login.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** raw subscription token сделать read-only; management — authenticated owner session или отдельный rotatable credential с меньшим scope.
- **Regression test:** anonymous bearer POST получает 401/403 и не меняет row; owner session может удалить только device своей subscription.

### SUB-03 — Subscription credentials хранятся plaintext в DB и cache

- **Severity:** Medium. **Класс:** подтверждённая уязвимость data protection.
- **CVSS 4.0:** не рассчитан; exploit предполагает read access к DB/cache/backup.
- **CWE / OWASP:** CWE-312; A02:2021 Cryptographic Failures.
- **Компонент:** SubscriptionService client payload/cache; subscriptions.subscription_token, vpn_accesses.raw_links/remote_subscription_url; storage/cache/subscription-*.txt; /s/{token} и /view.
- **Описание:** lookup bearer, готовые VLESS/raw links и cached subscription сохраняются в пригодном для немедленного использования виде.
- **Attack scenario:** локальный процесс, backup reader или DB/cache compromise читает storage и повторно использует token/keys.
- **Impact:** массовая кража VPN доступа и обход account authentication.
- **Evidence:** src/Vpn/SubscriptionService.php:153-233,245-286; database/schema.sql:345-372,399-418; storage/cache subscription path, описанный в audit/10.
- **Dynamic validation:** CONFIRMED в audit/18: synthetic raw markers найдены в DB/cache.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** token lookup по keyed hash, raw credentials encrypt at rest, cache encrypt/avoid plaintext и очищать/ротировать при revoke; минимизировать backup inclusion.
- **Regression test:** DB/cache/full-backup scan не находит raw token/key marker; lookup/rotation/revocation продолжают работать.

### TG-01 — Support forum не проверяет роль отправителя

- **Severity:** Medium. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; exploit зависит от membership/post permissions forum.
- **CWE / OWASP:** CWE-862; A01:2021 Broken Access Control.
- **Компонент:** BotService::handleForumMessage(), TicketService::addOperatorMessage()/close(); Telegram webhook; tickets/ticket_messages.
- **Описание:** факт сообщения в configured supergroup/topic трактуется как полномочие operator; from.id не сопоставляется с active admin/support grant.
- **Attack scenario:** обычный участник forum пишет reply, /tpl или /close в ticket topic.
- **Impact:** фишинг от имени поддержки, отправка media/link, изменение/закрытие ticket.
- **Evidence:** src/Telegram/BotService.php:80-83,488-515; src/Domain/TicketService.php:125-177,200-238; database/schema.sql:3-21,467-525.
- **Dynamic validation:** CONFIRMED, DV-TG-01: arbitrary actor создал operator messages с admin_id=NULL.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** mapping admin_id ↔ telegram_user_id/allowlist; проверка active admin и support grant; membership role только дополнительный контроль; fail closed.
- **Regression test:** member/disabled admin/admin без support не может reply/template/close; разрешённый actor создаёт attributed message/audit.

### TG-04 — Нет общего throttling Telegram-действий

- **Severity:** Medium. **Класс:** подтверждённая уязвимость resource/business abuse.
- **CVSS 4.0:** не рассчитан; зависит от Telegram delivery и provider quotas.
- **CWE / OWASP:** CWE-770; A04:2021 Insecure Design.
- **Компонент:** BotService private messages/callbacks/tickets/login/payment flows; Telegram webhook; users/tickets/orders и Bot API calls.
- **Описание:** CAPTCHA имеет собственные попытки, но общего per-user/per-action limiter для updates, tickets, magic links и payment creation нет.
- **Attack scenario:** Telegram user быстро повторяет callback/messages/actions, создавая DB и outbound API side effects.
- **Impact:** flood тикетов/ссылок/платежей, расход Telegram/provider quota и нагрузка приложения.
- **Evidence:** src/Telegram/BotService.php:126-486; src/Telegram/BotAccessGate.php:20-23,94-134 показывает только локальный CAPTCHA limit; общего limiter storage в schema нет.
- **Dynamic validation:** CONFIRMED как предпосылка в DV-TG-01: replay accepted без throttle; полноценный rate window не моделировался.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** atomic DB/Redis quotas per Telegram ID/action, лимит open tickets, webhook edge limiter и aggregated security events.
- **Regression test:** в пределах окна actions проходят; N+1 не создаёт DB/API side effect; buckets разделены по user/action и устойчивы к parallel requests.

### FUB-02 — Decompression/resource exhaustion через update ZIP

- **Severity:** Medium. **Класс:** подтверждённая уязвимость resource consumption.
- **CVSS 4.0:** не рассчитан; exploit требует privileged update upload или compromised supply channel.
- **CWE / OWASP:** CWE-409, CWE-400; A04:2021 Insecure Design.
- **Компонент:** UpdateService::installUpload()/validateArchive()/installArchive(); POST /admin/updates; storage/updates.
- **Описание:** ограничен только compressed upload; entry count, manifest size, per-entry/total uncompressed bytes и compression ratio не проверяются, payload несколько раз читается целиком.
- **Attack scenario:** owner загружает подменённый ZIP до 50 МБ с высоко сжимаемыми entries; invalid archive остаётся orphan после pre-validation move.
- **Impact:** PHP OOM, CPU/disk exhaustion, timeout и недоступность панели.
- **Evidence:** src/Update/UpdateService.php:20-43,81-121,150-170; config/app.php:82-84.
- **Dynamic validation:** CONFIRMED, DV-UPDATE-02: ZIP 2432 bytes с 2 MiB entry был принят.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** preflight ZipArchive metadata: entry count, manifest/per-entry/total sizes, ratio, duplicates/methods; streaming copy/hash; cleanup finally и storage quota.
- **Regression test:** каждый limit+1 corpus отклоняется до getFromName/install; storage/updates и app_updates не получают orphan.

### FUB-05 — Незашифрованный settings backup раскрывает bearer promo codes

- **Severity:** Medium. **Класс:** подтверждённая уязвимость data exposure.
- **CVSS 4.0:** не рассчитан; зависит от канала передачи backup и value promo codes.
- **CWE / OWASP:** CWE-200, CWE-312; A02:2021 Cryptographic Failures.
- **Компонент:** BackupService::createSettings()/SAFE_TABLES, PromoCodeService::redeem(), AdminController backup send; promo_codes, backup_records; backup UI/Telegram send.
- **Описание:** «безопасный» незашифрованный ZIP экспортирует действующие promo_codes.code и помечает contains_secrets=false.
- **Attack scenario:** settings backup уходит в неверный Telegram chat, копируется из storage или передаётся как несекретный файл.
- **Impact:** получатель redeem-ит активные codes и бесплатно создаёт/продлевает VPN service.
- **Evidence:** src/Backup/BackupService.php:24-40,98-137,401-409; src/Http/AdminController.php:1860-1903; views/admin/backups.php:51-59; src/Domain/PromoCodeService.php:78-190.
- **Dynamic validation:** CONFIRMED, DV-BACKUP-01: marker DYN-SECRET-PROMO найден в ZIP при contains_secrets=false.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** исключить/hash codes; если restore требует code — считать archive secret-bearing и encrypt; исправить manifest/UI; отозвать ранее раскрытые active codes.
- **Regression test:** active/expired/used promo markers отсутствуют во всех entries safe backup; manifest и UI точно отражают sensitivity.

### FUB-07 — Resource exhaustion через валидную legacy SQLite

- **Severity:** Medium. **Класс:** подтверждённая статическим data-flow security/integrity проблема.
- **CVSS 4.0:** не рассчитан; требует privileged import и зависит от PHP memory/time limits.
- **CWE / OWASP:** CWE-400; A04:2021 Insecure Design.
- **Компонент:** LegacyImportService analyze/import; owner import routes; legacy source SQLite, legacy_imports/legacy_import_users.
- **Описание:** даже при file-size limits выполняются full scans и fetchAll; users до 50 000 и partner_accruals/large cells обрабатываются без полного row/logical-byte/time budget.
- **Attack scenario:** owner загружает специально подготовленную или чрезмерно большую, но валидную legacy DB.
- **Impact:** PHP OOM, CPU/SQLite write lock, request timeout и storage growth.
- **Evidence:** src/Import/LegacyImportService.php:20-22,80-112,152-155,310-375,638-650,759-863.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: требуется adversarial, но bounded SQLite corpus; опасный OOM тест не запускался.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** preflight row/cell/total byte bounds, paginated fetch, worker isolation/progress budget, smaller batched transactions и abandoned-import quota.
- **Regression test:** user/accrual/cell/total/time limit+1 отклоняется до target mutation; staged artifact сохраняет честный cleanup status.

### FUB-08 — Update builder следует symlink вне source tree

- **Severity:** Medium. **Класс:** подтверждённая уязвимость release tooling.
- **CVSS 4.0:** не рассчитан; exploit требует symlink в build workspace.
- **CWE / OWASP:** CWE-59; A01:2021 Broken Access Control.
- **Компонент:** bin/make-update.php; release staging tree и output ZIP.
- **Описание:** RecursiveDirectoryIterator принимает isFile(), но не отвергает isLink и не сравнивает realpath с canonical root; hash_file/addFile следуют target.
- **Attack scenario:** compromised checkout содержит допустимо названный symlink на local secret вне tree.
- **Impact:** секрет/чужой файл попадает в распространяемый update package.
- **Evidence:** bin/make-update.php:23-49.
- **Dynamic validation:** CONFIRMED, DV-UPDATE-04: outside marker был включён в ZIP.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** reject file/dir symlinks; canonical containment; read/hash/add одни и те же bytes без TOCTOU; проверять add/close и post-build manifest.
- **Regression test:** internal/external/broken symlink и path swap отклоняются; marker вне root отсутствует в ZIP.

### FUB-10 — Неограниченное накопление news media

- **Severity:** Medium. **Класс:** подтверждённая security-relevant storage DoS проблема.
- **CVSS 4.0:** не рассчитан; требует content-admin и зависит от filesystem quota.
- **CWE / OWASP:** CWE-400; A04:2021 Insecure Design.
- **Компонент:** BroadcastService::storeMedia()/createAndQueue(), BackupService full backup; POST /admin/broadcasts, GET /news/media/{filename}; storage/news и broadcasts.
- **Описание:** есть per-file 10/50 MB limits, но нет global/per-admin bytes/count quota, delete/retention lifecycle и free-space reserve; full backup включает весь storage/news.
- **Attack scenario:** compromised/abusive content-admin многократно создаёт media broadcasts.
- **Impact:** заполнение диска и увеличение full backup до outage DB/log/update/backup.
- **Evidence:** src/Domain/BroadcastService.php:74-113,364-405; src/Backup/BackupService.php:294-304; public/index.php:121,216-217; database/schema.sql:601-628.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: repeated upload/retention corpus не запускался.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** global/per-admin quota, max count, reserve, reference-counted delete/retention и preflight backup size.
- **Regression test:** quota boundaries и concurrent uploads; failed upload не оставляет orphan; deletion removes only unreferenced media.

### INFRA-02 / CSPR-07 — Cron bearer capability раскрывается в URL и staff UI

- **Severity:** Medium. **Класс:** подтверждённая уязвимость secret exposure/access control.
- **CVSS 4.0:** не рассчитан; зависит от system grant, logs и network exposure internal cron.
- **CWE / OWASP:** CWE-598, CWE-200; A02:2021 и A01:2021.
- **Компонент:** CronController::run(), AdminController::settings(), views/admin/settings.php; GET /internal/cron/{secret}; system settings UI.
- **Описание:** secret является частью request-target и полным readonly URL показывается non-owner с system; он может попадать в logs/history/clipboard.
- **Attack scenario:** operator с system или fail-open permissions копирует URL либо secret утекает из web-server logging и затем запускает tenant-wide cron.
- **Impact:** принудительный запуск jobs, reminders, expiry, 3X-UI sync/reset и scheduled backup; resource amplification.
- **Evidence:** public/index.php:145,248-252; src/Http/CronController.php:24-55; src/Http/AdminController.php:1986-2000; views/admin/settings.php:96-99; src/Core/Auth.php:61-77.
- **Dynamic validation:** CONFIRMED для disclosure, audit/18: system/fail-open operator увидел full synthetic URL; cron не запускался во избежание provider side effects.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** CLI cron предпочтительно; иначе owner-only masked rotation, secret в header/POST, network allowlist/mTLS, rate limit и log redaction; немедленная rotation прежнего value.
- **Regression test:** non-owner DOM/HTML не содержит secret; old rotated credential не работает; invalid request не запускает ни одной task.

### INFRA-03 / CSPR-01 — CLI installer сохраняет .env с небезопасными правами

- **Severity:** Medium. **Класс:** подтверждённая уязвимость deployment security.
- **CVSS 4.0:** не рассчитан; зависит от same-host users/processes и project-directory traversal.
- **CWE / OWASP:** CWE-732; A05:2021 Security Misconfiguration.
- **Компонент:** bin/install.php и .env; APP_KEY, DB/provider/cron secrets; CLI installation flow.
- **Описание:** CLI перезаписывает существующий .env, но не создаёт его owner-only и не проверяет owner/mode/symlink; copied .env.example обычно 0644.
- **Attack scenario:** установка при umask 022 оставляет secrets readable другим local users/processes.
- **Impact:** чтение APP_KEY и integration credentials; с DB dump расшифровываются settings и 3X-UI secrets.
- **Evidence:** bin/install.php:9-30,144-152; .env.example:13-40; безопасный web contrast src/Http/InstallerController.php:106-111.
- **Dynamic validation:** CONFIRMED, DV-CLI-01: после генерации APP_KEY/CRON_SECRET mode остался 0644.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** lstat regular/non-symlink, owner check, atomic exclusive 0600 create/replace и chmod verification; fail closed при group/other readability.
- **Regression test:** under umask 022 final .env всегда 0600/approved 0640; symlink/existing 0644 исправляется безопасно либо installation aborts без secret stdout.

### CSPR-02 — Full backup создаёт plaintext intermediates в persistent каталоге

- **Severity:** Medium. **Класс:** подтверждённая уязвимость data protection.
- **CVSS 4.0:** не рассчитан; exploit требует local/backup-agent read или crash residue.
- **CWE / OWASP:** CWE-459, CWE-312; A02:2021 Cryptographic Failures.
- **Компонент:** BackupService::createFull()/createInnerArchive()/export; storage/backups/system; DB, .env и backup_records.
- **Описание:** .sqlite/.inner.zip/.payload/MySQL JSONL создаются рядом с долговременными backups до encryption и удаляются только в PHP finally.
- **Attack scenario:** watcher читает directory во время backup либо SIGKILL/OOM/power loss оставляет plaintext artifacts.
- **Impact:** раскрытие DB, .env, APP_KEY, PII, tickets, provider payloads и decryptable credentials.
- **Evidence:** src/Backup/BackupService.php:49-95,263-317,319-391,464-491.
- **Dynamic validation:** CONFIRMED, DV-BACKUP-02: parent process увидел .sqlite, .inner.zip и .payload в storage/backups/system.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** private per-run 0700 temp dir вне persistent backup root, 0600 exclusive files, streaming encryption where possible и startup crash cleanup.
- **Regression test:** watcher backup root не видит plaintext; fault/crash на каждой фазе не оставляет artifacts после controlled recovery/startup.

### CSPR-03 — Decrypt CLI небезопасно создаёт plaintext output

- **Severity:** Medium. **Класс:** подтверждённая уязвимость local data protection.
- **CVSS 4.0:** не рассчитан; зависит от local multi-user topology и выбранного output path.
- **CWE / OWASP:** CWE-732, CWE-377; A02:2021 Cryptographic Failures.
- **Компонент:** bin/decrypt-backup.php; decrypted inner ZIP с DB/.env/PII.
- **Описание:** output path из argv записывается file_put_contents без O_EXCL/O_NOFOLLOW, regular-file/owner check и chmod 0600.
- **Attack scenario:** permissive umask создаёт 0644 output либо pre-existing symlink направляет запись в другой target.
- **Impact:** plaintext full backup читается другими local users или перезаписывает target.
- **Evidence:** bin/decrypt-backup.php:14-45; src/Backup/BackupService.php:264-306.
- **Dynamic validation:** CONFIRMED, DV-BACKUP-03: output mode 0644, symlink target перезаписан.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** refuse existing/symlink path; exclusive no-follow create 0600, checked writes/flush, cleanup only own partial file и явное warning.
- **Regression test:** output 0600; symlink/existing path rejected without mutation; partial write removed; stdout не содержит plaintext.

### BCAST-01 — Broadcast delivery не имеет atomic claim

- **Severity:** Medium. **Класс:** подтверждённый security-relevant concurrency defect.
- **CVSS 4.0:** не рассчитан; требуется multi-worker scheduling condition.
- **CWE / OWASP:** CWE-362; A04:2021 Insecure Design.
- **Компонент:** BroadcastService::processBatch(), JobWorker; broadcasts, broadcast_deliveries, jobs; admin broadcast UI.
- **Описание:** два workers выбирают одинаковые pending deliveries и оба отправляют до записи sent; UNIQUE(broadcast_id,user_id) защищает rows, но не внешний side effect.
- **Attack scenario:** stale job recovery/multi-host/direct parallel call пересекает processBatch одного broadcast.
- **Impact:** duplicate Telegram messages, неверная статистика и повторяющиеся кампании.
- **Evidence:** src/Domain/BroadcastService.php:117-198,320-361; src/Queue/JobWorker.php:25-98; database/schema.sql:601-645.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: нужен two-worker barrier и fake Telegram.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** batch claim в processing с lease token/TTL; finalize только владельцем; документировать at-least-once crash window и dedupe where provider supports.
- **Regression test:** два workers получают непересекающиеся deliveries; sent row не выбирается; stale lease возвращается только после TTL.

### TICKET-01 — Ticket state меняется по устаревшему snapshot

- **Severity:** Medium. **Класс:** подтверждённый security/integrity concurrency defect.
- **CVSS 4.0:** не рассчитан; требует concurrent user/operator actions.
- **CWE / OWASP:** CWE-362; A04:2021 Insecure Design.
- **Компонент:** TicketService user/operator reply и close; user/admin support POST routes; tickets и ticket_messages.
- **Описание:** status читается отдельно от INSERT/UPDATE; close/reply не объединены transaction/conditional version, notifications выполняются синхронно.
- **Attack scenario:** user reply пересекается с admin close либо два operators закрывают одновременно.
- **Impact:** closed ticket снова становится waiting, duplicate close messages/notifications и неверный audit order.
- **Evidence:** src/Domain/TicketService.php:80-122,125-237; src/Http/WebController.php:615-660; src/Http/AdminController.php:649-715; database/schema.sql:467-500.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: требуется barrier после status read.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** state machine и одна transaction с row version/conditional update; conflict 409; notifications через transactional outbox/event key.
- **Regression test:** close+reply имеет один документированный исход; double close создаёт одну message/notification; stale version не меняет state.

### DOS-01 — Неограниченная история tickets

- **Severity:** Medium. **Класс:** подтверждённая уязвимость resource consumption.
- **CVSS 4.0:** не рассчитан; зависит от auth-user rate и production capacity.
- **CWE / OWASP:** CWE-400; API4:2023 Unrestricted Resource Consumption.
- **Компонент:** TicketService::messages(), WebController/AdminController ticket lists/APIs, Web::json(); ticket_messages; support/admin UI.
- **Описание:** одно message ограничено 3500 chars, но quota/count/retention отсутствуют; queries и JSON возвращают всю историю без LIMIT.
- **Attack scenario:** authenticated user накапливает много tickets/messages, затем открывает history/polling endpoint.
- **Impact:** DB/storage growth, memory/response amplification и удержание PHP-FPM workers.
- **Evidence:** src/Domain/TicketService.php:24-33,80-104,254-265; src/Http/WebController.php:590-675; src/Http/AdminController.php:636-706; src/Core/Web.php:93-98.
- **Dynamic validation:** CONFIRMED, DV-DOS-01: все 2003 rows возвращены одним array.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** per-user/ticket quotas, rate limit, cursor pagination с hard page size, retention/archive и response budget.
- **Regression test:** 2000 rows дают не более page limit; quota+1 — 429/422; memory/response/latency укладываются в budget.

### CRON-01 — Последовательный cron не имеет wall-clock budget

- **Severity:** Medium. **Класс:** подтверждённый security-relevant availability defect.
- **CVSS 4.0:** не рассчитан; зависит от workload и provider latency.
- **CWE / OWASP:** CWE-400; API4:2023 Unrestricted Resource Consumption.
- **Компонент:** bin/cron.php, CronController::run(), JobWorker, reminders, activity, expiry/reset/backup tasks; cron.lock.
- **Описание:** один global lock и последовательный список задач не имеют общего deadline/fair scheduling; ранняя slow/error task задерживает или отменяет поздние.
- **Attack scenario:** backlog и медленный fake Telegram/3X-UI удерживают run дольше расписания; следующий run выходит busy.
- **Impact:** starvation expiry, traffic reset, payment cleanup, backups и jobs.
- **Evidence:** bin/cron.php:22-47; src/Http/CronController.php:24-55; src/Queue/JobWorker.php:25-51; src/Domain/SubscriptionReminderService.php:37-40,117-183; src/Vpn/ConnectionActivityService.php:25-99.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: нужен slow fake across tasks и fake clock.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** per-task queues/locks, global deadline меньше schedule interval, pagination, circuit breakers и independent exception handling/lag metrics.
- **Regression test:** slow provider не лишает поздние tasks fair slot; exception одной task не отменяет другие; run завершается до deadline.

### ADMIN-01 — Конкурентные admin changes теряются и применяются remote не по порядку

- **Severity:** Medium. **Класс:** подтверждённый security/integrity concurrency defect.
- **CVSS 4.0:** не рассчитан; требует two-admin или пересечение с paid flow.
- **CWE / OWASP:** CWE-362; A04:2021 Insecure Design.
- **Компонент:** SubscriptionAdminService days/expiry/limits/rotate/delete; admin subscription routes; subscriptions/vpn_accesses и 3X-UI.
- **Описание:** read-calculate-write не использует version/row lock, а synchronous remote calls могут завершиться в порядке, обратном DB writes.
- **Attack scenario:** два operators или admin+paid renewal одновременно меняют одну subscription, первый remote call отвечает последним.
- **Impact:** lost update, DB/3X-UI divergence, неверные limits/expiry и partial rotate/delete.
- **Evidence:** src/Vpn/SubscriptionAdminService.php:27-71,80-109,112-208,288-325; public/index.php:205-212; database/schema.sql:345-366,399-418.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT: требуется parallel admin workers/stateful fake node.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** optimistic version/ETag, atomic increments, per-subscription ordered outbox с monotonic desired_version; state machine/lease для rotate/delete.
- **Regression test:** два increment суммируются; stale form — 409; reverse-order remote responses оставляют latest desired_version.

### BACKUP-01 — Коллизия имён backups в одну секунду

- **Severity:** Medium. **Класс:** подтверждённый security/integrity concurrency defect.
- **CVSS 4.0:** не рассчитан; зависит от concurrent manual/scheduled operations.
- **CWE / OWASP:** CWE-362; A04:2021 Insecure Design.
- **Компонент:** BackupService::createFull()/createSettings()/runScheduled(); owner backup routes/UI; backup_records и storage/backups/system.
- **Описание:** filename содержит только type и date('Ymd-His'); lock/exclusive-create/random suffix отсутствуют, DB uniqueness path не обеспечивает.
- **Attack scenario:** два owner requests или manual+scheduled backup стартуют в одну секунду.
- **Impact:** overwrite/corrupt archive, две records на один path и отправка/скачивание не того snapshot.
- **Evidence:** src/Backup/BackupService.php:49-61,98-109,171-239; src/Http/AdminController.php:1841-1903; database/schema.sql:848-864.
- **Dynamic validation:** CONFIRMED, DV-BACKUP-01: две records указали на один path.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** UUID/record-id/random suffix, per-run staging и atomic exclusive rename; scheduler claim; hash/size verification до DB/send.
- **Regression test:** N same-second manual/scheduled backups имеют N distinct valid paths/hashes, каждая record соответствует своему file.

## 5. Low

### AUTH-03 — Email/user enumeration через различающиеся ответы

- **Severity:** Low. **Класс:** подтверждённая уязвимость.
- **CVSS 4.0:** не рассчитан; impact в основном повышает эффективность последующих атак.
- **CWE / OWASP:** CWE-204; A07:2021 Identification and Authentication Failures.
- **Компонент:** EmailAuthService registration/password reset, WebController; POST /register и /password/forgot; email_accounts/email_verification_codes; auth forms.
- **Описание:** existing email явно отличается при registration; repeated forgot-password cooldown различает known/unknown account и наличие Telegram channel.
- **Attack scenario:** анонимный клиент с собственной CSRF-session сравнивает response/flash для предполагаемых emails.
- **Impact:** список пользователей для phishing/credential stuffing и сведения о recovery channel.
- **Evidence:** src/Domain/EmailAuthService.php:37-41,143-162,366-380; src/Http/WebController.php:115-129,175-193; views/register.php:5-12; views/forgot-password.php:7-16.
- **Dynamic validation:** CONFIRMED, DV-AUTH-03: known/unknown reset дал различимый результат; timing oracle NOT REPRODUCED.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** одинаковые status/body/redirect/work для known/unknown; cooldown до existence check и без раскрытия; rate limiting.
- **Regression test:** snapshot known/unknown/repeated registration, email reset и Telegram reset полностью совпадает в наблюдаемых полях и ограниченном timing threshold.

### TG-03 — Telegram updates не имеют replay/idempotency protection

- **Severity:** Low. **Класс:** подтверждённая уязвимость workflow integrity.
- **CVSS 4.0:** не рассчитан; impact зависит от повторяемого action.
- **CWE / OWASP:** CWE-294; A04:2021 Insecure Design.
- **Компонент:** WebhookController::telegram(), BotService::handle(); Telegram update_id/callback_query.id; ticket/order side effects.
- **Описание:** durable inbox/unique update_id отсутствует; валидно доставленный update обрабатывается повторно.
- **Attack scenario:** Telegram retry, internal replay или duplicate delivery повторяет forum/private action.
- **Impact:** duplicate messages/actions и amplification; для опасных callbacks downstream idempotency становится единственной защитой.
- **Evidence:** src/Http/WebhookController.php:22-38; src/Telegram/BotService.php:56-83; schema не содержит Telegram inbox/update_id uniqueness.
- **Dynamic validation:** CONFIRMED, DV-TG-01: один synthetic forum update дважды создал две operator messages.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** durable Telegram inbox с UNIQUE(update_id), transactional claim/finalize и TTL/retention; callback_query.id как дополнительный action key.
- **Regression test:** replay/parallel duplicate изменяет ticket/order ровно один раз; failed processing безопасно retry-able.

### TG-05 — Telegram forum actions не имеют application audit actor

- **Severity:** Low. **Класс:** подтверждённая проблема security logging.
- **CVSS 4.0:** не рассчитан; это detective-control failure.
- **CWE / OWASP:** CWE-778; A09:2021 Security Logging and Monitoring Failures.
- **Компонент:** BotService::handleForumMessage(), TicketService operator paths; ticket_messages.admin_id и audit_log.
- **Описание:** from.id не сопоставляется с admin; message сохраняется с admin_id=NULL, /close не создаёт application audit event.
- **Attack scenario:** forum reply/template/close выполняется через Telegram, включая злоупотребление TG-01.
- **Impact:** невозможно надёжно установить сотрудника и восстановить incident timeline по данным приложения.
- **Evidence:** src/Telegram/BotService.php:488-515; src/Domain/TicketService.php:125-177,200-238; database/schema.sql:485-500,586-599.
- **Dynamic validation:** CONFIRMED, DV-TG-01: admin_id=NULL и audit rows=0.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** после TG-01 mapping сохранять admin_id и минимальный Telegram actor snapshot; audit reply/close/template и denied actor без body/token.
- **Regression test:** каждое разрешённое action имеет active admin_id и audit row; payload/media/secrets не логируются.

### FUB-06 — Ошибка cleanup скрывает оставшийся backup/import file

- **Severity:** Low. **Класс:** подтверждённая security/integrity проблема.
- **CVSS 4.0:** не рассчитан; exploit требует local storage failure/read.
- **CWE / OWASP:** CWE-459; A04:2021 Insecure Design.
- **Компонент:** BackupService::cleanupRetention(), LegacyImportService staged cleanup; backup_records/legacy_imports и storage.
- **Описание:** unlink failure подавляется, но path обнуляется/status становится deleted либо import теряет ссылку на оставшийся plaintext artifact.
- **Attack scenario:** permissions/read-only/I/O error не даёт удалить file.
- **Impact:** sensitive orphan остаётся без штатной retention/retry и увеличивает local compromise impact.
- **Evidence:** src/Backup/BackupService.php:222-240; src/Import/LegacyImportService.php:406-407,738-751,919-926.
- **Dynamic validation:** CONFIRMED в audit/18: synthetic leftover остался, removed=0, причина не сохранилась.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** не очищать path до доказанного удаления/absence; cleanup_failed, attempts/error, retry queue и canonical-root orphan inventory.
- **Regression test:** success/already-absent/failure различаются; после восстановления permissions retry удаляет тот же file и только затем очищает path.

### FUB-09 / CSPR-04 — Backup password отображается в TTY

- **Severity:** Low. **Класс:** подтверждённая уязвимость local credential handling.
- **CVSS 4.0:** не рассчитан; требует наблюдение terminal/transcript.
- **CWE / OWASP:** CWE-522; A02:2021 Cryptographic Failures.
- **Компонент:** bin/decrypt-backup.php interactive prompt.
- **Описание:** password читается обычным fgets(STDIN) без отключения terminal echo и guaranteed restore.
- **Attack scenario:** operator вводит password при screen sharing, shoulder surfing или recorded terminal.
- **Impact:** раскрытие reusable backup password и расшифровка доступных archives.
- **Evidence:** bin/decrypt-backup.php:16-23; безопасный contrast bin/install.php:120-130.
- **Dynamic validation:** CONFIRMED, DV-BACKUP-03: synthetic password появился в PTY output.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** общий secure prompt с stty -echo и finally/signal restoration; automation через protected FD, не argv/env по умолчанию.
- **Regression test:** PTY transcript не содержит password; echo восстанавливается после success, wrong password, exception и interrupt.

### INFRA-04 — TRUST_PROXY доверяет forwarding headers любого клиента

- **Severity:** Low. **Класс:** подтверждённая configuration-dependent уязвимость.
- **CVSS 4.0:** не рассчитан; требует TRUST_PROXY=true и direct/untrusted-hop reachability.
- **CWE / OWASP:** CWE-345; A05:2021 Security Misconfiguration.
- **Компонент:** Web::ip() и secure-cookie scheme detection; X-Forwarded-For/Proto; logging/limiter/session cookie behavior.
- **Описание:** boolean TRUST_PROXY включает доверие headers без trusted proxy CIDR chain.
- **Attack scenario:** клиент обращается напрямую или через untrusted hop и задаёт XFF/XFP.
- **Impact:** spoofed audit/limiter IP и потенциально неверное решение о Secure cookie/scheme.
- **Evidence:** src/Core/Web.php:15-24,101-110; config/deployment TRUST_PROXY setting.
- **Dynamic validation:** CONFIRMED, DV-INFRA-01: Web::ip() вернул attacker-controlled 203.0.113.77.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** trusted proxy CIDR allowlist, корректный chain parser, ignore forwarded headers от иных REMOTE_ADDR; запрет direct app reachability.
- **Regression test:** XFF/XFP от untrusted source игнорируется; trusted chain выбирает документированный client hop.

### CSPR-06 — OTP сохраняется plaintext в session _old_input

- **Severity:** Low. **Класс:** подтверждённая уязвимость data minimization.
- **CVSS 4.0:** не рассчитан; exploit требует доступ к server-side session storage до следующего render.
- **CWE / OWASP:** CWE-312; A02:2021 Cryptographic Failures.
- **Компонент:** Web::flash()/old-input filter, View::render(), auth controllers; PHP session; OTP forms.
- **Описание:** generic POST flash filter исключает password/token/secret, но не code/otp/nested verification_code.
- **Attack scenario:** OTP verify завершается ошибкой; session backend dump читается между redirect и render.
- **Impact:** действующий 6-digit code хранится plaintext, ослабляя HMAC-only DB design.
- **Evidence:** src/Core/Web.php:47-74,117-132; src/Core/View.php:11-24; src/Http/WebController.php:144-163.
- **Dynamic validation:** CONFIRMED, DV-AUTH-06: code и nested verification_code остались в _old_input.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** per-form allowlist либо recursive denylist code/otp/pin/passcode/verification; sensitive handlers flash только safe fields.
- **Regression test:** top-level/nested OTP/token/password/secret keys отсутствуют; safe email/channel fields сохраняются.

### PRIV-01 — Raw HWID хранится и показывается без необходимости

- **Severity:** Low. **Класс:** подтверждённая privacy/data protection уязвимость.
- **CVSS 4.0:** не рассчитан; зависит от природы фактического device identifier и admin/DB access.
- **CWE / OWASP:** CWE-312; A02:2021 Cryptographic Failures.
- **Компонент:** SubscriptionService::registerDevice(), device_registrations.label, views/admin/user.php, full backup.
- **Описание:** для enforcement уже используется fingerprint_hash, но raw header:candidate сохраняется в label и показывается admin.
- **Attack scenario:** DB/full-backup reader или admin user view получает persistent hardware/client identifier.
- **Impact:** корреляция устройства и раскрытие произвольного client header; лишние персональные данные.
- **Evidence:** src/Vpn/SubscriptionService.php:453-504; database/schema.sql:420-432; views/admin/user.php:125-140; config/app.php:51-53.
- **Dynamic validation:** CONFIRMED: synthetic HWID сохранён raw в label.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** keyed HMAC fingerprint с отдельным privacy key и masked local label; migration pseudonymize/delete raw identifiers; least-privilege display.
- **Regression test:** raw marker отсутствует в DB/log/HTML/new backups, uniqueness и device limit работают по fingerprint.

### DOS-03 — Публичный Crypto Pay webhook линейно наращивает неротируемый log

- **Severity:** Low. **Класс:** подтверждённый security-relevant availability defect.
- **CVSS 4.0:** не рассчитан; реальный impact зависит от edge rate limit и host logrotate.
- **CWE / OWASP:** CWE-400; API4:2023 Unrestricted Resource Consumption.
- **Компонент:** WebhookController::cryptoPay(), Logger::write(), storage/logs/app.log; POST /webhooks/cryptopay.
- **Описание:** каждая invalid signature/error дописывается в общий local log; application rotation/size cap/sampling отсутствуют.
- **Attack scenario:** внешний клиент многократно отправляет invalid Crypto Pay payload.
- **Impact:** постепенное заполнение диска, после чего страдают SQLite WAL, backups, updates и всё приложение.
- **Evidence:** src/Http/WebhookController.php:41-50; src/Core/Logger.php:24-34; bootstrap.php:33-55; public/index.php:143.
- **Dynamic validation:** NEEDS EXTERNAL ENVIRONMENT для long-running rotation behavior; короткий run подтвердил append path.
- **Безопасная проверка:** только на disposable local copy/test DB с synthetic records и loopback/fake dependencies; не использовать production, реальные credentials или чужие внешние сервисы.
- **Fix:** edge rate/body limit, aggregation/sampling invalid-signature events, syslog/journald/logrotate и disk alert; не логировать raw body/secrets.
- **Regression test:** burst получает 429; одинаковые errors не дают line-per-request; retention удерживает общий объём ниже budget.

## 6. Hardening

### Подтверждённые дефекты качества и целостности, не названные новыми уязвимостями

Эти пункты не получают vulnerability Severity/CVSS/CWE/OWASP. Там, где security impact уже покрыт карточкой выше, повторный finding не создаётся.

| ID | Класс и evidence | Dynamic validation | Исправление и regression test |
|---|---|---|---|
| DB-INT-01 / CQSC-04 | Schema drift: sequential upgrade и fresh schema расходятся; user_vpn_settings остаётся только после migration. database/migrations/0.3.4_ticket_chat.sql:8-13; 0.3.5_node_flow.sql:1-6; database/schema*.sql:181-186. | CONFIRMED, DV-DB-01. | Cumulative cleanup/repair migration после проверки данных; CI сравнивает normalized fresh и sequential-upgrade schemas. |
| DB-INT-03 | Ошибка ReferralService::creditPaidOrder() после paid подавляется без durable retry: src/Payment/PaymentService.php:388-410; uniqueness находится в database/schema.sql:290-343. | NEEDS EXTERNAL ENVIRONMENT с injected transient error. | Transactional outbox/reconciliation; первая попытка падает, retry создаёт ровно одну commission/ledger row. |
| DB-INT-04 | Разные defaults/decimal scale и отсутствие CHECK: database/schema.sql:99-159 против database/schema.sqlite.sql:99-159 и migration 0.3.14; PlanPeriodService.php:154-163. | PARTIALLY CONFIRMED; full money corpus не показал exploit. | Integer minor units/строгий decimal contract, CHECK/triggers, cross-driver schema/data tests. |
| CQSC-01 | fileinfo используется BroadcastService::storeMedia() в src/Domain/BroadcastService.php:364-405, но отсутствует в composer.json:6-14 и installer preflight src/Http/InstallerController.php:182-191, bin/install.php:34-41. | NEEDS EXTERNAL ENVIRONMENT без PHP build с отключённым fileinfo. | Единый RuntimeRequirements + ext-fileinfo; install должен отказать до DB/.env mutation. |
| CQSC-03 | Logger подавляет результат @file_put_contents: src/Core/Logger.php:24-34; это fallback global error handler bootstrap.php:33-62. | CONFIRMED, DV-LOG-01. | Проверяемый sink + stderr/error_log fallback и health probe; injected failure логируется один раз без HTTP disclosure. |
| CQSC-05 | composer.json разрешает PHP >=8.2, но curl_close и test setAccessible deprecated в PHP 8.5: src/Core/HttpClient.php:73-79; tests/run.php:522-524. | NEEDS EXTERNAL ENVIRONMENT: PHP 8.5 отсутствовал. | Удалить deprecated calls; CI PHP 8.2 и upper supported version с E_ALL. |
| CQSC-06 | Payment orchestration расходится по Crypto Pay URL fields: PaymentService.php:80 и SubscriptionRenewalService.php:97 принимают mini_app_invoice_url, DeviceUpgradeService.php:76 и CatalogService.php:105 — нет. | CONFIRMED, DV-PAY-05. | Общий PaymentInitiator/contract; каждый order type принимает один documented provider response corpus. |
| CQSC-07 | Runtime User-Agent содержит magic version 0.3.18 при VERSION=0.3.42: src/Payment/SberUsdtPricingService.php:55; literals есть и в SubscriptionService. | CONFIRMED, DV-CQSC-01. | Один VersionProvider; test сравнивает все outgoing User-Agent с VERSION. |
| CQSC-08 | bin/make-update.php не проверяет результат addFile/addFromString/close. | NEEDS EXTERNAL ENVIRONMENT с failing ZipArchive/filesystem. | Fail closed на каждом return, reopen/hash/manifest self-check; injected failure не выпускает artifact. |

### Консолидированные hardening-рекомендации

1. **Admin identity:** MFA/WebAuthn для owner/admin, recent re-auth для backups/updates/staff/secrets/money, idle и absolute session deadlines, revoke-all UI.
2. **Authorization model:** deny-by-default не только по section, но и по read/write/destructive operation; отдельно ограничить endpoints/credentials, referral balance, withdrawals, backups и updates.
3. **Explicit browser policy:** Cache-Control: no-store и Referrer-Policy: no-referrer на auth/admin/cabinet/subscription/magic-link и sensitive error branches; CSP с тестами. SUB-04/INFRA-05 динамически MITIGATED session cache limiter, но explicit invariant отсутствует и production proxy/error behavior не доказан.
4. **Capability hygiene:** разделить read subscription token, management credential и account session; редактировать /s/{token}, /auth/tg/{token} и cron URLs в reverse-proxy/APM logs; rotation/revocation runbook.
5. **Outbound security:** централизованные URL/TLS/response policies для 3X-UI, subscription fetch, SMTP и providers; egress firewall, private CA вместо verify_tls=false, size/time budgets.
6. **Transactional side effects:** economic action ledger, outbox, leases, monotonic desired versions и reconciliation для payment, provisioning, revoke, Telegram, broadcast и referrals.
7. **Secrets/crypto:** валидировать APP_KEY format/length, ввести key version/keyring/rotation, domain-separated subkeys и AAD; не использовать один root context для всех encryption/HMAC purposes.
8. **Data lifecycle:** retention/redaction для provider/webhook payloads, tickets, IP/HWID, tombstones, logs, imports, updates, news media и backups; документировать privacy/legal basis отдельно.
9. **Release provenance:** подписанный manifest, offline release key, SBOM, dependency/vendor asset inventory, CA expiry alert, release-to-commit provenance и recovery drill.
10. **Operations:** logrotate/remote immutable security logs, storage/disk/queue/cron lag alerts, controlled backup restore и update rollback drills, aaPanel/PHP-FPM/Nginx baseline.

## 7. Не подтвержденные гипотезы

Статус CONFIRMED в этой таблице означает воспроизведённую техническую предпосылку исходного потенциального риска, но не автоматически новую уязвимость. Пункты, уже объединённые с подтверждёнными findings выше, здесь не повторяются.

| Источник / IDs | Гипотеза и текущий статус | Что нужно для безопасного подтверждения |
|---|---|---|
| AUTH RISK-01 | Login timing oracle: NOT REPRODUCED; две пробы дали лишь 76.1 ms delta. | Статистический loopback benchmark с dummy hash и большим corpus, без production accounts. |
| AUTH RISK-02/03/04 | Long password, несколько одновременно действующих magic links и conditional Secure cookie: предпосылки CONFIRMED, exploit impact остаётся configuration/policy dependent. | Единая password policy/rehash test, token revoke policy и local trusted-proxy HTTPS matrix. |
| WEB RISK-01/02 | CR/LF в upstream headers и provider-controlled payment redirect: NEEDS EXTERNAL ENVIRONMENT; реальная transport/provider normalization не моделировалась. | Только local fake SMTP/proxy/provider с contract-shaped responses и allowlist assertions. |
| SUB-04 / INFRA-05 | Отсутствие explicit no-store: MITIGATED в PHP 8.2 session routes; PHP добавил no-store. Sensitive error branch без явного policy остаётся hardening gap. | Local reverse-proxy/browser matrix для success/error/auth/subscription routes и production-equivalent session config. |
| DB RISK-DB-01…05 | Повтор traffic reset, multi-host reset, remote provisioning idempotency, one-pending withdrawal и float money. Почти все NEEDS EXTERNAL ENVIRONMENT; float invariant violation NOT REPRODUCED. | Stateful fake 3X-UI + crash hooks, local multi-host/MySQL isolation tests и exact-decimal corpus. |
| PAY RISK-PAY-01…05,07 | Unknown create-payment result, cron cancellation, retry free/referral/promo provisioning, referral commission retry, immutable product snapshot и rate-source integrity: NEEDS EXTERNAL ENVIRONMENT. | Fake gateways с timeout-after-commit, time travel, injected failures и reconciliation worker. RISK-PAY-06 уже покрыт DB-BL-03. |
| PR-3XUI-01…05 | Inbound catalog validation, partial provisioning compensation, Flow rollback, per-node reset idempotency и trust к telemetry: NEEDS EXTERNAL ENVIRONMENT. | Stateful multi-node fake, hostile contract-shaped responses и deterministic partial failures. |
| SUB PR-01…04 | Token leak в access log/Referer, provider enforcement limitIp/limitHwid, expiry consistency и длина device ID. PR-04 premise CONFIRMED: 8192-byte HWID принят; прочие NEEDS EXTERNAL ENVIRONMENT. | Production-equivalent local proxy/browser logs, fake 3X-UI/network and application length limits. |
| TG RISK-01…07 | CAPTCHA race, URL magic-link leakage, weak legacy webhook secret, /forumid overwrite, stale bot_state, lost update on Telegram API failure и membership cache. RISK-02 premise CONFIRMED; RISK-03 NOT REPRODUCED; остальные NEEDS EXTERNAL ENVIRONMENT. | Synchronized callbacks, fake clock/API failures, explicit secret policy и local group/actor fixtures. |
| INFRA PR-01,03…06 | Wrong docroot, invalid host isolation, bearer log policy, shared Unix user и stale maintenance lock: topology dependent. .env/decrypt-output modes подтвердили часть PR-05, но aaPanel shared-user model не проверен. | Production-equivalent local Nginx/aaPanel/PHP-FPM filesystem and crash-injection setup; без production mutation. |
| CSPR PR-01…10 | Weak APP_KEY acceptance и отсутствие central redaction имеют CONFIRMED premises; key rotation, domain separation, AAD, least-decrypt, KDF policy, subId entropy и payload retention требуют дополнительных условий. | Unit contract for key format/derivation/AAD, synthetic secret log corpus, fake rotation/keyring and bounded retained payload tests. |
| REL RISK-01…09 | Multi-host cron, stale side-effect replay, payment crash window, timeout reconciliation, traffic reset claim, backup/update amplification, body limits и unbounded operational data. Несколько resource premises CONFIRMED; exploit outcomes в основном NEEDS EXTERNAL ENVIRONMENT. | Local multi-host/multi-worker, kill-at-marker hooks, fake providers, small configured resource budgets and observability assertions. |

### Отсутствие информации

Локальные отчёты не подтверждают:

- production aaPanel/Nginx/PHP-FPM/TLS/document-root/ownership/open_basedir/WAF/rate-limit configuration;
- фактический PHP session handler, GC, strict mode, filesystem permissions и concurrent-session policy;
- production MySQL/MariaDB version, isolation, sql_mode, grants и фактическую migration history/schema dump;
- реальную 3X-UI version/contract, network placement, TLS certificates и enforcement limitIp/limitHwid;
- текущие webhook registration/secrets, Telegram forum membership/roles и backup Telegram chat ownership;
- reverse-proxy/APM/application/provider log redaction, retention, immutability и alerting;
- успешный controlled restore full backup и recovery update после частичной MySQL DDL migration;
- Composer/platform CVE audit, PHP 8.5 runner, browser/Node tests и production-equivalent capacity.

## 8. Security strengths

1. Пароли хэшируются password_hash(PASSWORD_DEFAULT) и проверяются password_verify; plaintext password storage не найден: src/Domain/EmailAuthService.php и src/Http/AdminController.php auth paths.
2. Успешный user/admin login регенерирует session ID; cookies HttpOnly, SameSite=Lax, host-only, а Secure включается по HTTPS determination: src/Core/Auth.php:33-38,80-85; src/Core/Web.php:15-24.
3. Mutating web forms в проверенном POST-контуре используют CSRF; owner-only gates присутствуют для updates/backups/imports. Webhooks отделены и используют собственную provider authentication.
4. OTP имеет HMAC, TTL 15 минут, 5 attempts, row locking и delete-on-success; Telegram login/link tokens создаются CSPRNG, в БД хранятся SHA-256, имеют TTL/used_at: src/Domain/EmailAuthService.php; src/Domain/UserService.php:85-182.
5. Telegram webhook fail-closed требует непустой X-Telegram-Bot-Api-Secret-Token и hash_equals; callback identity берётся из from.id, а user ticket/subscription/device mutations повторно ограничены owner predicates.
6. Crypto Pay использует raw-body HMAC; YooKassa re-fetch проверяет metadata, amount, currency и terminal status; UNIQUE(provider,event_key) и транзакционные order transitions снижают обычный replay: src/Payment/PaymentService.php:232-300,316-439; database/schema.sql:576-584.
7. В scoped business paths используются PDO placeholders; подтверждённой SQL injection не найдено. Один main order → одна local subscription защищён source_order_id UNIQUE; promo per user и referral commission/ledger имеют DB uniqueness.
8. HTML/Telegram text в проверенных sinks экранируется; ticket browser JS использует textContent. SVG не входит в upload allowlist, media MIME определяется server-side, first-party JS не содержит eval/new Function/document.write.
9. 3X-UI credentials и secret settings at rest используют AES-256-GCM с random IV/tag; random_bytes/random_int/hash_equals применяются для capabilities и secret comparisons. TLS verification и redirect-off являются defaults общего HttpClient.
10. Update path validation блокирует absolute paths, traversal, .env, .git, storage, uploads и vendor; owner+CSRF, per-file hashes, temp-file rename и file rollback присутствуют, хотя authenticity/atomicity требуют исправлений.
11. Backup outer payload использует PBKDF2-HMAC-SHA256 и AES-256-GCM; password не кладётся в archive. Download/send/full/import routes owner-only.
12. SQLite включает WAL, foreign_keys и busy_timeout; Database::transaction использует BEGIN IMMEDIATE; обычный JobWorker claim транзакционный, cron имеет single-host flock, важные tables имеют dedupe/unique keys.
13. Dynamic baseline прошёл lint 114 PHP files и OK: 193 tests на disposable PHP 8.2.31/SQLite без внешних запросов.

## 9. План исправлений

### Первые 24 часа

1. Закрыть fresh web-installer внешним bootstrap token/network rule либо выполнять установку только CLI; проверить, что APP_INSTALLED=true и /install недоступен.
2. Исправить path canonicalization и AUTHZ-002 deny-by-default; временно ограничить operator accounts до явных минимальных grants и проверить нулевые permission rows.
3. Ограничить изменение 3X-UI endpoint/credentials владельцем; запретить HTTP/verify_tls=false; на network layer разрешить egress только к утверждённым endpoints.
4. До внедрения подписи заморозить загрузку неизвестных update ZIP, разрешая только вручную проверенный release channel; сохранить документированный storage-safe manual recovery path.
5. Убрать cron secret из staff UI/loggable URL, перевести scheduler на CLI и ротировать ранее показывавшийся secret.
6. Сделать support forum временно staff-only; отключить /close и /tpl из forum до actor authorization/composite chat-topic fix, если ACL группы нельзя гарантировать.
7. Найти paid/processing orders без entitlement, duplicate catalog tickets, expired subscriptions с active/error remote accesses и stale webhook claims; проводить только read-only reconciliation inventory до утверждения repair procedure.
8. Включить внешние rate/body limits для login, Telegram/payment webhooks, tickets и invalid logs как временную компенсирующую меру; не считать её заменой application fixes.

### Первая неделя

1. Исправить AUTH-01 identity model и миграцию receipt/verified emails; одновременно закрыть login/OTP limiter, enumeration, recent re-auth, session epoch/revoke и POST confirmation magic links.
2. Реализовать economic delta ledger/outbox для device/traffic/renew/promo, stale webhook leases и idempotent catalog fulfilment; добавить parallel SQLite/MySQL tests.
3. Ввести provisioning/revocation leases и durable per-access jobs; статус expired не должен означать неподтверждённый remote revoke.
4. Внедрить OutboundUrlPolicy, response byte caps, TLS authority binding и очистку credentials при смене endpoint.
5. Добавить Telegram actor mapping, composite forum key, update_id inbox, per-action limits и application audit.
6. Сделать updater эксклюзивным и честно атомарным/recoverable; добавить signature verification, ZIP resource limits и symlink-safe self-validating builder.
7. Исправить .env/decrypt-output modes, backup plaintext temp location, unique backup filenames и исключение promo bearer из settings export.
8. Добавить ticket pagination/quota, news/import quotas и bounded cleanup с retry/alerting.

### Первый месяц

1. Перевести внешние side effects на унифицированные outbox/lease/state-machine primitives; ввести reconciliation dashboards для payments, provisioning, revoke, Telegram, broadcast, backups и updates.
2. Провести production-equivalent локальный MySQL/MariaDB, multi-worker, Nginx/aaPanel/PHP-FPM и fault-injection validation; внешние реальные providers не нужны.
3. Нормализовать fresh/upgrade schema, decimal/CHECK constraints и CI matrix SQLite/MySQL + PHP 8.2/upper supported version + browser tests.
4. Ввести MFA/step-up, operation-level RBAC, session management UI и periodic access review.
5. Завершить keyring/rotation/domain separation/AAD, secret redaction, capability log policy и data retention/privacy program.
6. Внедрить signed release pipeline, offline key rotation, SBOM/provenance, dependency/CA inventory и reproducible release verification.
7. Настроить remote/immutable security logging, logrotate, disk/queue/cron/provider alerts и incident response runbooks.
8. Провести controlled restore и update recovery drills; зафиксировать RTO/RPO, manual recovery steps и критерии успешности.

## Заключение

Текущая версия имеет сильные базовые криптографические, CSRF, ownership и provider-verification controls, но остаётся уязвимой на стыках control planes: identity linking, path normalization/RBAC, внешние 3X-UI endpoints, конкурентные economic actions и privileged release/recovery operations. Порядок remediation должен начинаться с закрытия путей административного обхода и takeover, затем переходить к durable state machines для платежей/VPN и только после этого к эксплуатационному hardening. Ни один вывод этого отчёта не является доказательством текущего состояния production до отдельной разрешённой проверки deployment.
