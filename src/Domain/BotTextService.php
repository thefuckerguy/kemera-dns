<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\Database;

final class BotTextService
{
    /** @var array<string,array{category:string,title:string,default:string,variables:list<string>}> */
    public const DEFINITIONS = [
        'welcome' => ['category' => 'Основное меню', 'title' => 'Приветствие /start', 'default' => '<b>Добро пожаловать!</b> Здесь можно купить DNS, управлять доступом и обратиться в поддержку.', 'variables' => []],
        'main_menu' => ['category' => 'Основное меню', 'title' => 'Заголовок главного меню', 'default' => '<b>Главное меню</b>', 'variables' => []],
        'reply_menu_hint' => ['category' => 'Основное меню', 'title' => 'Подсказка меню под полем ввода', 'default' => 'Быстрое меню доступно под полем ввода.', 'variables' => []],
        'blocked' => ['category' => 'Основное меню', 'title' => 'Доступ к боту ограничен', 'default' => 'Доступ к боту ограничен.', 'variables' => []],
        'gate_captcha' => ['category' => 'Защита от ботов', 'title' => 'CAPTCHA', 'default' => '<b>Проверка безопасности</b>\nРешите пример и нажмите на правильный ответ:\n\n<b>{question}</b>', 'variables' => ['question']],
        'gate_captcha_wrong' => ['category' => 'Защита от ботов', 'title' => 'Неверный ответ CAPTCHA', 'default' => 'Ответ неверный. Попробуйте ещё раз.', 'variables' => []],
        'gate_captcha_expired' => ['category' => 'Защита от ботов', 'title' => 'CAPTCHA устарела', 'default' => 'Предыдущее задание устарело. Вот новое:', 'variables' => []],
        'gate_captcha_locked' => ['category' => 'Защита от ботов', 'title' => 'Защита от перебора CAPTCHA', 'default' => 'Слишком много неверных ответов. Повторите через {minutes} мин.', 'variables' => ['minutes']],
        'gate_subscribe' => ['category' => 'Защита от ботов', 'title' => 'Обязательная подписка', 'default' => '<b>Подпишитесь на канал</b>\nДля доступа к боту нужно подписаться на все указанные каналы. После подписки нажмите «Проверить подписку».', 'variables' => []],
        'gate_subscription_error' => ['category' => 'Защита от ботов', 'title' => 'Ошибка проверки подписки', 'default' => 'Не удалось проверить подписку. Попробуйте ещё раз. Если ошибка повторяется, сообщите администратору.', 'variables' => []],
        'plans_empty' => ['category' => 'Тарифы и оплата', 'title' => 'Нет доступных тарифов', 'default' => 'Сейчас нет доступных тарифов.', 'variables' => []],
        'plans_intro' => ['category' => 'Тарифы и оплата', 'title' => 'Компактный список тарифов', 'default' => '<b>Выберите тариф</b>\nНажмите на тариф, чтобы посмотреть условия и выбрать срок.', 'variables' => []],
        'plan_card' => ['category' => 'Тарифы и оплата', 'title' => 'Карточка тарифа', 'default' => '<b>{plan}</b>\n{description}\n\nДо {devices} устройств\nТрафик: {traffic} · {keys}\n\nВыберите срок покупки:', 'variables' => ['plan', 'description', 'devices', 'traffic', 'keys']],
        'payment_choice' => ['category' => 'Тарифы и оплата', 'title' => 'Выбор способа оплаты', 'default' => '<b>Оплата тарифа «{plan}»</b>\nСрок: {days} дней. Выберите способ оплаты:', 'variables' => ['plan', 'days']],
        'payment_created' => ['category' => 'Тарифы и оплата', 'title' => 'Счёт создан', 'default' => '<b>Счет создан.</b> После оплаты доступ будет выдан автоматически.', 'variables' => []],
        'balance_payment_success' => ['category' => 'Тарифы и оплата', 'title' => 'Оплата с реферального баланса', 'default' => '<b>Тариф оплачен с реферального баланса.</b> DNS-доступ уже создаётся.', 'variables' => []],
        'free_purchase_success' => ['category' => 'Тарифы и оплата', 'title' => 'Бесплатное подключение', 'default' => '<b>Тариф подключён бесплатно.</b> DNS-доступ уже создаётся.', 'variables' => []],
        'receipt_email_prompt' => ['category' => 'Тарифы и оплата', 'title' => 'Запрос email для чека', 'default' => 'Пришлите email для кассового чека ЮKassa. Он сохранится только как адрес для чеков и не станет email для входа.', 'variables' => []],
        'receipt_email_invalid' => ['category' => 'Тарифы и оплата', 'title' => 'Некорректный email', 'default' => 'Пришлите корректный email — он нужен ЮKassa для отправки чека. Или отправьте /cancel.', 'variables' => []],
        'payment_failed' => ['category' => 'Тарифы и оплата', 'title' => 'Не удалось создать платёж', 'default' => 'Не удалось создать платеж. Повторите выбор тарифа или обратитесь в поддержку.', 'variables' => []],
        'promo_prompt' => ['category' => 'Промокоды', 'title' => 'Запрос промокода', 'default' => '<b>Отправьте промокод одним сообщением.</b> Для отмены — /cancel.', 'variables' => []],
        'promo_choice' => ['category' => 'Промокоды', 'title' => 'Выбор применения промокода', 'default' => '<b>Промокод подходит к тарифу «{plan}»</b>\nСрок: {days} дней. Продлите одну из существующих подписок или получите новую.', 'variables' => ['plan', 'days']],
        'promo_success' => ['category' => 'Промокоды', 'title' => 'Промокод активирован', 'default' => '<b>Промокод активирован.</b>\nТариф: {plan}\nДо: {expires}', 'variables' => ['plan', 'expires']],
        'promo_extended' => ['category' => 'Промокоды', 'title' => 'Подписка продлена промокодом', 'default' => '<b>Промокод активирован.</b>\nПодписка: {subscription}\nПродлена до: {expires}', 'variables' => ['subscription', 'expires']],
        'promo_error' => ['category' => 'Промокоды', 'title' => 'Ошибка промокода', 'default' => '{error}\n\nПроверьте код или отправьте /cancel.', 'variables' => ['error']],
        'access_empty' => ['category' => 'Доступ', 'title' => 'Нет активного доступа', 'default' => 'У вас пока нет DNS-доступа.', 'variables' => []],
        'access_card' => ['category' => 'Доступ', 'title' => 'Карточка подписки', 'default' => '<b>{name}</b>\nСтатус: {status}\nДо: {expires}\nУстройств: до {devices}\n\nСсылка подписки:\n<code>{url}</code>', 'variables' => ['name', 'status', 'expires', 'devices', 'url']],
        'access_keys_note' => ['category' => 'Доступ', 'title' => 'Доступны отдельные ключи', 'default' => '<b>Отдельные ключи доступны по ссылке ниже.</b>', 'variables' => []],
        'devices_intro' => ['category' => 'Доступ', 'title' => 'Список устройств', 'default' => '<b>Устройства · {subscription}</b>\nЗанято: {used} из {limit}\nСвободно: {free}\n\nНажмите на устройство, чтобы удалить его и освободить слот.', 'variables' => ['subscription', 'used', 'limit', 'free']],
        'devices_empty' => ['category' => 'Доступ', 'title' => 'Устройств нет', 'default' => '<b>Устройства · {subscription}</b>\nЗарегистрированных устройств пока нет. Они появятся после загрузки подписки приложением с поддержкой HWID.', 'variables' => ['subscription']],
        'device_deleted' => ['category' => 'Доступ', 'title' => 'Устройство удалено', 'default' => 'Устройство удалено. Слот снова свободен.', 'variables' => []],
        'renewal_choice' => ['category' => 'Доступ', 'title' => 'Выбор продления', 'default' => '<b>Продление · {subscription}</b>\nВыберите срок и способ оплаты.', 'variables' => ['subscription']],
        'free_renewal_success' => ['category' => 'Доступ', 'title' => 'Бесплатное продление', 'default' => '<b>Подписка бесплатно продлена.</b> Новый срок уже применён.', 'variables' => []],
        'device_upgrade_choice' => ['category' => 'Доступ', 'title' => 'Расширение лимита устройств', 'default' => '<b>Добавить устройства · {subscription}</b>\nТекущий лимит: {limit}. Выберите количество.', 'variables' => ['subscription', 'limit']],
        'access_ready' => ['category' => 'Доступ', 'title' => 'Доступ создан после оплаты', 'default' => '<b>DNS-доступ готов</b>\nТариф: {plan}\nДействует до: <b>{expires}</b>\nУстройств: до {devices}\n\nСсылка подписки:\n<code>{url}</code>', 'variables' => ['plan', 'expires', 'devices', 'url']],
        'referral_overview' => ['category' => 'Реферальная программа', 'title' => 'Реферальный баланс', 'default' => '<b>Реферальная программа</b>\n\nВознаграждение: {percent}%\nПриглашено: {attracted}\nСовершили покупку: {paid}\nЗаработано: {earned} ₽\nДоступно: <b>{balance} ₽</b>\nТелефон СБП: {phone}\nМинимальный вывод: {minimum} ₽\n\nВаша ссылка:\n<code>{url}</code>', 'variables' => ['percent', 'attracted', 'paid', 'earned', 'balance', 'phone', 'minimum', 'url']],
        'referral_phone_prompt' => ['category' => 'Реферальная программа', 'title' => 'Запрос телефона СБП', 'default' => '<b>Добавьте номер для вывода по СБП.</b>\nНажмите кнопку «Отправить мой номер» или пришлите российский номер сообщением. Для отмены — /cancel.', 'variables' => []],
        'referral_phone_saved' => ['category' => 'Реферальная программа', 'title' => 'Телефон СБП сохранён', 'default' => 'Номер {phone} сохранён для вывода по СБП.', 'variables' => ['phone']],
        'referral_withdrawal_prompt' => ['category' => 'Реферальная программа', 'title' => 'Запрос суммы вывода', 'default' => '<b>Введите сумму вывода в рублях.</b>\nДоступно: {balance} ₽\nМинимум: {minimum} ₽\nДля отмены — /cancel.', 'variables' => ['balance', 'minimum']],
        'referral_withdrawal_success' => ['category' => 'Реферальная программа', 'title' => 'Заявка на вывод создана', 'default' => '<b>Заявка на вывод создана.</b>\nСумма: {amount} ₽\nТелефон СБП: {phone}\nСтатус можно посмотреть в разделе реферальной программы.', 'variables' => ['amount', 'phone']],
        'referral_withdrawal_paid' => ['category' => 'Реферальная программа', 'title' => 'Вывод выполнен', 'default' => '<b>Вывод по СБП выполнен.</b>\nСумма: {amount} ₽.', 'variables' => ['amount']],
        'referral_withdrawal_rejected' => ['category' => 'Реферальная программа', 'title' => 'Вывод отклонён', 'default' => '<b>Заявка на вывод отклонена.</b>\nСумма {amount} ₽ возвращена на реферальный баланс.{comment}', 'variables' => ['amount', 'comment']],
        'support_intro' => ['category' => 'Поддержка', 'title' => 'Главная поддержки', 'default' => '<b>Техническая поддержка</b>\nВыберите готовый ответ или создайте обращение.', 'variables' => []],
        'ticket_prompt' => ['category' => 'Поддержка', 'title' => 'Запрос нового обращения', 'default' => '<b>Опишите вопрос одним сообщением.</b> Можно приложить скриншот или файл. Не отправляйте секретные ключи в открытом виде.', 'variables' => []],
        'ticket_created' => ['category' => 'Поддержка', 'title' => 'Обращение создано', 'default' => '<b>Обращение #{id} создано.</b> Ответ поддержки придет сюда. Вы можете дополнять обращение следующими сообщениями.', 'variables' => ['id']],
        'ticket_message_added' => ['category' => 'Поддержка', 'title' => 'Сообщение добавлено', 'default' => 'Сообщение добавлено в обращение #{id}.', 'variables' => ['id']],
        'ticket_reply_mode' => ['category' => 'Поддержка', 'title' => 'Режим ответа в обращение', 'default' => 'Теперь следующие сообщения попадут в обращение #{id}. Для выхода отправьте /cancel.', 'variables' => ['id']],
        'ticket_operator_reply' => ['category' => 'Поддержка', 'title' => 'Ответ оператора', 'default' => '<b>Поддержка #{id}</b>\n{message}', 'variables' => ['id', 'message']],
        'ticket_closed' => ['category' => 'Поддержка', 'title' => 'Обращение закрыто', 'default' => '✅ <b>Обращение #{id} закрыто.</b> Если вопрос появится снова, создайте новое обращение.', 'variables' => ['id']],
        'faq_category' => ['category' => 'Поддержка', 'title' => 'Заголовок категории вопросов', 'default' => '<b>{title}</b>', 'variables' => ['title']],
        'faq_item' => ['category' => 'Поддержка', 'title' => 'Ответ на вопрос', 'default' => '<b>{question}</b>\n\n{answer}', 'variables' => ['question', 'answer']],
        'instructions_intro' => ['category' => 'Инструкции и ссылки', 'title' => 'Список инструкций', 'default' => '<b>Готовые инструкции</b>', 'variables' => []],
        'instruction_item' => ['category' => 'Инструкции и ссылки', 'title' => 'Текст инструкции', 'default' => '<b>{title}</b>\n\n{body}', 'variables' => ['title', 'body']],
        'open_link' => ['category' => 'Инструкции и ссылки', 'title' => 'Открытие внешней ссылки', 'default' => 'Открыть ссылку:', 'variables' => []],
        'cabinet_link' => ['category' => 'Инструкции и ссылки', 'title' => 'Ссылка на кабинет', 'default' => 'Ссылка действует 10 минут и предназначена только для вас.', 'variables' => []],
        'password_reset_code' => ['category' => 'Безопасность', 'title' => 'Код восстановления пароля', 'default' => '<b>Восстановление пароля</b>\nКод: <code>{code}</code>\n\nКод действует 15 минут. Никому его не сообщайте.', 'variables' => ['code']],
        'password_reset_unavailable' => ['category' => 'Безопасность', 'title' => 'Email-вход не привязан', 'default' => 'К этому Telegram-аккаунту не привязан подтверждённый email-вход. Сначала войдите в кабинет через Telegram и зарегистрируйте email-аккаунт.', 'variables' => []],
        'telegram_link_success' => ['category' => 'Безопасность', 'title' => 'Telegram привязан к кабинету', 'default' => '<b>Telegram успешно связан с личным кабинетом.</b> Теперь сообщения, поддержка и восстановление пароля доступны в этом аккаунте.', 'variables' => []],
        'telegram_link_error' => ['category' => 'Безопасность', 'title' => 'Ошибка привязки Telegram', 'default' => '<b>Не удалось связать Telegram.</b> {error}', 'variables' => ['error']],
        'forum_detected' => ['category' => 'Служебные сообщения', 'title' => 'Форум поддержки обнаружен', 'default' => '<b>Форум поддержки обнаружен</b>\nНазвание: {title}\nID: <code>{id}</code>\n\nПодтвердите эту группу в настройках DNS Cabinet:\n{url}', 'variables' => ['title', 'id', 'url']],
        'forum_template_missing' => ['category' => 'Служебные сообщения', 'title' => 'Шаблон ответа не найден', 'default' => 'Шаблон <code>{code}</code> не найден.', 'variables' => ['code']],
        'forum_confirmed' => ['category' => 'Служебные сообщения', 'title' => 'Группа поддержки подтверждена', 'default' => '<b>Группа подтверждена.</b> Теперь здесь будут создаваться темы обращений техподдержки.', 'variables' => []],
        'button_menu' => ['category' => 'Кнопки действий', 'title' => 'В меню', 'default' => 'В меню', 'variables' => []],
        'button_plans' => ['category' => 'Кнопки действий', 'title' => 'Выбрать тариф', 'default' => 'Выбрать тариф', 'variables' => []],
        'button_activate_promo' => ['category' => 'Кнопки действий', 'title' => 'Активировать промокод', 'default' => 'Активировать промокод', 'variables' => []],
        'button_back_plans' => ['category' => 'Кнопки действий', 'title' => 'Назад к тарифам', 'default' => 'Назад к тарифам', 'variables' => []],
        'button_back_plan' => ['category' => 'Кнопки действий', 'title' => 'Назад к карточке тарифа', 'default' => 'Назад к тарифу', 'variables' => []],
        'button_open_catalog' => ['category' => 'Кнопки действий', 'title' => 'Открыть веб-каталог', 'default' => 'Открыть каталог', 'variables' => []],
        'button_pay' => ['category' => 'Кнопки действий', 'title' => 'Перейти к оплате', 'default' => 'Перейти к оплате', 'variables' => []],
        'button_connect_free' => ['category' => 'Кнопки действий', 'title' => 'Подключить бесплатно', 'default' => 'Подключить бесплатно', 'variables' => []],
        'button_open_subscription' => ['category' => 'Кнопки действий', 'title' => 'Открыть подписку', 'default' => 'Открыть подписку', 'variables' => []],
        'button_devices' => ['category' => 'Кнопки действий', 'title' => 'Устройства подписки', 'default' => 'Устройства {used}/{limit}', 'variables' => ['used', 'limit']],
        'button_renew' => ['category' => 'Кнопки действий', 'title' => 'Продлить подписку', 'default' => 'Продлить', 'variables' => []],
        'button_renew_free' => ['category' => 'Кнопки действий', 'title' => 'Продлить бесплатно', 'default' => 'Продлить бесплатно · {days} дн.', 'variables' => ['days']],
        'button_add_devices' => ['category' => 'Кнопки действий', 'title' => 'Расширить устройства', 'default' => 'Добавить устройства', 'variables' => []],
        'button_pay_balance' => ['category' => 'Кнопки действий', 'title' => 'Оплатить с реферального баланса', 'default' => 'Баланс · {balance} ₽', 'variables' => ['balance']],
        'button_referral_phone' => ['category' => 'Кнопки действий', 'title' => 'Добавить телефон СБП', 'default' => 'Добавить номер СБП', 'variables' => []],
        'button_referral_withdraw' => ['category' => 'Кнопки действий', 'title' => 'Запросить вывод', 'default' => 'Запросить вывод', 'variables' => []],
        'button_promo_extend' => ['category' => 'Кнопки действий', 'title' => 'Продлить подписку промокодом', 'default' => 'Продлить {subscription}', 'variables' => ['subscription']],
        'button_promo_new' => ['category' => 'Кнопки действий', 'title' => 'Новая подписка по промокоду', 'default' => 'Получить новую подписку', 'variables' => []],
        'button_delete_device' => ['category' => 'Кнопки действий', 'title' => 'Удалить устройство', 'default' => 'Удалить {device}', 'variables' => ['device']],
        'button_back_access' => ['category' => 'Кнопки действий', 'title' => 'Назад к подпискам', 'default' => 'Назад к подпискам', 'variables' => []],
        'button_open_subscription_page' => ['category' => 'Кнопки действий', 'title' => 'Открыть страницу подписки', 'default' => 'Открыть страницу подписки', 'variables' => []],
        'button_new_ticket' => ['category' => 'Кнопки действий', 'title' => 'Создать обращение', 'default' => 'Создать обращение', 'variables' => []],
        'button_close_ticket' => ['category' => 'Кнопки действий', 'title' => 'Закрыть тикет', 'default' => 'Закрыть тикет', 'variables' => []],
        'button_back_support' => ['category' => 'Кнопки действий', 'title' => 'Назад в поддержку', 'default' => 'Назад в поддержку', 'variables' => []],
        'button_other_questions' => ['category' => 'Кнопки действий', 'title' => 'Другие вопросы', 'default' => 'Другие вопросы', 'variables' => []],
        'button_contact_support' => ['category' => 'Кнопки действий', 'title' => 'Написать в поддержку', 'default' => 'Написать в поддержку', 'variables' => []],
        'button_go' => ['category' => 'Кнопки действий', 'title' => 'Перейти', 'default' => 'Перейти', 'variables' => []],
        'button_instruction_list' => ['category' => 'Кнопки действий', 'title' => 'К списку инструкций', 'default' => 'К списку', 'variables' => []],
        'button_open_cabinet' => ['category' => 'Кнопки действий', 'title' => 'Открыть личный кабинет', 'default' => 'Открыть личный кабинет', 'variables' => []],
        'button_reset_password' => ['category' => 'Кнопки действий', 'title' => 'Восстановить пароль', 'default' => 'Восстановить пароль', 'variables' => []],
        'button_open_password_reset' => ['category' => 'Кнопки действий', 'title' => 'Ввести код и новый пароль', 'default' => 'Ввести код и новый пароль', 'variables' => []],
        'button_join_channel' => ['category' => 'Кнопки действий', 'title' => 'Подписаться на канал', 'default' => 'Подписаться: {channel}', 'variables' => ['channel']],
        'button_check_subscription' => ['category' => 'Кнопки действий', 'title' => 'Проверить подписку', 'default' => 'Проверить подписку', 'variables' => []],
        'button_retry_captcha' => ['category' => 'Кнопки действий', 'title' => 'Повторить CAPTCHA', 'default' => 'Попробовать снова', 'variables' => []],
    ];

