# Security review механизмов аутентификации VPN Cabinet

Дата: 2026-08-25  
Версия исходников: `0.3.42` (`VERSION`)  
Метод: статический review кода, маршрутов, схем MySQL/SQLite, auth-related views и имеющихся тестов. Предыдущие файлы из `audit/` не читались. Внешние серверы не проверялись. Production-код не изменялся.

## Итог

Подтверждено 7 проблем: 1 High, 5 Medium, 1 Low.

| ID | Severity | Кратко |
|---|---|---|
| AUTH-01 | High | Pre-hijacking аккаунта через слияние регистрации с Telegram-профилем по неподтверждённому email |
| AUTH-02 | Medium | Нет application-level rate limiting для входа пользователя и администратора |
| AUTH-03 | Low | Email/user enumeration через регистрацию и повторный запрос восстановления |
| AUTH-04 | Medium | Выдачу OTP можно использовать для почтового abuse; cooldown обходится параллельными запросами |
| AUTH-05 | Medium | Смена email без повторной аутентификации превращает украденную сессию в постоянный takeover |
| AUTH-06 | Medium | Нет явного idle/absolute timeout и отзыва сессий после смены/сброса пароля |
| AUTH-07 | Medium | Telegram one-time login выполняет вход по GET и допускает login CSRF/session swapping |

Самая опасная цепочка — AUTH-01. Поле `users.email` одновременно используется как неподтверждённый email для чека из Telegram и как ключ автоматического слияния при веб-регистрации. Злоумышленник может заранее записать email будущей жертвы в свой Telegram-профиль; когда жертва подтвердит этот email и создаст пароль, пароль будет прикреплён к строке пользователя злоумышленника, у которого сохранится Telegram-доступ.

Сильные стороны реализации: пароли не хранятся в открытом виде; используются `password_hash`/`password_verify`; идентификатор сессии регенерируется при успешном входе; cookies имеют `HttpOnly`, `SameSite=Lax` и условный `Secure`; POST-операции login/logout/reset/change защищены CSRF; OTP имеет TTL 15 минут и лимит 5 неверных попыток; Telegram login/link tokens случайны, в БД лежат только SHA-256-хеши; успешное потребление токенов и OTP защищено транзакцией и блокировкой строки.

## Область и карта механизмов

### Маршруты

- Пользователь: `POST /login/email`, `POST /register`, `POST /register/verify`, `POST /password/forgot`, `POST /password/reset`, `GET /auth/tg/{token}`, `POST /logout`, `POST /cabinet/profile/email/request`, `POST /cabinet/profile/email/verify`, `POST /cabinet/profile/password` — `public/index.php:109-125`.
- Администратор: `GET/POST /admin/login`, `POST /admin/logout`, `GET/POST /admin/profile`, `GET/POST /admin/staff` — `public/index.php:154-156,253-256`.
- Telegram recovery/login: callback `web` вызывает `BotService::sendWebLink()`, callback `password_reset` — `BotService::sendPasswordReset()`; webhook — `POST /webhooks/telegram`.

### Таблицы БД

- `admins`: логин, `password_hash`, роль, активность, `last_login_at` — `database/schema.sql:3-13`.
- `users`: Telegram identity, профильный email, `email_verified_at`, блокировка — `database/schema.sql:63-81`.
- `email_accounts`: один подтверждённый email/password account на пользователя — `database/schema.sql:699-707`.
- `email_verification_codes`: общий storage для `register`, `password_reset`, `email_change`, включая hash, payload, attempts, expiry — `database/schema.sql:709-718`.
- `login_tokens`: одноразовый вход из Telegram — `database/schema.sql:540-549`.
- `telegram_link_tokens`: привязка Telegram к email-профилю — `database/schema.sql:551-559`.
- SQLite-схема повторяет эти ограничения: `database/schema.sqlite.sql:540-559,699-718`.

## Подтверждённые проблемы

### AUTH-01 — Pre-hijacking через неподтверждённый email Telegram-профиля

