INSERT INTO plans (code, name, description, duration_days, price_rub, price_crypto, crypto_asset, device_limit, traffic_gb, show_keys, is_active, sort_order)
VALUES
('start', 'Старт', 'Для одного устройства. Доступ по защищенной ссылке подписки.', 30, 299.00, 3.50, 'USDT', 1, 0, 0, 0, 10),
('family', 'Семейный', 'До пяти устройств. Доступ по защищенной ссылке подписки.', 30, 599.00, 7.00, 'USDT', 5, 0, 0, 0, 20),
('pro', 'Профессиональный', 'До десяти устройств и отображение отдельных ключей.', 30, 999.00, 12.00, 'USDT', 10, 0, 1, 0, 30)
ON DUPLICATE KEY UPDATE updated_at = updated_at;

INSERT INTO reply_templates (code, title, body, is_active)
VALUES
('greeting', 'Приветствие', 'Здравствуйте! Я подключился к вашему обращению и сейчас помогу разобраться.', 1),
('need_details', 'Нужны данные', 'Пожалуйста, пришлите название приложения, модель устройства и скриншот ошибки. Секретные ключи в сообщении не публикуйте.', 1),
('resolved', 'Проблема решена', 'Проверьте подключение еще раз. Если всё работает, мы закроем обращение; при повторении ошибки просто напишите сюда.', 1)
ON DUPLICATE KEY UPDATE updated_at = updated_at;

INSERT INTO instructions (slug, title, summary, body, is_active, sort_order)
VALUES
('android', 'Подключение на Android', 'Как добавить подписку в совместимое приложение.', '1. Откройте раздел «Мой DNS» и скопируйте ссылку подписки.\n2. Установите рекомендованное администратором приложение.\n3. Выберите импорт из буфера обмена или добавление подписки по URL.\n4. Обновите подписку и подключитесь к доступному серверу.', 1, 10),
('ios', 'Подключение на iPhone и iPad', 'Добавление подписки на iOS/iPadOS.', '1. Скопируйте ссылку подписки в личном кабинете или боте.\n2. Откройте рекомендованное приложение.\n3. Добавьте новую удаленную подписку по URL.\n4. Разрешите создание DNS-конфигурации и подключитесь.', 1, 20),
('windows', 'Подключение на Windows', 'Добавление подписки на компьютере.', '1. Скопируйте ссылку подписки.\n2. Откройте рекомендованный клиент.\n3. Добавьте подписку из буфера обмена.\n4. Обновите список серверов и включите системный прокси или TUN-режим.', 1, 30)
ON DUPLICATE KEY UPDATE updated_at = updated_at;

INSERT INTO subscription_template_sets (template_key,name,format,active_version,version_counter,revision,created_at,updated_at) VALUES
('mihomo-default','Mihomo default','mihomo',1,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
('singbox-default','Sing-box default','singbox',1,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
('xray-default','Xray default','xray',1,1,1,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)
ON DUPLICATE KEY UPDATE updated_at=updated_at;

INSERT INTO subscription_template_versions (id,template_key,version,config_json,created_by_admin_id,created_at) VALUES
('00000000-0000-4000-8000-000000000171','mihomo-default',1,'{"mixed_port":7890,"allow_lan":false,"mode":"rule","log_level":"info","proxy_group":"PROXY"}',NULL,CURRENT_TIMESTAMP),
('00000000-0000-4000-8000-000000000172','singbox-default',1,'{"listen":"127.0.0.1","listen_port":2080,"log_level":"warn","selector_tag":"proxy","route_final":"proxy"}',NULL,CURRENT_TIMESTAMP),
('00000000-0000-4000-8000-000000000173','xray-default',1,'{"socks_listen":"127.0.0.1","socks_port":10808,"loglevel":"warning","routing_domain_strategy":"AsIs"}',NULL,CURRENT_TIMESTAMP)
ON DUPLICATE KEY UPDATE created_at=created_at;

INSERT INTO subscription_response_rules (id,rule_key,name,priority,is_active,match_json,action_json,revision,created_by_admin_id,updated_by_admin_id,created_at,updated_at) VALUES
('00000000-0000-4000-8000-000000000181','explicit-mihomo','Explicit Mihomo format',10,1,'{"explicit_format":["mihomo"],"subscription_state":["active"]}','{"generator":"mihomo","template_key":"mihomo-default","headers":{"X-Subscription-Format":"mihomo"},"status":200}',1,NULL,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
('00000000-0000-4000-8000-000000000182','explicit-singbox','Explicit Sing-box format',11,1,'{"explicit_format":["singbox"],"subscription_state":["active"]}','{"generator":"singbox","template_key":"singbox-default","headers":{"X-Subscription-Format":"singbox"},"status":200}',1,NULL,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP),
('00000000-0000-4000-8000-000000000183','explicit-xray','Explicit Xray format',12,1,'{"explicit_format":["xray"],"subscription_state":["active"]}','{"generator":"xray","template_key":"xray-default","headers":{"X-Subscription-Format":"xray"},"status":200}',1,NULL,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)
ON DUPLICATE KEY UPDATE updated_at=updated_at;
