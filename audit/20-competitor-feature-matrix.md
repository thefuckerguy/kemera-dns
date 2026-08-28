# VPN Cabinet: конкурентная матрица VPN/proxy management и subscription-management систем

Дата проверки: **2026-08-26**  
Локальный объект: **VPN Cabinet 0.3.42** (`VERSION:1`)  
Метод: статическая проверка локального кода VPN Cabinet и веб-исследование первичных источников конкурентов — официальных репозиториев, документации и release notes. Активное тестирование внешних систем не проводилось.

## 1. Правила оценки

- `YES` — функция прямо подтверждена текущим кодом VPN Cabinet либо актуальным первичным источником конкурента.
- `PARTIAL` — реализована только часть функции, функция требует внешнего дополнения, либо найден близкий механизм без полного заявленного поведения.
- `NO` — для VPN Cabinet отсутствие подтверждено поиском по коду и схеме; для конкурента есть достаточно определенное свидетельство из официальной документации/карты кода либо прямое официальное сравнение.
- `UNKNOWN` — первичных данных недостаточно. Отсутствие упоминания не трактуется как `NO`.
- Для Remnawave и Marzban функции внешних магазинов/Telegram-ботов не приравниваются к функциям ядра. Если такую возможность дает отдельный проект, результат не выше `PARTIAL`.
- `response rules` означает настраиваемые правила ответа на subscription-запрос по заголовкам/клиенту/ОС с выбором формата, шаблона, HTTP-статуса или заголовков. Обычный выбор формата по `User-Agent` дает не более `PARTIAL`.
- `recurring payments` означает повторное списание через сохраненный платежный метод. Ручное продление или автоматическое продление срока без платежного провайдера не считается recurring payment.
- `audit log` означает журнал административных действий. Access/error logs и Telegram-логирование сами по себе не считаются audit log.

README конкурентов использовался только вместе с документацией, текущей картой кода или release notes. Для VPN Cabinet README не использовался как доказательство.

## 2. Срез версий