- **Severity:** High
- **CWE:** CWE-287 — Improper Authentication
- **OWASP:** A07:2021 — Identification and Authentication Failures
- **Затронутые файлы:**
  - `src/Telegram/BotService.php:226-244,340-343,1272-1280`
  - `src/Domain/UserService.php:72-82,161-182`
  - `src/Domain/EmailAuthService.php:24-52,65-127`
  - `database/schema.sql:63-81,699-718`
- **Маршруты/UI:** Telegram flow оплаты через ЮKassa; `POST /register`; `POST /register/verify`; `GET /auth/tg/{token}`; формы `views/register.php:5-12` и `views/verify-email.php:4-10`.
- **Условия эксплуатации:** жертва ещё не имеет строки в `email_accounts`; злоумышленник знает её email и управляет своим Telegram-аккаунтом у бота; позднее жертва проходит обычную веб-регистрацию с этим email.
- **Последствия:** аккаунт жертвы создаётся внутри Telegram-профиля злоумышленника. Злоумышленник сохраняет возможность получать one-time login links и входит в кабинет с доступом к профилю, покупкам, подпискам и поддержке жертвы.
- **Доказательство из кода:**
  1. При запросе email для чека бот принимает любой синтаксически корректный адрес и вызывает `UserService::setEmail()` (`BotService.php:226-233`).
  2. `setEmail()` пишет адрес в `users.email`; если адрес новый, `email_verified_at` становится `NULL`. Подтверждение владения email не выполняется (`UserService.php:72-82`).
  3. `beginRegistration()` проверяет занятость только по `email_accounts`, поэтому неподтверждённая строка `users.email` не мешает регистрации (`EmailAuthService.php:37-52`).
  4. После правильного кода `verifyRegistration()` ищет `SELECT id FROM users WHERE email=? ORDER BY id LIMIT 1` без условия `email_verified_at IS NOT NULL` и без доказательства владения Telegram (`EmailAuthService.php:90-92`).
  5. Новый `email_accounts` с паролем жертвы прикрепляется к найденному `user_id`, а Telegram identity этой строки не меняется (`EmailAuthService.php:111-115`).
  6. Владелец Telegram identity может получать новые ссылки входа через `BotService::sendWebLink()` и `UserService::createLoginLink()` (`BotService.php:1272-1280`; `UserService.php:161-167`).
- **Безопасный способ проверки:** только на изолированной локальной SQLite БД: создать Telegram user A; через `UserService::setEmail(A, victim@example.test)` установить неподтверждённый адрес; напрямую подготовить тестовую строку `email_verification_codes` для `register`; вызвать `EmailAuthService::verifyRegistration()`. Текущий код вернёт ID пользователя A, а `email_accounts.user_id` будет равен A. Не отправлять письма на реальные адреса.
- **Исправление:**
  - не использовать `users.email` как доказательство тождества при регистрации;
  - разделить как минимум `receipt_email` и verified login email;
  - при регистрации создавать отдельного пользователя, если нет уже аутентифицированной операции явного объединения;
  - объединять Telegram и email только через одноразовый link flow, начатый из уже аутентифицированного кабинета, либо через отдельное подтверждение обеих сторон;
  - удалить автоматический `SELECT users WHERE email=?` из `verifyRegistration()` или ограничить его безопасной, документированной моделью identity linking.
- **Regression test:** создать Telegram user с `email=victim@example.test`, `email_verified_at=NULL`, затем завершить email-регистрацию. Тест должен подтвердить, что новый `email_accounts` не связан с Telegram user злоумышленника и что его Telegram login link не открывает кабинет зарегистрировавшегося пользователя.

### AUTH-02 — Отсутствует rate limiting входа пользователя и администратора

- **Severity:** Medium
- **CWE:** CWE-307 — Improper Restriction of Excessive Authentication Attempts
- **OWASP:** A07:2021 — Identification and Authentication Failures
- **Затронутые файлы:**
  - `src/Domain/EmailAuthService.php:130-141`
  - `src/Http/WebController.php:95-105`
  - `src/Http/AdminController.php:93-109`
  - `public/index.php:109-110,154-155`
  - `deploy/nginx-vpn-cabinet.conf:4-15`
  - `database/schema.sql` — таблицы/поля login attempts отсутствуют