    /** @var array<string,string>|null */
    private ?array $values = null;

    /** @var array<string,bool>|null */
    private ?array $enabled = null;

    /** @return array<string,string> */
    public function values(): array
    {
        if ($this->values !== null) {
            return $this->values;
        }
        $values = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $values[$key] = self::normalizeLineBreaks($definition['default']);
        }
        $stmt = Database::connection()->prepare('SELECT setting_key,value_encrypted FROM system_settings WHERE setting_key LIKE ?');
        $stmt->execute(['telegram.text.%']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = substr((string) $row['setting_key'], strlen('telegram.text.'));
            if (!isset(self::DEFINITIONS[$key])) {
                continue;
            }
            $stored = Crypto::decrypt((string) $row['value_encrypted']);
            if ($stored !== null && trim($stored) !== '') {
                $values[$key] = self::normalizeLineBreaks($stored);
            }
        }
        return $this->values = $values;
    }

    public function render(string $key, array $variables = []): string
    {
        $text = $this->values()[$key] ?? throw new RuntimeException('Неизвестный текст бота: ' . $key);
        if (!$this->isEnabled($key)) {
            return '';
        }
        foreach ($variables as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    /** @return array<string,bool> */
    public function enabled(): array
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }
        $enabled = array_fill_keys(array_keys(self::DEFINITIONS), true);
        $stmt = Database::connection()->prepare('SELECT setting_key,value_encrypted FROM system_settings WHERE setting_key LIKE ?');
        $stmt->execute(['telegram.text_enabled.%']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = substr((string) $row['setting_key'], strlen('telegram.text_enabled.'));
            if (!isset(self::DEFINITIONS[$key]) || !self::canDisable($key)) {
                continue;
            }
            $enabled[$key] = Crypto::decrypt((string) $row['value_encrypted']) !== '0';
        }
        return $this->enabled = $enabled;
    }

    public function isEnabled(string $key): bool
    {
        return $this->enabled()[$key] ?? true;
    }

    public static function canDisable(string $key): bool
    {
        return isset(self::DEFINITIONS[$key])
            && !in_array(self::DEFINITIONS[$key]['category'], ['Кнопки действий', 'Защита от ботов'], true);
    }

    /** @param array<string,mixed> $texts @param array<string,mixed>|null $enabled */
    public function save(array $texts, ?array $enabled = null): void
    {
        $normalized = [];
        $normalizedEnabled = [];
        foreach (self::DEFINITIONS as $key => $definition) {
            $value = trim(self::normalizeLineBreaks((string) ($texts[$key] ?? '')));
            if ($value === '') {
                throw new RuntimeException('Заполните текст «' . $definition['title'] . '».');
            }
            if (mb_strlen($value) > 4000) {
                throw new RuntimeException('Текст «' . $definition['title'] . '» превышает 4000 символов.');
            }
            $normalized[$key] = $value;
            $normalizedEnabled[$key] = $enabled === null || !self::canDisable($key) || isset($enabled[$key]);
        }
        Database::transaction(static function (PDO $pdo) use ($normalized, $normalizedEnabled): void {
            $sql = Database::isSqlite()
                ? 'INSERT INTO system_settings (setting_key,value_encrypted,is_secret,updated_at) VALUES (?,?,0,?) ON CONFLICT(setting_key) DO UPDATE SET value_encrypted=excluded.value_encrypted,updated_at=excluded.updated_at'
                : 'INSERT INTO system_settings (setting_key,value_encrypted,is_secret,updated_at) VALUES (?,?,0,?) ON DUPLICATE KEY UPDATE value_encrypted=VALUES(value_encrypted),updated_at=VALUES(updated_at)';
            $stmt = $pdo->prepare($sql);
            foreach ($normalized as $key => $value) {
                $stmt->execute(['telegram.text.' . $key, Crypto::encrypt($value), Database::now()]);
                $stmt->execute(['telegram.text_enabled.' . $key, Crypto::encrypt($normalizedEnabled[$key] ? '1' : '0'), Database::now()]);
            }
        });
        $this->values = $normalized;
        $this->enabled = $normalizedEnabled;
    }

    private static function normalizeLineBreaks(string $text): string
    {
        $text = str_replace(["\\r\\n", "\\n", "\\r"], "\n", $text);
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