| Проект | Проверенный срез | Первичный источник |
|---|---:|---|
| VPN Cabinet | `0.3.42` | `VERSION:1`; локальный checkout |
| Remnawave | `v3.3.2`, помечен Latest | [официальные releases](https://github.com/remnawave/panel/releases) |
| Marzban | `v0.8.4`, помечен Latest | [официальные releases](https://github.com/Gozargah/Marzban/releases) |
| Hiddify Manager | `v12.3.3`, помечен Latest | [официальные releases](https://github.com/hiddify/Hiddify-Manager/releases) |
| 3X-UI | `v3.7.0`, помечен Latest | [официальные releases](https://github.com/MHSanaei/3x-ui/releases) |
| V2Board | `1.7.4`, помечен Latest | [официальные releases](https://github.com/v2board/v2board/releases) |

Дата проверки всех ссылок в документе — **2026-08-26**. GitHub в выдаче для части releases показывает день и месяц без года; год релиза из этого интерфейса не выводился по предположению.

## 3. Feature matrix

### ADMIN

| Feature | VPN Cabinet | Remnawave | Marzban | Hiddify | 3X-UI | V2Board | Источник |
|---|---|---|---|---|---|---|---|
| users | YES | YES | YES | YES | YES | YES | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-A](https://gozargah.github.io/marzban/en/docs/introduction); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-A](https://docs.v2board.com/) |
| nodes | YES | YES | YES | PARTIAL | YES | YES | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-node](https://gozargah.github.io/marzban/en/docs/marzban-node); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-node](https://docs.v2board.com/use/node) |
| traffic | YES | YES | YES | YES | YES | YES | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-A](https://gozargah.github.io/marzban/en/docs/introduction); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-clients](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/clients.mdx); [V-node](https://docs.v2board.com/use/node) |
| metrics | PARTIAL | YES | PARTIAL | PARTIAL | YES | PARTIAL | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-A](https://gozargah.github.io/marzban/en/docs/introduction); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-metrics](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/server.mdx); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| monitoring | PARTIAL | YES | YES | YES | YES | PARTIAL | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-A](https://gozargah.github.io/marzban/en/docs/introduction); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-node](https://docs.v2board.com/use/node) |
| roles | YES | NO | PARTIAL | YES | NO | PARTIAL | [VC-A](#vpn-cabinet-code-evidence); [R-compare](https://docs.rw/overview/comparison-of-functions/); [M-cli](https://gozargah.github.io/marzban/en/docs/marzban-cli); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| audit log | YES | UNKNOWN | UNKNOWN | UNKNOWN | UNKNOWN | UNKNOWN | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| API | PARTIAL | YES | YES | YES | YES | PARTIAL | [VC-A](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-api](https://gozargah.github.io/marzban/en/docs/api); [H-api](https://hiddify.com/manager/contribution/How-to-use-API-in-HiddifyManager-project/); [X-api](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/index.mdx); [V-repo](https://github.com/v2board/v2board) |
| automation | YES | YES | YES | YES | YES | YES | [VC-A](#vpn-cabinet-code-evidence); [R-webhooks](https://docs.rw/features/webhooks/); [M-bot](https://gozargah.github.io/marzban/en/docs/telegram-bot); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |

### SUBSCRIPTIONS

| Feature | VPN Cabinet | Remnawave | Marzban | Hiddify | 3X-UI | V2Board | Источник |
|---|---|---|---|---|---|---|---|
| client formats | PARTIAL | YES | YES | YES | YES | YES | [VC-S](#vpn-cabinet-code-evidence); [R-templates](https://docs.rw/learn-en/templates/); [M-sub](https://gozargah.github.io/marzban/en/docs/subscription); [H-sub](https://hiddify.com/manager/domain-worker-cdn-and-tunneling/How-to-create-subscription-link-on-Hiddify/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-advanced](https://docs.v2board.com/use/advanced) |
| templates | PARTIAL | YES | YES | PARTIAL | YES | YES | [VC-S](#vpn-cabinet-code-evidence); [R-templates](https://docs.rw/learn-en/templates/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-templates](https://github.com/MHSanaei/3x-ui/blob/main/docs/custom-subscription-templates.md); [V-advanced](https://docs.v2board.com/use/advanced) |
| response rules | NO | YES | PARTIAL | PARTIAL | PARTIAL | PARTIAL | [VC-S](#vpn-cabinet-code-evidence); [R-SRR](https://docs.rw/learn-en/routing-rules/); [M-host](https://gozargah.github.io/marzban/en/docs/host-settings); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-repo](https://github.com/v2board/v2board/blob/master/app/Http/Controllers/Client/ClientController.php) |
| HWID | YES | YES | NO | UNKNOWN | YES | UNKNOWN | [VC-S](#vpn-cabinet-code-evidence); [R-HWID](https://docs.rw/features/hwid-device-limit/); [R-compare](https://docs.rw/overview/comparison-of-functions/); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-repo](https://github.com/v2board/v2board) |
| device management | YES | YES | NO | UNKNOWN | YES | UNKNOWN | [VC-S](#vpn-cabinet-code-evidence); [R-HWID](https://docs.rw/features/hwid-device-limit/); [R-compare](https://docs.rw/overview/comparison-of-functions/); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-repo](https://github.com/v2board/v2board) |
| traffic reset | YES | YES | YES | UNKNOWN | YES | YES | [VC-S](#vpn-cabinet-code-evidence); [R-users](https://docs.rw/learn-en/users/); [M-A](https://gozargah.github.io/marzban/en/docs/introduction); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-sub](https://docs.v2board.com/use/subscribe) |
| routing | NO | YES | YES | YES | YES | YES | [VC-S](#vpn-cabinet-code-evidence); [R-routing](https://docs.rw/learn-en/server-routing/); [M-core](https://gozargah.github.io/marzban/en/docs/core-settings); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-node](https://docs.v2board.com/use/node) |

### BILLING

| Feature | VPN Cabinet | Remnawave | Marzban | Hiddify | 3X-UI | V2Board | Источник |
|---|---|---|---|---|---|---|---|
| plans | YES | PARTIAL | PARTIAL | PARTIAL | NO | YES | [VC-B](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-sub](https://docs.v2board.com/use/subscribe) |
| balance | PARTIAL | PARTIAL | UNKNOWN | UNKNOWN | NO | YES | [VC-B](#vpn-cabinet-code-evidence); [R-shop-web](https://github.com/3252a8/remnawave-minishop/blob/main/docs/features/web-app.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| payments | YES | PARTIAL | PARTIAL | UNKNOWN | NO | YES | [VC-B](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-pay](https://docs.v2board.com/use/payment) |
| coupons | YES | PARTIAL | UNKNOWN | UNKNOWN | NO | YES | [VC-B](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| trial | YES | PARTIAL | PARTIAL | PARTIAL | PARTIAL | UNKNOWN | [VC-B](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-clients](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/clients.mdx); [V-repo](https://github.com/v2board/v2board) |
| renewal | YES | PARTIAL | PARTIAL | PARTIAL | PARTIAL | YES | [VC-B](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-sub](https://docs.v2board.com/use/subscribe) |
| referrals | YES | PARTIAL | UNKNOWN | UNKNOWN | NO | YES | [VC-B](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| recurring payments | NO | PARTIAL | UNKNOWN | UNKNOWN | NO | UNKNOWN | [VC-B](#vpn-cabinet-code-evidence); [R-shop-release](https://github.com/3252a8/remnawave-minishop/releases); [M-shop](https://github.com/avgordeev/marzban-shop); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-pay](https://docs.v2board.com/use/payment) |

### SUPPORT / MARKETING

| Feature | VPN Cabinet | Remnawave | Marzban | Hiddify | 3X-UI | V2Board | Источник |
|---|---|---|---|---|---|---|---|
| tickets | YES | PARTIAL | UNKNOWN | UNKNOWN | NO | YES | [VC-M](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-shop](https://github.com/avgordeev/marzban-shop); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| notifications | YES | YES | YES | YES | YES | YES | [VC-M](#vpn-cabinet-code-evidence); [R-webhooks](https://docs.rw/features/webhooks/); [M-bot](https://gozargah.github.io/marzban/en/docs/telegram-bot); [H-bot](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-set-up-and-use-Telegram-bot-on-Hiddify-panel/); [X-panel](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/panel.mdx); [V-email](https://docs.v2board.com/use/email) |
| Telegram | YES | YES | YES | YES | YES | YES | [VC-M](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-bot](https://gozargah.github.io/marzban/en/docs/telegram-bot); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-tg](https://docs.v2board.com/use/telegram) |
| broadcasts | YES | PARTIAL | UNKNOWN | UNKNOWN | UNKNOWN | PARTIAL | [VC-M](#vpn-cabinet-code-evidence); [R-shop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md); [M-bot](https://gozargah.github.io/marzban/en/docs/telegram-bot); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| CRM | PARTIAL | PARTIAL | UNKNOWN | UNKNOWN | PARTIAL | PARTIAL | [VC-M](#vpn-cabinet-code-evidence); [R-webhooks](https://docs.rw/features/webhooks/); [M-cli](https://gozargah.github.io/marzban/en/docs/marzban-cli); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| segmentation | PARTIAL | PARTIAL | PARTIAL | PARTIAL | PARTIAL | PARTIAL | [VC-M](#vpn-cabinet-code-evidence); [R-shop-web](https://github.com/3252a8/remnawave-minishop/blob/main/docs/features/web-app.md); [M-cli](https://gozargah.github.io/marzban/en/docs/marzban-cli); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-node](https://docs.v2board.com/use/node) |

### INFRA

| Feature | VPN Cabinet | Remnawave | Marzban | Hiddify | 3X-UI | V2Board | Источник |
|---|---|---|---|---|---|---|---|
| health | PARTIAL | YES | YES | YES | YES | PARTIAL | [VC-I](#vpn-cabinet-code-evidence); [R-webhooks](https://docs.rw/features/webhooks/); [M-node](https://gozargah.github.io/marzban/en/docs/marzban-node); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-node](https://docs.v2board.com/use/node) |
| Prometheus | NO | YES | UNKNOWN | UNKNOWN | UNKNOWN | UNKNOWN | [VC-I](#vpn-cabinet-code-evidence); [R-env](https://docs.rw/install/environment-variables/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-metrics](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/server.mdx); [V-repo](https://github.com/v2board/v2board) |
| node analytics | PARTIAL | YES | PARTIAL | PARTIAL | YES | YES | [VC-I](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-A](https://gozargah.github.io/marzban/en/docs/introduction); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| infrastructure costs | NO | YES | NO | UNKNOWN | NO | UNKNOWN | [VC-I](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [R-compare](https://docs.rw/overview/comparison-of-functions/); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-repo](https://github.com/v2board/v2board) |
| alerts | NO | YES | PARTIAL | PARTIAL | YES | PARTIAL | [VC-I](#vpn-cabinet-code-evidence); [R-webhooks](https://docs.rw/features/webhooks/); [M-bot](https://gozargah.github.io/marzban/en/docs/telegram-bot); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-email](https://docs.v2board.com/use/email) |
| failover/load balancing | PARTIAL | PARTIAL | PARTIAL | PARTIAL | YES | PARTIAL | [VC-I](#vpn-cabinet-code-evidence); [R-nodes](https://docs.rw/learn-en/nodes/); [M-node](https://gozargah.github.io/marzban/en/docs/marzban-node); [H-A](https://github.com/hiddify/Hiddify-Manager); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-node](https://docs.v2board.com/use/node) |

### SECURITY

| Feature | VPN Cabinet | Remnawave | Marzban | Hiddify | 3X-UI | V2Board | Источник |
|---|---|---|---|---|---|---|---|
| 2FA | NO | PARTIAL | UNKNOWN | UNKNOWN | YES | UNKNOWN | [VC-SEC](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-panel](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/panel.mdx); [V-repo](https://github.com/v2board/v2board) |
| OAuth/SSO | PARTIAL | YES | UNKNOWN | UNKNOWN | PARTIAL | UNKNOWN | [VC-SEC](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-repo](https://github.com/hiddify/Hiddify-Manager); [X-panel](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/panel.mdx); [V-repo](https://github.com/v2board/v2board) |
| API keys | PARTIAL | YES | PARTIAL | YES | YES | PARTIAL | [VC-SEC](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-api](https://hiddify.com/manager/contribution/How-to-use-API-in-HiddifyManager-project/); [X-release](https://github.com/MHSanaei/3x-ui/releases); [V-repo](https://github.com/v2board/v2board) |
| audit logs | YES | UNKNOWN | UNKNOWN | UNKNOWN | UNKNOWN | UNKNOWN | [VC-SEC](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/); [X-A](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md); [V-changelog](https://docs.v2board.com/CHANGELOG) |
| session management | PARTIAL | UNKNOWN | PARTIAL | PARTIAL | YES | YES | [VC-SEC](#vpn-cabinet-code-evidence); [R-A](https://docs.rw/learn-en/quick-start/); [M-config](https://gozargah.github.io/marzban/en/docs/configuration); [H-api](https://hiddify.com/manager/contribution/How-to-use-API-in-HiddifyManager-project/); [X-auth](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/authentication.mdx); [V-auth](https://github.com/v2board/v2board/blob/master/app/Services/AuthService.php) |

<a id="vpn-cabinet-code-evidence"></a>

## 4. VPN Cabinet: code evidence

Этот раздел является доказательной базой значений VPN Cabinet. UI-файлы указаны там, где функция имеет пользовательский или административный интерфейс.

### VC-A — ADMIN

- **Users:** маршруты `GET /admin/users`, `GET /admin/users/{id}`, `POST /admin/users`, операции подписки пользователя — `public/index.php:191-212`; контроллер `App\Http\AdminController::{users,user,createUser}` (`src/Http/AdminController.php:794`, `1014`); таблицы `users`, `subscriptions`, `vpn_accesses` (`database/schema.sql:63-81`, `345-418`); UI `views/admin/users.php`, `views/admin/user.php`, `views/admin/user-new.php`.
- **Nodes:** маршруты CRUD, sync и test — `public/index.php:164-173`; `AdminController::{nodes,syncAllServers,testNode}` (`src/Http/AdminController.php:386`, `425`, `562`); таблицы `vpn_nodes`, `vpn_inbounds`, `vpn_inbound_order` (`database/schema.sql:163-210`); UI `views/admin/nodes/index.php`, `views/admin/nodes/form.php`, `views/admin/servers.php`.
- **Traffic / node data:** `App\Vpn\ConnectionActivityService`, таблицы `connection_activity`, `connection_ip_activity`, `connection_ip_risk` (`database/schema.sql:434-465`); dashboard `AdminController::dashboard()` (`src/Http/AdminController.php:119`), UI `views/admin/dashboard.php`. Это operational statistics, но отдельного формата метрик/экспортера нет, поэтому `metrics = PARTIAL` и `monitoring = PARTIAL`.
- **Roles:** `admins`, `roles`, `admin_permissions` (`database/schema.sql:3-21`); `App\Core\Auth::canAdmin()` (`src/Core/Auth.php:61-78`); `AdminController::{staff,saveStaff}` (`src/Http/AdminController.php:2572-2657`); маршруты `public/index.php:253-256`; UI `views/admin/staff.php`.
- **Audit log:** таблица `audit_log` (`database/schema.sql:586-599`); `AdminController::audit()` (`src/Http/AdminController.php:2744-2755`).
- **API:** есть HTTP-маршруты кабинета/админки, платежные webhooks и cron endpoint (`public/index.php:107-258`), а `App\Vpn\ThreeXUiClient` вызывает API 3X-UI. Отдельный документированный management API для внешних клиентов и lifecycle API-токенов не найден — `PARTIAL`.
- **Automation:** `App\Http\CronController::run()` (`src/Http/CronController.php:24`), `App\Queue\JobWorker::run()` (`src/Queue/JobWorker.php:25`), `SubscriptionReminderService::run()` (`src/Domain/SubscriptionReminderService.php:24`), `TrafficResetService::run()` (`src/Vpn/TrafficResetService.php:19`), `ExpiredSubscriptionCleanupService::run()` (`src/Vpn/ExpiredSubscriptionCleanupService.php:22`), таблицы `jobs`, `subscription_reminders`, `webhook_events` (`database/schema.sql:383-397`, `561-584`).

### VC-S — SUBSCRIPTIONS

- **Endpoint и UI:** subscription-host routes `GET /health`, `GET /s/{token}/view`, `POST /s/{token}/devices/{id}/delete`, `GET /s/{token}` (`public/index.php:60-65`, `147-151`); `App\Http\SubscriptionController::{show,view,deleteDevice,health}` (`src/Http/SubscriptionController.php:25-175`); UI `views/subscription/show.php`, layout `views/layouts/subscription.php`.
- **Client formats:** `App\Vpn\SubscriptionService::clientPayload()` собирает share links из `vpn_accesses` и возвращает один Base64-список (`src/Vpn/SubscriptionService.php:153-221`). `SubscriptionController::view()` формирует deep links для Karing, Hiddify, v2rayNG и INCY (`src/Http/SubscriptionController.php:132-153`), но отдельных Clash/Mihomo/Sing-box/Xray JSON генераторов нет — `PARTIAL`.
- **Templates:** есть брендированная HTML-страница и subscription metadata headers (`SubscriptionController.php:220-247`), но нет редактора конфигурационных шаблонов по форматам — `PARTIAL`.
- **Response rules:** нет модели или UI правил, которые сопоставляют request headers/UA/OS с произвольным типом ответа, шаблоном, HTTP-кодом и заголовками. Статусные ответы inactive/expired/device-limit являются фиксированной логикой контроллера, а не rule engine — `NO`.
- **HWID / devices:** `SubscriptionService::registerDevice()` читает настроенные device-ID headers, хеширует идентификатор, блокирует строку подписки и применяет `device_limit` (`src/Vpn/SubscriptionService.php:453-503`); list/remove — `289-319`; таблица `device_registrations` (`database/schema.sql:420-432`); кабинетные маршруты `public/index.php:130-131` и admin reset route `:209`.
- **Traffic reset:** `TrafficResetService::run()` и `traffic_reset_state` (`database/schema.sql:778-786`); пользовательская платная операция `POST /cabinet/subscriptions/{id}/traffic-reset/{provider}` (`public/index.php:137`), `WebController::checkoutTrafficReset()` (`src/Http/WebController.php:535`); plan fields в `plans` (`database/schema.sql:99-130`).
- **Routing:** `vpn_inbound_order` и `SubscriptionService::applyNodeNames()` (`src/Vpn/SubscriptionService.php:556-564`) управляют составом/порядком и именами ссылок. Маршрутизации трафика, server-side routing rules или health-based steering в коде не найдено — `NO`.

### VC-B — BILLING

- **Plans / payments:** `plans` и period/price/device/traffic fields (`database/schema.sql:99-130`); orders и add-on/renewal tables (`database/schema.sql:256-342`, `731-811`); UI `views/admin/plans/index.php`, `views/admin/plans/form.php`, `views/admin/orders.php`.
- **Providers:** `App\Payment\PaymentService::createOrder()` допускает `cryptopay`, `yookassa`, `referral_balance`, `free` (`src/Payment/PaymentService.php:17-49`); webhook routes `public/index.php:143-144`; `CryptoPayGateway` и `YooKassaGateway`.
- **Balance:** `referral_balance_transactions` и `ReferralService` поддерживают только реферальный баланс/выплаты, а не универсальный пополняемый wallet — `PARTIAL`.
- **Coupons / trial / referrals:** `promo_codes`, `promo_redemptions`, `auto_demo_grants`, referral tables (`database/schema.sql:212-242`, `670-729`); `WebController::redeemPromoCode()` (`src/Http/WebController.php:446`); `AdminController::createUserDemo()` (`src/Http/AdminController.php:1193`); UI `views/admin/promo-codes.php`, `views/admin/promotions.php`.
- **Renewal:** `App\Payment\SubscriptionRenewalService`, `renewal_orders` (`database/schema.sql:788-811`), `WebController::checkoutSubscriptionRenewal()` (`src/Http/WebController.php:548`) и Telegram renewal flow (`src/Telegram/BotService.php:366-381`).
- **Recurring payments:** в платежных моделях и gateway-коде не найдены saved payment method, mandate, recurring token или off-session charge. Продление запускается пользователем и создает новый order — `NO`.

### VC-M — SUPPORT / MARKETING

- **Tickets:** routes `public/index.php:179-188`, `App\Http\AdminController::{tickets,ticket}` (`src/Http/AdminController.php:636` и далее), `App\Http\WebController::createTicket()` (`src/Http/WebController.php:615`), таблицы `tickets`, `ticket_messages` (`database/schema.sql:467-500`); UI `views/admin/tickets/*`, `views/support/*`.
- **Notifications / Telegram:** Telegram bot/webhook/cron routes `public/index.php:139-145`; `App\Telegram\BotService`; `subscription_reminders` и `SubscriptionReminderService`; bot UI `views/admin/bot-settings.php`, `views/admin/bot-menu.php`.
- **Broadcasts:** `AdminController::{broadcasts,createBroadcast}` (`src/Http/AdminController.php:1472`, `1490`); `App\Domain\BroadcastService::createAndQueue()` (`src/Domain/BroadcastService.php:23-115`); `broadcasts` и delivery tables (`database/schema.sql:601-645`); UI `views/admin/broadcasts.php`.
- **CRM / segmentation:** user tags, orders, referrals, support, audit and broadcasts together form a lightweight customer-operation layer, but нет отдельной CRM pipeline/deals model — `PARTIAL`. Broadcast audience ограничен `all`, `active`, `expired` (`src/Domain/BroadcastService.php:350-361`) — segmentation `PARTIAL`.

### VC-I — INFRA

- **Health:** `vpn_nodes.last_check_status`, `last_check_message`, `last_check_at` (`database/schema.sql:163-179`), `AdminController::testNode()` (`src/Http/AdminController.php:562`) и sync-all route. Есть проверка/состояние, но не подтвержден полноценный непрерывный health-monitoring loop с SLA — `PARTIAL`.
- **Prometheus / costs / alerts:** в routes, schema, `src/` и UI не найдены Prometheus exporter/scrape endpoint, модель инфраструктурных затрат или инфраструктурный alerting engine — `NO`.
- **Node analytics:** connection activity/IP/risk и traffic дают операционные данные, но отдельная агрегированная аналитика по стоимости, availability и capacity не подтверждена — `PARTIAL`.
- **Failover/load balancing:** тариф может включать несколько targets/inbounds (`plan_targets`, `vpn_inbound_order`; `database/schema.sql:188-210`, `244-254`), и подписка содержит несколько links. Нет health-based переназначения или автоматического балансировщика; отказоустойчивость зависит от выбора клиента — `PARTIAL`.

### VC-SEC — SECURITY

- **2FA:** в auth routes, `App\Core\Auth` и schema нет TOTP/WebAuthn/recovery-code flow — `NO`. Это feature gap, а не автоматически подтвержденная уязвимость.
- **OAuth/SSO:** есть Telegram login token flow (`public/index.php:114`, `App\Http\AuthController::telegramLogin`), но нет общего OAuth2/OIDC/SAML провайдера — `PARTIAL`.
- **API keys:** encrypted API token у `vpn_nodes`, cron secret и webhook secrets существуют, но нет пользовательского/scoped management API key lifecycle — `PARTIAL`.
- **Audit:** `audit_log` и `AdminController::audit()` подтверждены; полнота покрытия всех действий в этом конкурентном этапе не проверялась.
- **Sessions:** `App\Core\Auth::{loginAdmin,loginUser}` вызывает `session_regenerate_id(true)` (`src/Core/Auth.php:33-38`, `80-85`), есть logout (`87-96`), но нет UI списка сессий, revoke-all, device/session inventory или явной модели TTL — `PARTIAL`.

## 5. Обоснование конкурентных оценок

### Remnawave

- Панель подтверждает users, nodes, per-node statistics, bandwidth, infrastructure billing и live Prometheus metrics в [Initial Setup](https://docs.rw/learn-en/quick-start/).
- Subscription layer имеет отдельные [templates](https://docs.rw/learn-en/templates/), [response rules](https://docs.rw/learn-en/routing-rules/), [server-side routing](https://docs.rw/learn-en/server-routing/) и [HWID device limit](https://docs.rw/features/hwid-device-limit/). Документация server-side routing помечает конкретный tutorial как демонстрационный и не production-ready; `YES` относится к самой возможности конфигурировать Xray routing, а не к готовому automatic failover.
- Automation/alerts подтверждены подписанными [webhooks](https://docs.rw/features/webhooks/) и observability-параметрами в [environment variables](https://docs.rw/install/environment-variables/).
- Passkeys, GitHub OAuth2, PocketID OIDC, Yandex ID и Telegram OAuth перечислены в [Initial Setup](https://docs.rw/learn-en/quick-start/). Passkey не приравнивался автоматически к отдельному 2FA flow, поэтому `2FA = PARTIAL`.
- Отсутствие multi-admin/roles у ядра подтверждалось [официальным сравнением функций](https://docs.rw/overview/comparison-of-functions/); этот источник является сравнением самого Remnawave и использован только для узких отрицательных утверждений, а не как единственное доказательство преимуществ.
- Коммерческие функции отнесены к `PARTIAL`, потому что их дает отдельный [Remnawave Minishop](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md), включенный в [официальный Awesome Remnawave](https://github.com/remnawave/panel/blob/main/docs/awesome-remnawave.mdx). Его current release notes подтверждают recurring/autorenew, но это не функция ядра Remnawave: [Minishop releases](https://github.com/3252a8/remnawave-minishop/releases).

### Marzban

- Users, multi-node, traffic/periodic limits, subscription links, monitoring, REST API, Telegram bot и multiple administrators подтверждены [официальным Introduction](https://gozargah.github.io/marzban/en/docs/introduction).
- Templates и JWT expiry подтверждены [Configuration](https://gozargah.github.io/marzban/en/docs/configuration); subscription page — [Subscription](https://gozargah.github.io/marzban/en/docs/subscription); routing — [Core Settings](https://gozargah.github.io/marzban/en/docs/core-settings).
- Admin lifecycle/ownership подтверждены [Marzban CLI](https://gozargah.github.io/marzban/en/docs/marzban-cli), но granular RBAC не доказан — `roles = PARTIAL`.
- Встроенный [Telegram bot](https://gozargah.github.io/marzban/en/docs/telegram-bot) является административным ботом, а не магазином. Продажи/платежи/trial подтверждены только отдельным [marzban-shop](https://github.com/avgordeev/marzban-shop), поэтому соответствующие значения `PARTIAL`; coupons, referrals и recurring не приписывались без доказательства.
- `HWID`/device management отмечены `NO` на основании [официального Remnawave comparison](https://docs.rw/overview/comparison-of-functions/), дополнительно сверенного с актуальным набором документированных Marzban subscription features. Это единственное отрицательное утверждение по subscription-device layer; остальные неподтвержденные поля оставлены `UNKNOWN`.

### Hiddify Manager

- Multi-user, multiple admin privileges, time/traffic limits, user pages, smart configs, Telegram bot, auto update и backup подтверждены [официальным репозиторием](https://github.com/hiddify/Hiddify-Manager).
- Dashboard, users, admin scopes, domains, resource/status/log actions и routing options проверены по [официальному manager guide](https://hiddify.com/manager/configuration-and-advanced-settings/How-to-configure-Hiddify-panel-properly/).
- API и `Hiddify-API-Key` подтверждены [официальным API guide](https://hiddify.com/manager/contribution/How-to-use-API-in-HiddifyManager-project/); subscription-only domain — [subscription guide](https://hiddify.com/manager/domain-worker-cdn-and-tunneling/How-to-create-subscription-link-on-Hiddify/).
- Центральное multi-server управление не документировано как полный аналог node inventory/analytics Remnawave/3X-UI, поэтому `nodes = PARTIAL`. Коммерческий billing, HWID, Prometheus и security-session features не выводились из общего назначения панели и оставлены `UNKNOWN`, если первичного подтверждения не найдено.

### 3X-UI

- Актуальная [architecture/code map](https://github.com/MHSanaei/3x-ui/blob/main/docs/architecture.md) подтверждает REST/WS API, remote nodes, users/clients, groups, traffic jobs, metrics history, health events, Telegram, subscription raw/JSON/Clash и cron jobs.
- REST contract и authentication: [API index](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/index.mdx), [authentication](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/authentication.mdx), [server metrics](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/reference/api/server.mdx).
- Clients, templates и panel security/notifications: [clients](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/clients.mdx), [custom subscription templates](https://github.com/MHSanaei/3x-ui/blob/main/docs/custom-subscription-templates.md), [panel config](https://github.com/MHSanaei/3x-ui/blob/main/docs/content/docs/en/config/panel.mdx).
- Release `v3.7.0` подтверждает per-client traffic reset cycle, HWID limits/removal, client-side subscription balancers и scoped/expiring API tokens: [releases](https://github.com/MHSanaei/3x-ui/releases).
- Calendar-day renewal/auto-renewal в 3X-UI — lifecycle клиента, не платежное списание. Поэтому `renewal = PARTIAL`, `recurring payments = NO`. В актуальной подробной карте кода нет payment/order/coupon/referral/ticket modules, поэтому эти core billing/support значения отмечены `NO`.

### V2Board

- Nodes, protocols, permission groups, parent/child topology и routing проверены по [Node guide](https://docs.v2board.com/use/node).
- Periodic/one-time plans, renewals и traffic reset — [Subscription guide](https://docs.v2board.com/use/subscribe); client configuration customization — [Advanced](https://docs.v2board.com/use/advanced); payment-provider extension layer — [Payment](https://docs.v2board.com/use/payment).
- Telegram и email notifications — [Telegram](https://docs.v2board.com/use/telegram), [Email](https://docs.v2board.com/use/email).
- Coupons, commissions/referrals, tickets, staff, node online statistics, Stripe и traffic reset подтверждены [официальным changelog](https://docs.v2board.com/CHANGELOG).
- Session inventory/revocation подтверждены текущим `AuthService`: [source](https://github.com/v2board/v2board/blob/master/app/Services/AuthService.php). User-agent driven client output проверен по [ClientController](https://github.com/v2board/v2board/blob/master/app/Http/Controllers/Client/ClientController.php).
- Публичный стабильный management API contract, HWID/device layer, 2FA/SSO, Prometheus, infra costs и recurring charge не подтверждены первичными источниками — соответствующие значения не повышались выше `PARTIAL` или оставлены `UNKNOWN`.

## 6. Telegram-боты и панели продаж: отдельный срез

| Экосистема | Проект | Подтвержденные возможности | Ограничение оценки | Источник |
|---|---|---|---|---|
| Remnawave | Remnawave Minishop `v3.5.8` | Telegram bot + Mini App, tariffs, payments, renewals, trial, promo, referrals, tickets, broadcasts, devices/HWID options, traffic add-ons, action logs, recurring/autorenew | Отдельный проект; функции не входят в core Remnawave | [README](https://github.com/3252a8/remnawave-minishop/blob/main/README.en.md), [releases](https://github.com/3252a8/remnawave-minishop/releases), [официальный каталог Remnawave](https://github.com/remnawave/panel/blob/main/docs/awesome-remnawave.mdx) |
| Marzban | marzban-shop | Telegram-магазин, test subscription, YooKassa, Cryptomus, товары/периоды | Отдельный небольшой проект; не подтверждены coupons, referrals, recurring, tickets и полноценная admin panel | [repository](https://github.com/avgordeev/marzban-shop) |
| Marzban | встроенный Marzban Telegram bot | Панельная статистика, bulk day/traffic changes, cleanup expired users, inbound operations, user templates, Xray restart | Административный бот, не billing/sales bot | [official bot documentation](https://gozargah.github.io/marzban/en/docs/telegram-bot) |

## 7. Выводы для позиционирования VPN Cabinet

1. **Главное преимущество VPN Cabinet — интегрированный commercial layer.** Plans, платежи, coupons, trial/demo, renewals, referrals, tickets и broadcasts находятся в одном PHP-приложении. У Remnawave и Marzban сопоставимая коммерция появляется через внешние Telegram-магазины; 3X-UI и Hiddify остаются прежде всего management-панелями.
2. **Главный subscription-gap относительно Remnawave — форматы и response rules.** VPN Cabinet отдает Base64 share-link list и HTML import page, но не имеет отдельного Mihomo/Clash/Sing-box/Xray JSON template engine и SRR.
3. **Главный infra-gap — observability.** В VPN Cabinet есть node check и activity/traffic data, но нет Prometheus, infrastructure cost accounting, отдельного alerting engine и подтвержденного health-based failover.
4. **Главный security-feature gap — 2FA и управляемые сессии/API keys.** Это конкурентный gap, а не вывод о наличии уязвимости. В рамках этого этапа не проводилась проверка bypass, hijacking или иных exploit conditions.
5. **Сильная differentiator-функция VPN Cabinet — встроенный HWID/device workflow вместе с биллингом докупки устройств и traffic operations.** У Remnawave HWID сильнее на subscription-management уровне, но коммерческий слой требует add-on; в Marzban актуальный HWID layer не подтвержден.

## 8. Ограничения и отсутствие информации

- Исследование является актуальным документальным/code-map срезом на 2026-08-26, а не развертыванием всех конкурентов.
- Активные запросы к чужим панелям, fuzzing, login attempts и эксплуатационные проверки не выполнялись.
- `UNKNOWN` нельзя использовать как доказательство отсутствия функции.
- `NO` в commercial layer Hiddify/V2Board намеренно применялся редко: без локального клона и полного route/schema review отсутствие документации недостаточно.
- Для V2Board официальная документация и changelog доступны, но часть contract-level возможностей хуже документирована, чем у Remnawave/3X-UI; поэтому API/security/observability оценки консервативны.
- Release page фиксирует актуальный tag, но не гарантирует, что оператор использует именно его. Матрица не описывает произвольные старые installations.

## 9. Передать следующему этапу

- Проверить целесообразность отдельного product-design этапа для multi-format subscription templates и Remnawave-style response rules.
- Проверить архитектурный вариант Prometheus exporter, node alerting и health-based routing без смешивания с billing domain.
- В security-feature roadmap отдельно оценить TOTP/WebAuthn, scoped API keys и session inventory/revocation. Это hardening/product-gap задачи; подтвержденных новых уязвимостей в этом конкурентном этапе не заявлено.