- **Условия эксплуатации:** сетевой доступ к cabinet/admin host. CSRF не мешает атакующему получить собственную сессию и токен формы. Атака может выполняться параллельно или распределённо.
- **Последствия:** online brute force и credential stuffing против пользователей; для `/admin/login` успешный подбор/повторно используемый пароль даёт административный доступ.
- **Доказательство из кода:** оба login handler выполняют запрос пользователя, `password_verify()` и при ошибке только `usleep(500000)` (`EmailAuthService.php:133-139`; `AdminController.php:98-104`). Нет счётчика по IP/identifier, rolling window, backoff, `429`, challenge или lockout. Проектный nginx-фрагмент также не задаёт `limit_req` (`deploy/nginx-vpn-cabinet.conf:4-15`). Задержка 500 мс относится к одному PHP worker и обходится параллельными/распределёнными запросами.
- **Безопасный способ проверки:** локально получить CSRF из `/login` и `/admin/login`, затем отправить серию неверных POST из одного тестового IP. Текущий ожидаемый результат — каждый запрос проходит полный auth path и завершается обычным redirect/error, без `429` и без записи блокировки. Не использовать production и чужие учётные записи.
- **Исправление:** общий atomic limiter для пар `(normalized_identifier, IP)` плюс отдельный IP/global bucket; экспоненциальная задержка; короткий rolling window; `Retry-After`; безопасное логирование и alerting для admin; защита от distributed stuffing. Не применять длительную жёсткую блокировку только по username/email, чтобы не создать account-lockout DoS. Для администраторов добавить MFA/WebAuthn или TOTP.
- **Regression test:** после заданного числа неверных попыток в окне следующий запрос получает одинаковый generic ответ и `429/Retry-After`; параллельные запросы не превышают лимит; другой IP и успешный вход обрабатываются по документированной политике; admin-событие попадает в security log.

### AUTH-03 — Email/user enumeration через различающиеся ответы

- **Severity:** Low
- **CWE:** CWE-204 — Observable Response Discrepancy
- **OWASP:** A07:2021 — Identification and Authentication Failures
- **Затронутые файлы:**
  - `src/Domain/EmailAuthService.php:37-41,143-162,366-380`
  - `src/Http/WebController.php:115-129,175-193`
  - `views/register.php:5-12`
  - `views/forgot-password.php:7-16`
- **Маршруты:** `POST /register`, `POST /password/forgot`.
- **Условия эксплуатации:** неаутентифицированный пользователь с собственной cookie-сессией/CSRF; известный или предполагаемый email.
- **Последствия:** построение списка зарегистрированных email и определение наличия привязанного Telegram-канала, что улучшает фишинг и credential stuffing.
- **Доказательство из кода:**
  - регистрация явно возвращает исключение «Аккаунт с таким email уже создан» для строки в `email_accounts` (`EmailAuthService.php:37-41`), а новый email переводит пользователя на форму кода (`WebController.php:184-192`);
  - forgot-password маскирует первый результат generic-сообщением (`WebController.php:121-125`), но для существующего аккаунта второй запрос в течение минуты выдаёт исключение «Код уже отправлен…» (`EmailAuthService.php:369-373`); для несуществующего аккаунта метод каждый раз возвращает `false` после задержки, а controller всё равно показывает generic success (`EmailAuthService.php:152-162`). Это даёт детерминированный двухзапросный oracle;
  - вариант `channel=telegram` тем же способом позволяет отличить аккаунт с положительным `telegram_id` от отсутствующего/непривязанного (`EmailAuthService.php:153-161`).
- **Безопасный способ проверки:** в локальной БД создать known email и оставить unknown email; сравнить status, redirect и flash после регистрации, а затем после двух быстрых forgot-password запросов для каждого адреса. Использовать локальный mail/Telegram stub.
- **Исправление:** одинаковый внешний status/body/redirect для существующего и отсутствующего аккаунта; cooldown должен применяться до проверки существования и не раскрываться пользователю; регистрация существующего email должна давать нейтральный результат и при необходимости отправлять out-of-band уведомление владельцу. Сочетать с AUTH-02/04 limiter.
- **Regression test:** snapshot/HTTP test проверяет полное совпадение публичного ответа для known/unknown email при регистрации, email reset и Telegram reset, включая повторный запрос в cooldown-окне; допустимая разница времени задаётся небольшим тестовым порогом.

