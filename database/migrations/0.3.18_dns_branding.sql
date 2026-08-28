UPDATE bot_menu_buttons
SET label = 'Мой DNS'
WHERE action_value = 'access' AND label = 'Мой VPN';

UPDATE instructions
SET body = REPLACE(REPLACE(body, 'Мой VPN', 'Мой DNS'), 'VPN-конфигурации', 'DNS-конфигурации')
WHERE slug IN ('android', 'ios');