### AUTH-04 — OTP issuance допускает mail abuse и неатомарный обход cooldown

- **Severity:** Medium
- **CWE:** CWE-799 — Improper Control of Interaction Frequency
- **OWASP:** A04:2021 — Insecure Design
- **Затронутые файлы:**
  - `src/Domain/EmailAuthService.php:24-62,231-279,366-400`
  - `src/Http/WebController.php:115-129,175-193,360-394`
  - `database/schema.sql:709-718`
- **Маршруты:** `POST /register`, `POST /password/forgot`, `POST /cabinet/profile/email/request`.
- **Условия эксплуатации:** для регистрации достаточно неаутентифицированной сессии/CSRF и email; для reset — известный email; для profile email — захваченная/собственная сессия. Параллельные запросы должны попасть до записи нового `created_at`.
- **Последствия:** рассылка большого числа писем на адрес жертвы, расход SMTP/API quota, репутационный ущерб домену, инвалидирование предыдущего OTP последним конкурентным запросом и отказ в завершении регистрации/reset.
- **Доказательство из кода:**
  - `beginRegistration()` не имеет cooldown вообще: каждый вызов генерирует новый код, делает UPSERT с `attempts=0` и отправляет письмо (`EmailAuthService.php:42-58`);
  - reset/email-change проверяют минутный cooldown отдельным `SELECT created_at`, после чего вне транзакции генерируют код и выполняют UPSERT (`EmailAuthService.php:256-268,369-381`). Несколько параллельных запросов могут одновременно пройти проверку старого состояния и каждый отправить письмо;
  - нет IP/global quota, таблицы issuance events или atomic conditional update; CSRF-токен сессии переиспользуем и не является anti-automation механизмом.
- **Безопасный способ проверки:** локальный SMTP sink и изолированная БД; два последовательных register POST должны породить два письма, а несколько синхронизированных reset POST — более одного письма до фиксации cooldown. Никаких реальных адресов/SMTP-провайдеров.
- **Исправление:** atomic issuance transaction/row lock; хранить `last_sent_at`, window counters и IP/identifier buckets; применять лимит до дорогостоящих операций и независимо от существования аккаунта; не сбрасывать attempts неограниченно; сериализовать выдачу кода для `(email,purpose)`; добавить общий abuse limit и локальную очередь отправки.
- **Regression test:** при N параллельных запросах в одном cooldown-окне создаётся/отправляется ровно один новый OTP; повторная регистрация до TTL не отправляет письмо чаще политики; IP/global bucket возвращает `429`; OTP, полученный в последнем разрешённом событии, остаётся валиден.

### AUTH-05 — Смена recovery email не требует повторной аутентификации

- **Severity:** Medium
- **CWE:** CWE-620 — Unverified Password Change
- **OWASP:** A07:2021 — Identification and Authentication Failures
- **Затронутые файлы:**
  - `src/Http/WebController.php:360-416`
  - `src/Domain/EmailAuthService.php:231-325,327-364`
  - `views/cabinet.php:136-159`
- **Маршруты:** `POST /cabinet/profile/email/request`, `POST /cabinet/profile/email/verify`, затем `POST /password/forgot` и `POST /password/reset`.
- **Условия эксплуатации:** злоумышленник уже получил действующую пользовательскую сессию. Он может открыть `/cabinet`, получить CSRF token, и контролирует новый email. Знание текущего пароля не требуется.
- **Последствия:** временный session hijack превращается в постоянный account takeover: злоумышленник меняет login/recovery email на свой, затем получает reset OTP на этот адрес и устанавливает известный ему пароль; владелец теряет привычный email-вход.
- **Доказательство из кода:** controller передаёт в `beginEmailChange()` только `user_id` из сессии и новый email, без `current_password`/recent-auth proof (`WebController.php:360-368`). После кода, отправленного на новый адрес, `verifyEmailChange()` обновляет и `email_accounts.email`, и `users.email` (`EmailAuthService.php:311-319`). После этого обычный password reset отправляет OTP уже на новый адрес (`EmailAuthService.php:366-395`). Для сравнения, непосредственная смена существующего пароля корректно требует `password_verify(currentPassword)` (`EmailAuthService.php:343-348`).
- **Безопасный способ проверки:** локальный тестовый аккаунт и два browser sessions. Скопировать cookie первой сессии во вторую, запросить смену на локальный mailbox, подтвердить код, затем выполнить reset на новый email без знания старого пароля. Не использовать реальные аккаунты.
- **Исправление:** для email/password accounts требовать текущий пароль или свежую reauthentication; для Telegram-only accounts — явное подтверждение в уже связанном Telegram; уведомлять старый и новый адрес; ввести короткоживущий `recent_auth_at`; после изменения identity отзывать остальные сессии и outstanding login/reset/link tokens.
- **Regression test:** запрос email change без текущего пароля/recent Telegram approval отклоняется; неверный пароль не создаёт OTP; после успешной reauth смена разрешена, старый email получает уведомление, старые сессии и токены становятся недействительны.

### AUTH-06 — Нет управляемого срока жизни и централизованного отзыва сессий

- **Severity:** Medium
- **CWE:** CWE-613 — Insufficient Session Expiration
- **OWASP:** A07:2021 — Identification and Authentication Failures
- **Затронутые файлы:**
  - `src/Core/Web.php:9-25`
  - `src/Core/Auth.php:11-20,40-49,87-96`
  - `src/Domain/EmailAuthService.php:179-221,327-364`
  - `src/Http/AdminController.php:2077-2097`
  - `database/schema.sql:3-13,63-81,699-718`
- **Условия эксплуатации:** атакующий получил действующую session cookie либо сессия осталась на чужом устройстве. Реальная длительность дополнительно зависит от внешнего `php.ini`/session handler.
- **Последствия:** приложение не завершает сессию по собственному idle/absolute timeout; смена или восстановление пользовательского пароля и смена admin password не отзывают другие сессии. Украденная cookie продолжает давать доступ, пока PHP session storage её сохраняет, пользователь не заблокирован/администратор не деактивирован или конкретная сессия не уничтожена logout-ом.
- **Доказательство из кода:** cookie имеет только browser-session lifetime `0` (`Web.php:15-24`), но в `$_SESSION` отсутствуют `created_at`, `last_activity`, `auth_version` и проверки TTL. `Auth::user()`/`Auth::admin()` проверяют только ID и active/blocked flag (`Auth.php:11-20,40-49`). `Auth::logout()` уничтожает только текущую PHP session (`Auth.php:87-96`). Password reset/change обновляют hash, но не меняют session version и не удаляют серверные auth sessions/`login_tokens` (`EmailAuthService.php:213-215,349-361`; `AdminController.php:2090-2092`). Таблицы управляемых web-сессий отсутствуют.
- **Безопасный способ проверки:** локально войти одним аккаунтом в двух независимых сессиях; во второй сменить/reset пароль; первой cookie снова открыть `/cabinet`. Отдельно искусственно состарить `last_activity` невозможно — такого поля/контроля нет. Не переносить cookie за пределы локального стенда.
- **Исправление:** idle и absolute deadlines на уровне приложения; server-side `auth_sessions` либо `users.auth_version`/`admins.auth_version`; проверка версии на каждом запросе; revoke-all при reset, password/email change, блокировке и security action; ротация ID после reauthentication; UI «выйти на всех устройствах». Не полагаться только на вероятностный PHP GC.
- **Regression test:** сессия старше idle/absolute TTL получает redirect/401; после reset/change password старая параллельная сессия и ранее выданный Telegram login token отклоняются; текущая сессия действует только согласно явно выбранной политике.

### AUTH-07 — Telegram login меняет auth state по GET

- **Severity:** Medium
- **CWE:** CWE-352 — Cross-Site Request Forgery
- **OWASP:** A01:2021 — Broken Access Control
- **Затронутые файлы:**
  - `public/index.php:119`
  - `src/Http/WebController.php:84-93`
  - `src/Domain/UserService.php:161-182`
  - `src/Core/Auth.php:33-38`
  - `views/login.php:14-17`
- **Маршрут:** `GET /auth/tg/{token}`.
- **Условия эксплуатации:** атакующий получает собственную действующую Telegram login link и в течение 10 минут заставляет жертву перейти по ней либо загружает её как top-level navigation. Токен должен быть ещё не использован.
- **Последствия:** браузер жертвы без подтверждения переключается на аккаунт атакующего (login CSRF/session swapping). Действия, данные поддержки или покупки, которые жертва считает своими, оказываются в контролируемом атакующим аккаунте.
- **Доказательство из кода:** state-changing маршрут зарегистрирован как GET (`public/index.php:119`). `telegramLogin()` сразу потребляет bearer token и вызывает `Auth::loginUser()` без CSRF или confirmation step (`WebController.php:84-92`). `SameSite=Lax` разрешает cookie при cross-site top-level GET, а даже новая cookie-сессия всё равно будет аутентифицирована как владелец присланного токена. Криптографическая стойкость и одноразовость токена не подтверждают, что браузер принадлежит тому же человеку, который запросил ссылку.
- **Безопасный способ проверки:** на локальном стенде создать user A и его login token; в независимом браузере B с другой/гостевой сессией открыть ссылку A. Текущий код сразу устанавливает `user_id=A`. Не отправлять ссылку третьим лицам.
- **Исправление:** GET только показывает `no-store` confirmation page и не меняет auth state; завершать вход отдельным POST с session-bound CSRF и явным действием пользователя; показывать маскированную identity, в которую выполняется вход; после POST регенерировать session ID; не класть секрет в сторонние ресурсы/analytics/access logs сверх необходимого.
- **Regression test:** GET с валидным Telegram token не создаёт authenticated session; POST без CSRF получает 419; POST с токеном страницы потребляет login token ровно один раз и регенерирует session ID; повтор и параллельный POST отклоняются.

## Потенциальные риски

Эти пункты имеют техническое основание, но для объявления подтверждённой эксплуатационной уязвимостью не хватает runtime-измерения или production-конфигурации.

### RISK-01 — Timing oracle на login

При неизвестном email/username код не вызывает `password_verify()`, а при существующем — вызывает, после чего обе ветки дополнительно спят 500 мс (`EmailAuthService.php:133-139`; `AdminController.php:98-104`). Стоимость password hash может оставлять статистически измеримую разницу. Runtime PHP в текущем окружении отсутствует, поэтому распределения времени не измерялись. Исправление: всегда выполнять `password_verify()` против реального или заранее созданного dummy hash и только затем применять одинаковый limiter/delay. CWE-208, OWASP A07.

### RISK-02 — Неодинаковые границы password policy

Регистрация и reset проверяют только минимум 10 символов и не задают максимум (`EmailAuthService.php:34-35,189-190`); profile change задаёт 10–200 (`EmailAuthService.php:327-330`); admin — минимум 12 без верхней границы (`AdminController.php:2087-2091,2612-2641`). Используется `PASSWORD_DEFAULT`, но фактический алгоритм зависит от установленного PHP; `password_needs_rehash()` отсутствует. Для алгоритмов с ограничением входа длинные пароли могут вести себя неожиданно, а очень большие POST создают лишнюю работу. Нужна единая byte-aware policy, разумный максимум (например, 128–256 bytes), запрет NUL, rehash-on-login и проверка с фактической target PHP build. CWE-521, OWASP A07.

### RISK-03 — Несколько одновременно действующих Telegram login links

`createLoginLink()` всегда добавляет новую строку и не отзывает предыдущие неиспользованные `login_tokens` (`UserService.php:161-167`). Каждая ссылка действует 10 минут. Это увеличивает окно после утечки старой ссылки, хотя сама утечка данным review не подтверждена. Рекомендуется оставить не более одного outstanding login token на пользователя и отзывать все при security events.

### RISK-04 — Secure cookie зависит от конфигурации HTTPS/proxy

`HttpOnly` и `SameSite=Lax` заданы явно, `Domain` пустой, что хорошо (`Web.php:15-24`). `Secure` вычисляется по `APP_URL`, `HTTPS` или доверенному `X-Forwarded-Proto` (`Web.php:19-21`). Installer принудительно принимает HTTPS (`InstallerController.php:163-179`), но ручная неверная конфигурация может выпустить cookie без `Secure`. Фактическая aaPanel/proxy-конфигурация не проверялась. Следует fail closed в production и проверять trusted proxy по allowlist.

## Hardening-рекомендации

Это не отдельные подтверждённые уязвимости:

1. Включить MFA для всех owner/admin accounts; для owner предпочтительнее WebAuthn/passkeys, допустим TOTP с recovery codes.
2. Включить `session.use_strict_mode=1`, cookies-only sessions, явные session GC/handler settings; рассмотреть cookie-name с префиксом `__Host-` при HTTPS и `Path=/`.
3. Добавить `Cache-Control: no-store` на login/reset/verify/cabinet/admin responses и исключить `/auth/tg/*` из analytics и access-log query/path retention либо редактировать токен.
4. После успешного login выполнять `password_needs_rehash()` и обновлять hash в транзакции.
5. Проверять новые пароли по denylist скомпрометированных/частых значений без отправки полного пароля внешнему сервису; разрешать password managers и paste.
6. Логировать failed/success login, limiter events, reset/email/link issuance и revoke-all без паролей, OTP, session IDs и plain tokens; настроить alerting для admin login anomalies.
7. Добавить security notification при password reset, email/Telegram link change, создании/изменении администратора.
8. Для owner/staff password change требовать recent auth и отзывать остальные admin sessions.
9. Добавить явную кнопку revoke Telegram link с подтверждением обеих сторон; сейчас UI только создаёт link и сообщает, что связанный Telegram уже подключён (`views/cabinet.php:155-159`).
10. Не использовать fingerprint User-Agent/IP как единственный auth-фактор: это лишь дополнительный сигнал риска, а не замена expiry/revocation.

## Проверка 26 требуемых пунктов

| № | Проверка | Результат |
|---:|---|---|
| 1 | Password hashing | Реализовано: `password_hash(PASSWORD_DEFAULT)` и `password_verify`; plaintext не найден. Нет rehash-on-login; фактический алгоритм зависит от runtime. |
| 2 | Password policy | User min 10, admin min 12; policy неодинакова, нет breached-password check/MFA и max на register/reset. RISK-02. |
| 3 | Session fixation | Основная защита есть: `session_regenerate_id(true)` для user/admin (`Auth.php:33-38,80-85`). |
| 4 | Session hijacking | HTTPS-cookie controls частично снижают риск; stolen-session persistence подтверждена AUTH-05/06. |
| 5 | Cookie flags | `HttpOnly=true`, `SameSite=Lax`, host-only, session lifetime; `Secure` условный (`Web.php:15-24`). RISK-04. |
| 6 | Session expiration | Application-level idle/absolute timeout отсутствует. AUTH-06. |
| 7 | Logout | `POST` + CSRF; очищает `$_SESSION`, cookie и текущую server session (`Auth.php:87-96`; `WebController.php:231-235`). Не revoke-all. |
| 8 | Telegram one-time login | 32 random bytes, SHA-256 в БД, TTL 10 минут, used flag, row lock. Но вход по GET — AUTH-07; несколько outstanding — RISK-03. |
| 9 | Password reset token | Шестизначный OTP, HMAC с `app.key`, payload связывает `user_id`, удаление после успеха (`EmailAuthService.php:179-221,366-405`). |
| 10 | Email verification codes | HMAC с email/code/purpose; register/email_change разделены purpose; storage общий (`email_verification_codes`). |
| 11 | Срок действия OTP | 15 минут для register/reset/email_change; проверка expiry выполняется до сравнения. |
| 12 | Число попыток | 5 неверных попыток на конкретный выданный код; инкремент внутри транзакции. Нет общего abuse bucket. |
| 13 | Повторное использование токенов | OTP удаляется после успеха; login/link token получает `used_at`. Повторное успешное использование не найдено. |
| 14 | Race conditions | Consume/verify защищены `FOR UPDATE`; SQLite использует `BEGIN IMMEDIATE` (`Database.php:61-99`). Issuance cooldown неатомарен — AUTH-04. |
| 15 | Brute force | Login/admin защита отсутствует кроме 500 мс sleep — AUTH-02. OTP имеет 5 попыток, но issuance abuse не закрыт. |
| 16 | Credential stuffing | Нет limiter, MFA, risk scoring или breached credential controls — AUTH-02/hardening. |
| 17 | Rate limiting | Нет общего limiter/429. Есть только 60 секунд на reset/email-change и 5 OTP attempts; registration issuance не ограничена. |
| 18 | User enumeration | Generic login error хороший; регистрация/reset раскрывают состояние — AUTH-03; timing — RISK-01. |
| 19 | Email enumeration | Подтверждена AUTH-03. |
| 20 | Timing attacks | `hash_equals` применяется для CSRF/OTP; login dummy hash отсутствует — RISK-01. Runtime не измерялся. |
| 21 | Takeover через привязку Telegram | Link token 24 random bytes, 15 минут, one-time, row lock; но pre-hijacking через unverified `users.email` подтверждён AUTH-01. Webhook secret проверяется fail-closed (`WebhookController.php:22-38`). |
| 22 | CSRF login/logout/reset | Email/admin login, logout, register, reset, profile changes требуют CSRF. Исключение — GET Telegram login, AUTH-07. |
| 23 | Смена email/password другого пользователя | User endpoints берут `user_id` только из server session, IDOR по POST-параметру не найден. Admin может менять профиль в рамках разрешения `users`. AUTH-01/05 дают другие takeover-цепочки. |
| 24 | Параллельные запросы | Verification/consume сериализованы; issuance reset/email-change допускает race — AUTH-04. |
| 25 | Восстановление через Telegram | Код отправляется на `telegram_id` того же `user_id`; Telegram webhook требует secret header. Enumeration/rate/session-revocation проблемы остаются. |
| 26 | Admin authentication | Hash + generic error + session regeneration + current password for password change реализованы; нет rate limit, MFA, expiry/revoke-all — AUTH-02/06 и hardening. |

## Отсутствие информации и ограничения доказательств

- В текущем локальном окружении команда `php` отсутствует, поэтому `tests/run.php`, runtime timing benchmark и HTTP concurrency PoC не запускались. Все подтверждённые находки основаны на полных достижимых ветках кода и ограничениях схемы, а не на README.
- Неизвестны production `php.ini`: `session.save_handler`, `session.gc_maxlifetime`, `session.use_strict_mode`, entropy/session ID settings. Они могут сократить практическое окно AUTH-06, но не добавляют отсутствующий application-level revoke/absolute timeout.
- Неизвестны внешние aaPanel/nginx/WAF/CDN rate limits. В коде приложения и поставляемом nginx-фрагменте их нет; наличие компенсирующей production-защиты не подтверждено.
- Не проверялись production TLS/HSTS, cookie response headers, SMTP/Telegram delivery latency, реальные DB isolation settings и значение `TELEGRAM_WEBHOOK_SECRET`.
- Существующие тесты подтверждают one-time password reset и Telegram link happy path (`tests/run.php:927-990`), но не проверяют pre-hijacking, limiter, enumeration, session expiry/revocation, login CSRF и конкурентную выдачу OTP.

## Приоритет исправления

1. Устранить AUTH-01 и мигрировать/разделить receipt email и verified identity email.
2. Ввести единый atomic auth/OTP limiter (AUTH-02/04) и одновременно закрыть response oracles AUTH-03.
3. Требовать recent auth для identity changes и внедрить session revocation/expiry (AUTH-05/06).
4. Переделать Telegram GET-login в confirmation + POST (AUTH-07).
5. После этого добавить MFA, rehash, security notifications и полноценные auth regression tests.

## Передать следующему этапу

- В data-model/payment review проверить все места использования `users.email`: сейчас это одновременно receipt/contact email и auth identity. Нужна миграция данных с явным признаком источника/верификации.
- В infrastructure/logging review проверить редактирование bearer token в access logs для `/auth/tg/{token}`, реальные PHP session settings, HSTS и внешние rate limits.
- В authorization review отдельно оценить, должен ли любой operator с разделом `users` менять `users.email` произвольного клиента (`AdminController::saveUserProfile()`, `src/Http/AdminController.php:1215-1229`); здесь это не классифицировано как уязвимость, потому что ожидаемая permission model для операторов не задана.
