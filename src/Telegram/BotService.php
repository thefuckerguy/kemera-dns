<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\SettingsService;
use Vpn\Cabinet\Core\StatusLabel;
use Vpn\Cabinet\Domain\TicketService;
use Vpn\Cabinet\Domain\UserService;
use Vpn\Cabinet\Domain\ReferralService;
use Vpn\Cabinet\Domain\PromoCodeService;
use Vpn\Cabinet\Domain\SupportFaqService;
use Vpn\Cabinet\Domain\BotMenuService;
use Vpn\Cabinet\Domain\BotTextService;
use Vpn\Cabinet\Domain\EmailAuthService;
use Vpn\Cabinet\Payment\PaymentService;
use Vpn\Cabinet\Payment\PlanPeriodService;
use Vpn\Cabinet\Payment\SubscriptionRenewalService;
use Vpn\Cabinet\Payment\DeviceUpgradeService;
use Vpn\Cabinet\Payment\TrafficAddonService;
use Vpn\Cabinet\Vpn\SubscriptionService;

final class BotService
{
    private readonly BotAccessGate $accessGate;
    private readonly SupportActorAuthorizer $supportActors;

    public function __construct(
        private readonly TelegramApi $telegram = new TelegramApi(),
        private readonly UserService $users = new UserService(),
        private readonly TicketService $tickets = new TicketService(),
        private readonly PaymentService $payments = new PaymentService(),
        private readonly SubscriptionService $subscriptionService = new SubscriptionService(),
        private readonly SettingsService $settings = new SettingsService(),
        private readonly ReferralService $referrals = new ReferralService(),
        private readonly PromoCodeService $promoCodes = new PromoCodeService(),
        private readonly SupportFaqService $faq = new SupportFaqService(),
        private readonly BotMenuService $botMenu = new BotMenuService(),
        private readonly BotTextService $botTexts = new BotTextService(),
        private readonly PlanPeriodService $planPeriods = new PlanPeriodService(),
        private readonly EmailAuthService $emailAuth = new EmailAuthService(),
        private readonly SubscriptionRenewalService $subscriptionRenewals = new SubscriptionRenewalService(),
        private readonly DeviceUpgradeService $deviceUpgrades = new DeviceUpgradeService(),
        private readonly TrafficAddonService $trafficAddons = new TrafficAddonService(),
        ?BotAccessGate $accessGate = null,
        ?SupportActorAuthorizer $supportActors = null,
    ) {
        $this->accessGate = $accessGate ?? new BotAccessGate($this->telegram, $this->botTexts);
        $this->supportActors = $supportActors ?? new SupportActorAuthorizer();
    }

    public function handle(array $update): void
    {
        if (is_array($update['my_chat_member'] ?? null)) {
            $this->handleChatMember($update['my_chat_member']);
            return;
        }
        if (is_array($update['callback_query'] ?? null)) {
            $this->handleCallback($update['callback_query']);
            return;
        }
        if (!is_array($update['message'] ?? null)) {
            return;
        }
        $message = $update['message'];
        $chat = $message['chat'] ?? [];
        if (($chat['type'] ?? '') === 'private') {
            $this->handlePrivateMessage($message);
            return;
        }
        $text = trim((string) ($message['text'] ?? ''));
        if (($chat['type'] ?? '') === 'supergroup' && ($chat['is_forum'] ?? false) === true && preg_match('/^\/forumid(?:@\w+)?\b/i', $text)) {
            $this->rememberSupportForum($chat, 'command');
            return;
        }
        $supportForumId = (string) Config::get('telegram.support_forum_id');
        if ($supportForumId !== '' && (string) ($chat['id'] ?? '') === $supportForumId && isset($message['message_thread_id'])) {
            $this->handleForumMessage($message);
        }
    }

    private function handleChatMember(array $membership): void
    {
        $chat = $membership['chat'] ?? [];
        $status = (string) ($membership['new_chat_member']['status'] ?? '');
        if (
            ($chat['type'] ?? '') !== 'supergroup'
            || ($chat['is_forum'] ?? false) !== true
            || !in_array($status, ['member', 'administrator'], true)
        ) {
            return;
        }
        $this->rememberSupportForum($chat, $status);
    }

    private function rememberSupportForum(array $chat, string $status): void
    {
        $chatId = (string) ($chat['id'] ?? '');
        if (preg_match('/^-100\d+$/', $chatId) !== 1) {
            return;
        }
        $title = mb_substr(trim((string) ($chat['title'] ?? 'Telegram-форум')), 0, 190);
        $stored = $this->settings->all();
        $shouldNotify = (string) ($stored['telegram.detected_support_forum_id'] ?? '') !== $chatId
            || (string) ($stored['telegram.detected_support_forum_status'] ?? '') !== $status;
        $this->settings->saveMany([
            'telegram.detected_support_forum_id' => $chatId,
            'telegram.detected_support_forum_title' => $title,
            'telegram.detected_support_forum_status' => $status,
            'telegram.detected_support_forum_at' => Database::now(),
        ]);
        if (!$shouldNotify) {
            return;
        }
        $adminUrl = rtrim((string) Config::get('app.admin_url'), '/') . '/admin/bot-settings';
        $this->telegram->sendMessage(
            $chatId,
            $this->t('forum_detected', ['title' => self::e($title), 'id' => self::e($chatId), 'url' => self::e($adminUrl)])
        );
    }

    private function handlePrivateMessage(array $message): void
    {
        $from = $message['from'] ?? [];
        if (($from['is_bot'] ?? false) === true) {
            return;
        }
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        if (preg_match('/^\/start(?:@\w+)?\s+link_([A-Za-z0-9_-]{20,80})$/', $text, $linkMatch) === 1) {
            try {
                $user = $this->users->consumeTelegramLink((string) $linkMatch[1], $from);
                $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('telegram_link_success'));
                if ($this->ensureAccess($user, null, true)) {
                    $this->sendMainMenu($user, true);
                }
            } catch (Throwable $exception) {
                $this->telegram->sendMessage((int) ($from['id'] ?? 0), $this->t('telegram_link_error', ['error' => self::e($exception->getMessage())]));
            }
            return;
        }
        $user = $this->users->upsertTelegram($from);
        if ((int) ($user['is_blocked'] ?? 0) === 1) {
            return;
        }
        if ($text === '/start' || str_starts_with($text, '/start ')) {
            $startParameter = trim(substr($text, strlen('/start')));
            if ($startParameter !== '') {
                $this->referrals->attribute((int) $user['id'], $startParameter);
            }
            $this->users->setState((int) $user['id'], null);
            if (!$this->ensureAccess($user, null, true)) {
                return;
            }
            $this->sendMainMenu($user, true);
            return;
        }
        if (!$this->ensureAccess($user)) {
            return;
        }
        if ($text === '/menu' || $text === '/cancel') {
            $this->users->setState((int) $user['id'], null);
            $this->sendMainMenu($user);
            return;
        }
        if ($text === '/password') {
            $this->sendPasswordReset($user);
            return;
        }

        $replyButton = $this->botMenu->findReplyByText($text);
        if ($replyButton !== null) {
            $this->users->setState((int) $user['id'], null);
            $this->executeMenuAction($user, (string) $replyButton['action_type'], (string) $replyButton['action_value']);
            return;
        }

        $state = (string) ($user['bot_state'] ?? '');
        if ($state === 'awaiting_referral_phone') {
            try {
                $contact = is_array($message['contact'] ?? null) ? $message['contact'] : null;
                if ($contact !== null && isset($contact['user_id']) && (int) $contact['user_id'] !== (int) $user['telegram_id']) {
                    throw new RuntimeException('Отправьте собственный номер телефона.');
                }
                $account = $this->referrals->savePayoutPhone(
                    (int) $user['id'],
                    $contact !== null ? (string) ($contact['phone_number'] ?? '') : $text,
                );
                $this->users->setState((int) $user['id'], null);
                $this->telegram->sendMessage(
                    (int) $user['telegram_id'],
                    $this->t('referral_phone_saved', ['phone' => self::e(ReferralService::maskPhone((string) $account['phone']))]),
                    ['remove_keyboard' => true],
                );
                $this->sendReferral($user);
            } catch (Throwable $exception) {
                $this->telegram->sendMessage((int) $user['telegram_id'], self::e($exception->getMessage()));
            }
            return;
        }
        if ($state === 'awaiting_referral_withdrawal') {
            try {
                $amountText = str_replace([' ', ','], ['', '.'], $text);
                if (!is_numeric($amountText)) {
                    throw new RuntimeException('Введите сумму цифрами, например 1500.');
                }
                $withdrawal = $this->referrals->requestWithdrawal((int) $user['id'], (float) $amountText);
                $this->users->setState((int) $user['id'], null);
                $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('referral_withdrawal_success', [
                    'amount' => self::money((float) $withdrawal['amount_rub']),
                    'phone' => self::e(ReferralService::maskPhone((string) $withdrawal['phone'])),
                ]));
                $this->sendReferral($user);
            } catch (Throwable $exception) {
                $this->telegram->sendMessage((int) $user['telegram_id'], self::e($exception->getMessage()));
            }
            return;
        }
        if ($state === 'awaiting_promo_code') {
            $this->handlePromoCode($user, $text);
            return;
        }
        if ($state === 'awaiting_yookassa_email') {
            if (!filter_var($text, FILTER_VALIDATE_EMAIL)) {
                $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('receipt_email_invalid'));
                return;
            }
            $data = $this->users->stateData($user);
            $this->users->setReceiptEmail((int) $user['id'], $text);
            $user['receipt_email'] = mb_strtolower($text);
            try {
                $kind = (string) ($data['kind'] ?? 'purchase');
                $order = match ($kind) {
                    'renewal' => $this->subscriptionRenewals->create($user, (int) ($data['subscription_id'] ?? 0), 'yookassa', (string) ($data['period_key'] ?? '')),
                    'device_upgrade' => $this->deviceUpgrades->create($user, (int) ($data['subscription_id'] ?? 0), (int) ($data['quantity'] ?? 1), 'yookassa'),
                    'traffic_addon' => $this->trafficAddons->create($user, (int) ($data['subscription_id'] ?? 0), TrafficAddonService::TRAFFIC, (int) ($data['quantity'] ?? 1), 'yookassa'),
                    'traffic_reset' => $this->trafficAddons->create($user, (int) ($data['subscription_id'] ?? 0), TrafficAddonService::RESET, 1, 'yookassa'),
                    default => $this->payments->createOrder($user, (int) ($data['plan_id'] ?? 0), 'yookassa', (string) ($data['period_key'] ?? '')),
                };
                $this->users->setState((int) $user['id'], null);
                $this->sendPayment($user, $order);
            } catch (Throwable $exception) {
                Logger::warning('YooKassa order creation failed after email input', [
                    'user_id' => $user['id'],
                    'type' => $exception::class,
                ]);
                $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('payment_failed'));
            }
            return;
        }
        if ($state === 'new_ticket') {
            $body = $text !== '' ? $text : '[Вложение]';
            $ticket = $this->tickets->create($user, $body, $message);
            $this->users->setState((int) $user['id'], 'reply_ticket', ['ticket_id' => (int) $ticket['id']]);
            $this->telegram->sendMessage(
                (int) $user['telegram_id'],
                $this->t('ticket_created', ['id' => self::e($ticket['public_id'])]),
                $this->openTicketMarkup($ticket),
            );
            return;
        }
        if ($state === 'reply_ticket') {
            $data = $this->users->stateData($user);
            $ticket = $this->tickets->find((int) ($data['ticket_id'] ?? 0));
            if ($ticket && (int) $ticket['user_id'] === (int) $user['id'] && $ticket['status'] !== 'closed') {
                $this->tickets->addUserMessage($ticket, $user, $text !== '' ? $text : '[Вложение]', $message);
                $this->telegram->sendMessage(
                    (int) $user['telegram_id'],
                    $this->t('ticket_message_added', ['id' => self::e($ticket['public_id'])]),
                    $this->openTicketMarkup($ticket),
                );
                return;
            }
            $this->users->setState((int) $user['id'], null);
        }

        $this->sendMainMenu($user);
    }

    private function handleCallback(array $callback): void
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $from = $callback['from'] ?? [];
        $user = $this->users->upsertTelegram($from);
        $data = (string) ($callback['data'] ?? '');
        $callbackMessage = $this->callbackMessageContext($callback, $user);
        if ((int) ($user['is_blocked'] ?? 0) === 1) {
            $this->telegram->answerCallback($callbackId, $this->t('blocked'));
            return;
        }
        try {
            if (preg_match('/^gate:captcha:([a-f0-9]{12}):([0-3])$/', $data, $match) === 1) {
                $result = $this->accessGate->answerCaptcha($user, $match[1], (int) $match[2], $callbackMessage);
                if ($result === 'passed' && $this->ensureAccess($user, $callbackMessage, true)) {
                    $this->sendMainMenu($user, true, $callbackMessage);
                }
                $this->telegram->answerCallback($callbackId, match ($result) {
                    'passed' => 'Проверка пройдена',
                    'wrong' => 'Неверный ответ',
                    'locked' => 'Слишком много попыток',
                    default => 'Задание устарело',
                });
                return;
            }
            if ($data === BotAccessGate::SUBSCRIPTION_CALLBACK) {
                $allowed = $this->ensureAccess($user, $callbackMessage, true);
                if ($allowed) {
                    $this->sendMainMenu($user, true, $callbackMessage);
                }
                $this->telegram->answerCallback($callbackId, $allowed ? 'Доступ открыт' : 'Завершите проверку');
                return;
            }
            if (!$this->ensureAccess($user, $callbackMessage)) {
                $this->telegram->answerCallback($callbackId, 'Сначала пройдите проверку');
                return;
            }
            if ($data === 'start') {
                $this->users->setState((int) $user['id'], null);
                $this->sendMainMenu($user, true, $callbackMessage);
            } elseif ($data === 'back' || $data === 'main') {
                $this->users->setState((int) $user['id'], null);
                $this->sendMainMenu($user, false, $callbackMessage);
            } elseif ($data === 'plans') {
                $this->sendPlans($user, $callbackMessage);
            } elseif (preg_match('/^plan:(\d+)$/', $data, $match)) {
                $this->sendPlan($user, (int) $match[1], $callbackMessage);
            } elseif (preg_match('/^buy:(\d+)(?::([a-zA-Z0-9-]{1,36}))?$/', $data, $match)) {
                $this->sendPaymentChoice($user, (int) $match[1], (string) ($match[2] ?? ''), $callbackMessage);
            } elseif (preg_match('/^pay:(c|y|b|f):(\d+)(?::([a-zA-Z0-9-]{1,36}))?$/', $data, $match)) {
                $provider = match ($match[1]) {
                    'c' => 'cryptopay',
                    'b' => 'referral_balance',
                    'f' => 'free',
                    default => 'yookassa',
                };
                $periodKey = (string) (($match[3] ?? '') === '0' ? '' : ($match[3] ?? ''));
                if ($provider === 'yookassa' && Config::get('yookassa.receipt_enabled', true) && UserService::receiptEmail($user) === '') {
                    $this->users->setState((int) $user['id'], 'awaiting_yookassa_email', ['kind' => 'purchase', 'plan_id' => (int) $match[2], 'period_key' => $periodKey]);
                    $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('receipt_email_prompt'));
                } else {
                    $order = $this->payments->createOrder($user, (int) $match[2], $provider, $periodKey);
                    if (in_array($provider, ['referral_balance', 'free'], true)) {
                        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t($provider === 'free' ? 'free_purchase_success' : 'balance_payment_success'));
                        $this->sendAccess($user);
                    } else {
                        $this->sendPayment($user, $order);
                    }
                }
            } elseif ($data === 'access') {
                $this->sendAccess($user);
            } elseif ($data === 'referral') {
                $this->sendReferral($user);
            } elseif ($data === 'referral:phone') {
                $this->startReferralPhone($user);
            } elseif ($data === 'referral:withdraw') {
                $this->startReferralWithdrawal($user);
            } elseif ($data === 'renew:list') {
                $this->sendRenewalList($user);
            } elseif (preg_match('/^renew:(\d+)$/', $data, $match)) {
                $this->sendRenewalChoice($user, (int) $match[1]);
            } elseif (preg_match('/^renew:pay:(c|y|f):(\d+):([a-zA-Z0-9-]{1,36})$/', $data, $match)) {
                $provider = match ($match[1]) {
                    'c' => 'cryptopay',
                    'f' => 'free',
                    default => 'yookassa',
                };
                $periodKey = $match[3] === '0' ? '' : $match[3];
                if ($provider === 'yookassa' && Config::get('yookassa.receipt_enabled', true) && UserService::receiptEmail($user) === '') {
                    $this->users->setState((int) $user['id'], 'awaiting_yookassa_email', ['kind' => 'renewal', 'subscription_id' => (int) $match[2], 'period_key' => $periodKey]);
                    $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('receipt_email_prompt'));
                } else {
                    $order = $this->subscriptionRenewals->create($user, (int) $match[2], $provider, $periodKey);
                    if ($provider === 'free') {
                        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('free_renewal_success'));
                        $this->sendAccess($user);
                    } else {
                        $this->sendPayment($user, $order);
                    }
                }
            } elseif (preg_match('/^upgrade:(\d+)$/', $data, $match)) {
                $this->sendDeviceUpgradeChoice($user, (int) $match[1]);
            } elseif (preg_match('/^upgrade:q:(\d+):(\d+)$/', $data, $match)) {
                $this->sendDeviceUpgradePaymentChoice($user, (int) $match[1], (int) $match[2]);
            } elseif (preg_match('/^upgrade:pay:(c|y):(\d+):(\d+)$/', $data, $match)) {
                $provider = $match[1] === 'c' ? 'cryptopay' : 'yookassa';
                if ($provider === 'yookassa' && Config::get('yookassa.receipt_enabled', true) && UserService::receiptEmail($user) === '') {
                    $this->users->setState((int) $user['id'], 'awaiting_yookassa_email', ['kind' => 'device_upgrade', 'subscription_id' => (int) $match[2], 'quantity' => (int) $match[3]]);
                    $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('receipt_email_prompt'));
                } else {
                    $this->sendPayment($user, $this->deviceUpgrades->create($user, (int) $match[2], (int) $match[3], $provider));
                }
            } elseif (preg_match('/^traffic:(\d+)$/', $data, $match)) {
                $this->sendTrafficChoice($user, (int) $match[1]);
            } elseif (preg_match('/^traffic:q:(\d+):(\d+)$/', $data, $match)) {
                $this->sendTrafficPaymentChoice($user, (int) $match[1], (int) $match[2]);
            } elseif (preg_match('/^traffic:pay:(c|y):(\d+):(\d+)$/', $data, $match)) {
                $provider = $match[1] === 'c' ? 'cryptopay' : 'yookassa';
                if ($provider === 'yookassa' && Config::get('yookassa.receipt_enabled', true) && UserService::receiptEmail($user) === '') {
                    $this->users->setState((int) $user['id'], 'awaiting_yookassa_email', ['kind' => 'traffic_addon', 'subscription_id' => (int) $match[2], 'quantity' => (int) $match[3]]);
                    $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('receipt_email_prompt'));
                } else {
                    $this->sendPayment($user, $this->trafficAddons->create($user, (int) $match[2], TrafficAddonService::TRAFFIC, (int) $match[3], $provider));
                }
            } elseif (preg_match('/^trafficreset:(\d+)$/', $data, $match)) {
                $this->sendTrafficResetPaymentChoice($user, (int) $match[1]);
            } elseif (preg_match('/^trafficreset:pay:(c|y):(\d+)$/', $data, $match)) {
                $provider = $match[1] === 'c' ? 'cryptopay' : 'yookassa';
                if ($provider === 'yookassa' && Config::get('yookassa.receipt_enabled', true) && UserService::receiptEmail($user) === '') {
                    $this->users->setState((int) $user['id'], 'awaiting_yookassa_email', ['kind' => 'traffic_reset', 'subscription_id' => (int) $match[2]]);
                    $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('receipt_email_prompt'));
                } else {
                    $this->sendPayment($user, $this->trafficAddons->create($user, (int) $match[2], TrafficAddonService::RESET, 1, $provider));
                }
            } elseif ($data === 'support') {
                $this->sendSupport($user);
            } elseif (preg_match('/^faqcat:([a-z0-9_-]{2,32})$/', $data, $match)) {
                $this->sendFaqCategory($user, $match[1]);
            } elseif (preg_match('/^faq:([a-z0-9_-]{2,32})$/', $data, $match)) {
                $this->sendFaqItem($user, $match[1]);
            } elseif ($data === 'promo') {
                $this->users->setState((int) $user['id'], 'awaiting_promo_code');
                $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('promo_prompt'));
            } elseif ($data === 'promo:new') {
                $this->redeemPromoChoice($user, 'new');
            } elseif (preg_match('/^promo:extend:(\d+)$/', $data, $match)) {
                $this->redeemPromoChoice($user, 'extend', (int) $match[1]);
            } elseif (preg_match('/^promo:code:([A-Z0-9_-]{4,32})$/i', $data, $match)) {
                $this->handlePromoCode($user, $match[1]);
            } elseif (preg_match('/^devices:(\d+)$/', $data, $match)) {
                $this->sendDevices($user, (int) $match[1]);
            } elseif (preg_match('/^device:delete:(\d+):(\d+)$/', $data, $match)) {
                $this->deleteDevice($user, (int) $match[1], (int) $match[2]);
            } elseif ($data === 'ticket:new') {
                $this->users->setState((int) $user['id'], 'new_ticket');
                $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('ticket_prompt'));
            } elseif (preg_match('/^ticket:(\d+)$/', $data, $match)) {
                $ticket = $this->tickets->find((int) $match[1]);
                if (!$ticket || (int) $ticket['user_id'] !== (int) $user['id']) {
                    throw new RuntimeException('Обращение не найдено');
                }
                if ($ticket['status'] === 'closed') {
                    $this->users->setState((int) $user['id'], null);
                    $closedText = $this->t('ticket_closed', ['id' => self::e($ticket['public_id'])]);
                    $this->telegram->sendMessage(
                        (int) $user['telegram_id'],
                        str_contains($closedText, '✅') ? $closedText : '✅ ' . $closedText,
                        $this->closedTicketMarkup(),
                    );
                } else {
                    $this->users->setState((int) $user['id'], 'reply_ticket', ['ticket_id' => (int) $ticket['id']]);
                    $this->telegram->sendMessage(
                        (int) $user['telegram_id'],
                        $this->t('ticket_reply_mode', ['id' => self::e($ticket['public_id'])]),
                        $this->openTicketMarkup($ticket),
                    );
                }
            } elseif (preg_match('/^ticket:close:(\d+)$/', $data, $match)) {
                $ticket = $this->tickets->find((int) $match[1]);
                if (!$ticket || (int) $ticket['user_id'] !== (int) $user['id']) {
                    throw new RuntimeException('Обращение не найдено');
                }
                if ($ticket['status'] === 'closed') {
                    throw new RuntimeException('Обращение уже закрыто');
                }
                $this->users->setState((int) $user['id'], null);
                $this->tickets->close($ticket);
            } elseif ($data === 'instructions') {
                $this->sendInstructions($user);
            } elseif (preg_match('/^instruction:(\d+)$/', $data, $match)) {
                $this->sendInstruction($user, (int) $match[1]);
            } elseif ($data === 'web') {
                $this->sendWebLink($user);
            } elseif ($data === 'password_reset') {
                $this->sendPasswordReset($user);
            } else {
                throw new RuntimeException('Команда устарела, откройте меню заново');
            }
            $this->telegram->answerCallback($callbackId);
        } catch (Throwable $exception) {
            $actionFamily = preg_replace('/[^a-z0-9_-]/i', '_', explode(':', $data, 2)[0] ?? '') ?: 'unknown';
            Logger::warning('Telegram callback failed', [
                'action_family' => mb_substr($actionFamily, 0, 32),
                'user_id' => $user['id'],
                'type' => $exception::class,
            ]);
            $this->telegram->answerCallback($callbackId, mb_substr($exception->getMessage(), 0, 180));
        }
    }

    private function handleForumMessage(array $message): void
    {
        if (($message['from']['is_bot'] ?? false) === true || isset($message['forum_topic_created'])) {
            return;
        }
        $forumChatId = trim((string) ($message['chat']['id'] ?? ''));
        $topicId = (int) ($message['message_thread_id'] ?? 0);
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        $action = $this->supportForumAction($text);
        $resolution = $this->tickets->resolveForumTopic($forumChatId, $topicId);
        $ticket = $resolution['ticket'];
        if ($resolution['state'] === TicketService::FORUM_RESOLUTION_MISSING) {
            return;
        }
        $decision = $this->supportActors->authorize($message['from']['id'] ?? null, $action);
        if ($resolution['state'] !== TicketService::FORUM_RESOLUTION_ACTIVE) {
            $this->supportActors->audit(
                $action,
                $decision,
                $ticket,
                $forumChatId,
                $topicId,
                'forum_mapping_' . $resolution['state'],
            );
            return;
        }
        if ($ticket === null) {
            return;
        }
        if ($ticket['status'] === 'closed') {
            $this->supportActors->audit($action, $decision, $ticket, $forumChatId, $topicId, 'ticket_closed');
            return;
        }
        if (!$decision['allowed']) {
            $this->supportActors->audit($action, $decision, $ticket, $forumChatId, $topicId);
            return;
        }
        $adminId = (int) ($decision['admin']['id'] ?? 0);
        $this->supportActors->audit($action, $decision, $ticket, $forumChatId, $topicId);
        if (preg_match('/^\/close(?:@\w+)?\b/i', $text)) {
            $this->tickets->close($ticket, $adminId);
            return;
        }
        if (preg_match('/^\/tpl(?:@\w+)?\s+([a-zA-Z0-9_-]+)$/i', $text, $match)) {
            $stmt = Database::connection()->prepare('SELECT body FROM reply_templates WHERE code=? AND is_active=1');
            $stmt->execute([$match[1]]);
            $template = $stmt->fetchColumn();
            if ($template === false) {
                $this->telegram->sendMessage($forumChatId, $this->t('forum_template_missing', ['code' => self::e($match[1])]), null, $topicId);
                return;
            }
            $this->tickets->addOperatorMessage($ticket, (string) $template, $adminId);
            return;
        }
        $this->tickets->addOperatorMessage($ticket, $text !== '' ? $text : '[Вложение]', $adminId, $message);
    }

    private function supportForumAction(string $text): SupportForumAction
    {
        if (preg_match('/^\/close(?:@\w+)?\b/i', $text) === 1) {
            return SupportForumAction::Close;
        }
        if (preg_match('/^\/tpl(?:@\w+)?\b/i', $text) === 1) {
            return SupportForumAction::Template;
        }
        return SupportForumAction::Reply;
    }

    private function sendMainMenu(array $user, bool $welcome = false, ?array $callbackMessage = null): void
    {
        $text = $welcome
            ? $this->t('welcome')
            : $this->t('main_menu');
        $markup = $this->botMenu->inlineMarkup() ?? [
            'inline_keyboard' => [
                [['text' => 'Тарифы и покупка', 'callback_data' => 'plans'], ['text' => 'Мой DNS', 'callback_data' => 'access']],
                [['text' => 'Промокод', 'callback_data' => 'promo'], ['text' => 'Инструкции', 'callback_data' => 'instructions']],
                [['text' => 'Поддержка', 'callback_data' => 'support'], ['text' => 'Реферальная программа', 'callback_data' => 'referral']],
                [['text' => 'Личный кабинет', 'callback_data' => 'web']],
            ],
        ];
        $this->showCallbackScreen($user, $text, $markup, $callbackMessage);
        $replyMarkup = $this->botMenu->replyMarkup();
        if ($replyMarkup !== null && $callbackMessage === null) {
            $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('reply_menu_hint'), $replyMarkup);
        }
    }

    private function ensureAccess(array $user, ?array $callbackMessage = null, bool $forceSubscriptionCheck = false): bool
    {
        if (!$this->accessGate->ensure($user, $callbackMessage, $forceSubscriptionCheck)) {
            return false;
        }
        $this->users->grantAutoDemoIfEnabled($user);
        return true;
    }

    private function sendPlans(array $user, ?array $callbackMessage = null): void
    {
        $plans = Database::connection()->query('SELECT * FROM plans WHERE is_active=1 ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC);
        if ($plans === []) {
            $this->showCallbackScreen($user, $this->t('plans_empty'), [
                'inline_keyboard' => [[['text' => $this->t('button_menu'), 'callback_data' => 'main']]],
            ], $callbackMessage);
            return;
        }
        $buttons = [];
        foreach ($plans as $plan) {
            $periods = $this->planPeriods->forPlan((int) $plan['id'], PlanPeriodService::PURCHASE);
            if ($periods === []) {
                $periods = [PlanPeriodService::fallback($plan, PlanPeriodService::PURCHASE)];
            }
            $buttons[] = [[
                'text' => $this->planButtonLabel($plan, $periods),
                'callback_data' => 'plan:' . (int) $plan['id'],
            ]];
        }
        $buttons[] = [[
            'text' => $this->t('button_open_catalog'),
            'url' => rtrim((string) Config::get('app.cabinet_url'), '/') . '/#plans',
        ]];
        $buttons[] = [['text' => $this->t('button_menu'), 'callback_data' => 'main']];
        $this->showCallbackScreen($user, $this->t('plans_intro'), ['inline_keyboard' => $buttons], $callbackMessage);
    }

    private function sendPlan(array $user, int $planId, ?array $callbackMessage = null): void
    {
        $stmt = Database::connection()->prepare('SELECT * FROM plans WHERE id=? AND is_active=1');
        $stmt->execute([$planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$plan) {
            throw new RuntimeException('Тариф не найден');
        }
        $periods = $this->planPeriods->forPlan($planId, PlanPeriodService::PURCHASE);
        if ($periods === []) {
            $periods = [PlanPeriodService::fallback($plan, PlanPeriodService::PURCHASE)];
        }
        $traffic = (int) $plan['traffic_gb'] > 0 ? $plan['traffic_gb'] . ' ГБ' : 'без ограничения';
        $keys = (int) $plan['show_keys'] === 1 ? 'отдельные ключи доступны' : 'защищенная подписка';
        $text = $this->t('plan_card', [
            'plan' => self::e($plan['name']),
            'description' => self::e($plan['description']),
            'devices' => (int) $plan['device_limit'],
            'traffic' => self::e($traffic),
            'keys' => self::e($keys),
        ]);
        $buttons = [];
        foreach ($periods as $period) {
            $prices = [];
            $isFree = (int) ($period['is_free'] ?? 0) === 1;
            if (!$isFree && (float) $period['price_rub'] > 0) {
                $prices[] = self::compactMoney((float) $period['price_rub']) . ' ₽';
            }
            if (!$isFree && (float) $period['price_crypto'] > 0) {
                $prices[] = rtrim(rtrim(number_format((float) $period['price_crypto'], 8, '.', ''), '0'), '.') . ' ' . $period['crypto_asset'];
            }
            $buttons[] = [[
                'text' => (int) $period['duration_days'] . ' дней · ' . ($isFree ? 'Бесплатно' : ($prices !== [] ? implode(' / ', $prices) : 'по промокоду')),
                'callback_data' => 'buy:' . $planId . ':' . ((string) $period['period_key'] !== '' ? $period['period_key'] : '0'),
            ]];
        }
        $buttons[] = [['text' => $this->t('button_back_plans'), 'callback_data' => 'plans']];
        $this->showCallbackScreen($user, $text, ['inline_keyboard' => $buttons], $callbackMessage);
    }

    private function sendPaymentChoice(array $user, int $planId, string $periodKey = '', ?array $callbackMessage = null): void
    {
        $stmt = Database::connection()->prepare('SELECT * FROM plans WHERE id=? AND is_active=1');
        $stmt->execute([$planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$plan) {
            throw new RuntimeException('Тариф не найден');
        }
        $period = $this->planPeriods->resolve($plan, PlanPeriodService::PURCHASE, $periodKey === '0' ? '' : $periodKey);
        $callbackPeriod = (string) $period['period_key'] !== '' ? (string) $period['period_key'] : '0';
        $buttons = [];
        $isFree = (int) ($period['is_free'] ?? 0) === 1;
        if ($isFree) {
            $buttons[] = [['text' => $this->t('button_connect_free'), 'callback_data' => 'pay:f:' . $planId . ':' . $callbackPeriod]];
        }
        if (!$isFree && (float) $period['price_rub'] > 0 && (string) Config::get('yookassa.shop_id') !== '' && (string) Config::get('yookassa.secret_key') !== '') {
            $buttons[] = [['text' => 'ЮKassa · ' . number_format((float) $period['price_rub'], 0, ',', ' ') . ' ₽', 'callback_data' => 'pay:y:' . $planId . ':' . $callbackPeriod]];
        }
        if (!$isFree && (float) $period['price_crypto'] > 0 && (string) Config::get('cryptopay.token') !== '') {
            $buttons[] = [['text' => 'Crypto Bot · ' . rtrim(rtrim(number_format((float) $period['price_crypto'], 8, '.', ''), '0'), '.') . ' ' . $period['crypto_asset'], 'callback_data' => 'pay:c:' . $planId . ':' . $callbackPeriod]];
        }
        if (!$isFree && (float) $period['price_rub'] > 0 && (bool) Config::get('referrals.enabled', true) && (bool) Config::get('referrals.balance_payments_enabled', true)) {
            $profile = $this->referrals->ensureProfile((int) $user['id']);
            if ((int) $profile['is_enabled'] === 1) {
                $balance = (float) $profile['balance_rub'];
                $buttons[] = [[
                    'text' => $this->t('button_pay_balance', ['balance' => self::money($balance)]),
                    'callback_data' => 'pay:b:' . $planId . ':' . $callbackPeriod,
                ]];
            }
        }
        $buttons[] = [['text' => $this->t('button_back_plan'), 'callback_data' => 'plan:' . $planId]];
        array_unshift($buttons, [['text' => $this->t('button_activate_promo'), 'callback_data' => 'promo']]);
        $this->showCallbackScreen(
            $user,
            $this->t('payment_choice', ['plan' => self::e($plan['name']), 'days' => (int) $period['duration_days']]),
            ['inline_keyboard' => $buttons],
            $callbackMessage,
        );
    }

    /** @param list<array<string,mixed>> $periods */
    private function planButtonLabel(array $plan, array $periods): string
    {
        if (array_filter($periods, static fn (array $period): bool => (int) ($period['is_free'] ?? 0) === 1) !== []) {
            return mb_substr(trim((string) $plan['name']), 0, 42) . ' · Бесплатно';
        }
        $rubPrices = array_values(array_filter(array_map(static fn (array $period): float => (float) ($period['price_rub'] ?? 0), $periods), static fn (float $price): bool => $price > 0));
        if ($rubPrices !== []) {
            $price = 'от ' . self::compactMoney(min($rubPrices)) . ' ₽';
        } else {
            $cryptoPeriods = array_values(array_filter($periods, static fn (array $period): bool => (float) ($period['price_crypto'] ?? 0) > 0));
            if ($cryptoPeriods !== []) {
                usort($cryptoPeriods, static fn (array $left, array $right): int => (float) $left['price_crypto'] <=> (float) $right['price_crypto']);
                $crypto = $cryptoPeriods[0];
                $price = 'от ' . rtrim(rtrim(number_format((float) $crypto['price_crypto'], 8, '.', ''), '0'), '.') . ' ' . (string) $crypto['crypto_asset'];
            } else {
                $price = 'по промокоду';
            }
        }
        return mb_substr(trim((string) $plan['name']), 0, 42) . ' · ' . $price;
    }

    /** @return array{chat_id:int|string,message_id:int}|null */
    private function callbackMessageContext(array $callback, array $user): ?array
    {
        $message = $callback['message'] ?? null;
        $chatId = is_array($message) ? ($message['chat']['id'] ?? null) : null;
        $messageId = is_array($message) ? (int) ($message['message_id'] ?? 0) : 0;
        if ($chatId === null || $messageId < 1 || (string) $chatId !== (string) $user['telegram_id']) {
            return null;
        }
        return ['chat_id' => $chatId, 'message_id' => $messageId];
    }

    private function showCallbackScreen(array $user, string $text, array $replyMarkup, ?array $callbackMessage): void
    {
        if ($callbackMessage !== null) {
            try {
                $this->telegram->editMessageText($callbackMessage['chat_id'], $callbackMessage['message_id'], $text, $replyMarkup);
                return;
            } catch (Throwable $exception) {
                if (str_contains(mb_strtolower($exception->getMessage()), 'message is not modified')) {
                    return;
                }
                Logger::warning('Telegram screen edit failed, sending a new message', [
                    'chat_id' => $callbackMessage['chat_id'],
                    'message_id' => $callbackMessage['message_id'],
                    'type' => $exception::class,
                ]);
            }
        }
        $this->telegram->sendMessage((int) $user['telegram_id'], $text, $replyMarkup);
    }

    private function sendPayment(array $user, array $order): void
    {
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('payment_created'), [
            'inline_keyboard' => [
                [['text' => $this->t('button_pay'), 'url' => (string) $order['payment_url']]],
                [['text' => $this->t('button_menu'), 'callback_data' => 'main']],
            ],
        ]);
    }

    private function sendAccess(array $user): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.*, p.name AS plan_name, p.is_active AS plan_is_active, sn.display_name AS subscription_name,
                    p.device_addon_enabled,p.device_price_rub,p.device_price_crypto,p.crypto_asset,
                    p.traffic_addon_enabled,p.traffic_package_gb,p.traffic_price_rub,p.traffic_price_crypto,
                    p.traffic_reset_enabled,p.traffic_reset_price_rub,p.traffic_reset_price_crypto
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             WHERE s.user_id=? ORDER BY s.id DESC LIMIT 10'
        );
        $stmt->execute([$user['id']]);
        $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($subscriptions === []) {
            $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('access_empty'), ['inline_keyboard' => [[['text' => $this->t('button_plans'), 'callback_data' => 'plans']]]]);
            return;
        }
        $showSubscriptionNumber = count($subscriptions) > 1;
        foreach ($subscriptions as $subscription) {
            $url = rtrim((string) Config::get('app.subscription_url'), '/') . '/s/' . $subscription['subscription_token'];
            $displayName = trim((string) ($subscription['subscription_name'] ?? '')) ?: (string) $subscription['plan_name'];
            if ($showSubscriptionNumber) {
                $displayName .= ' #' . (int) $subscription['id'];
            }
            $text = $this->t('access_card', [
                'name' => self::e($displayName),
                'status' => self::e(StatusLabel::get((string) $subscription['status'])),
                'expires' => date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])),
                'devices' => (int) $subscription['device_limit'],
                'url' => self::e($url),
            ]);
            if ((int) $subscription['show_keys'] === 1) {
                $text .= "\n\n" . $this->t('access_keys_note');
            }
            $usedDevices = $this->subscriptionService->deviceCount((int) $subscription['id']);
            $buttons = [[['text' => $this->t('button_open_subscription'), 'url' => $url . '/view']]];
            $subscriptionActions = [];
            if ((int) $subscription['plan_is_active'] === 1 && in_array((string) $subscription['status'], ['active', 'expired'], true)) {
                $subscriptionActions[] = ['text' => $this->t('button_renew'), 'callback_data' => 'renew:' . (int) $subscription['id']];
            }
            if (
                (string) $subscription['status'] === 'active'
                && (int) $subscription['device_addon_enabled'] === 1
                && ((float) $subscription['device_price_rub'] > 0 || (float) $subscription['device_price_crypto'] > 0)
            ) {
                $subscriptionActions[] = ['text' => $this->t('button_add_devices'), 'callback_data' => 'upgrade:' . (int) $subscription['id']];
            }
            if ((string) $subscription['status'] === 'active' && (int) $subscription['traffic_gb'] > 0 && (int) $subscription['traffic_addon_enabled'] === 1 && ((float) $subscription['traffic_price_rub'] > 0 || (float) $subscription['traffic_price_crypto'] > 0)) {
                $subscriptionActions[] = ['text' => 'Добавить трафик', 'callback_data' => 'traffic:' . (int) $subscription['id']];
            }
            if ((string) $subscription['status'] === 'active' && (int) $subscription['traffic_reset_enabled'] === 1 && ((float) $subscription['traffic_reset_price_rub'] > 0 || (float) $subscription['traffic_reset_price_crypto'] > 0)) {
                $subscriptionActions[] = ['text' => 'Сбросить трафик', 'callback_data' => 'trafficreset:' . (int) $subscription['id']];
            }
            if ($subscriptionActions !== []) {
                $buttons[] = $subscriptionActions;
            }
            $buttons[] = [['text' => $this->t('button_devices', ['used' => $usedDevices, 'limit' => (int) $subscription['device_limit']]), 'callback_data' => 'devices:' . (int) $subscription['id']]];
            $this->telegram->sendMessage((int) $user['telegram_id'], $text, ['inline_keyboard' => $buttons]);
        }
    }

    private function sendRenewalChoice(array $user, int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.id,s.plan_id,s.status,p.name,p.duration_days,p.price_rub,p.price_crypto,p.crypto_asset
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.id=? AND s.user_id=? AND p.is_active=1 AND s.status IN ("active","expired")'
        );
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Подписка недоступна для продления.');
        $periods = $this->planPeriods->forPlan((int) $subscription['plan_id'], PlanPeriodService::RENEWAL);
        if ($periods === []) {
            $periods = [PlanPeriodService::fallback($subscription, PlanPeriodService::RENEWAL)];
        }
        $buttons = [];
        foreach ($periods as $period) {
            $periodKey = (string) ($period['period_key'] ?: '0');
            $row = [];
            $isFree = (int) ($period['is_free'] ?? 0) === 1;
            if ($isFree) {
                $row[] = ['text' => $this->t('button_renew_free', ['days' => (int) $period['duration_days']]), 'callback_data' => 'renew:pay:f:' . $subscriptionId . ':' . $periodKey];
            }
            if (!$isFree && (float) $period['price_rub'] > 0 && (string) Config::get('yookassa.shop_id') !== '' && (string) Config::get('yookassa.secret_key') !== '') {
                $row[] = ['text' => (int) $period['duration_days'] . ' дн. · ' . self::money((float) $period['price_rub']) . ' ₽', 'callback_data' => 'renew:pay:y:' . $subscriptionId . ':' . $periodKey];
            }
            if (!$isFree && (float) $period['price_crypto'] > 0 && (string) Config::get('cryptopay.token') !== '') {
                $row[] = ['text' => (int) $period['duration_days'] . ' дн. · ' . rtrim(rtrim(number_format((float) $period['price_crypto'], 8, '.', ''), '0'), '.') . ' ' . $period['crypto_asset'], 'callback_data' => 'renew:pay:c:' . $subscriptionId . ':' . $periodKey];
            }
            if ($row !== []) {
                $buttons[] = $row;
            }
        }
        if ($buttons === []) {
            throw new RuntimeException('Для продления не настроены способы оплаты.');
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('renewal_choice', ['subscription' => self::e($subscription['name'])]), ['inline_keyboard' => $buttons]);
    }

    private function sendRenewalList(array $user): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.id,COALESCE(NULLIF(sn.display_name,""),p.name) display_name
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             WHERE s.user_id=? AND p.is_active=1 AND s.status IN ("active","expired")
             ORDER BY CASE WHEN s.status="active" AND s.expires_at>? THEN 0 ELSE 1 END,s.expires_at DESC,s.id DESC LIMIT 10'
        );
        $stmt->execute([(int) $user['id'], Database::now()]);
        $subscriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($subscriptions === []) {
            $this->telegram->sendMessage(
                (int) $user['telegram_id'],
                'У вас нет подписки, доступной для продления.',
                ['inline_keyboard' => [[['text' => $this->t('button_plans'), 'callback_data' => 'plans']]]],
            );
            return;
        }
        if (count($subscriptions) === 1) {
            $this->sendRenewalChoice($user, (int) $subscriptions[0]['id']);
            return;
        }
        $buttons = [];
        foreach ($subscriptions as $subscription) {
            $buttons[] = [[
                'text' => mb_substr((string) $subscription['display_name'] . ' #' . (int) $subscription['id'], 0, 64),
                'callback_data' => 'renew:' . (int) $subscription['id'],
            ]];
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], 'Выберите подписку для продления:', ['inline_keyboard' => $buttons]);
    }

    private function sendDeviceUpgradeChoice(array $user, int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.id,s.device_limit,p.name,p.device_addon_enabled FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             WHERE s.id=? AND s.user_id=? AND s.status="active" AND s.expires_at>?'
        );
        $stmt->execute([$subscriptionId, (int) $user['id'], Database::now()]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');
        if ((int) $subscription['device_addon_enabled'] !== 1) {
            throw new RuntimeException('Расширение устройств в этом тарифе выключено.');
        }
        $buttons = [];
        $remaining = max(0, 100 - (int) $subscription['device_limit']);
        foreach ([1, 2, 3, 5, 10] as $quantity) {
            if ($quantity > $remaining) {
                continue;
            }
            $buttons[] = [['text' => '+' . $quantity . ' устройств', 'callback_data' => 'upgrade:q:' . $subscriptionId . ':' . $quantity]];
        }
        if ($buttons === []) {
            throw new RuntimeException('Достигнут максимальный лимит устройств.');
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('device_upgrade_choice', [
            'subscription' => self::e($subscription['name']),
            'limit' => (int) $subscription['device_limit'],
        ]), ['inline_keyboard' => $buttons]);
    }

    private function sendDeviceUpgradePaymentChoice(array $user, int $subscriptionId, int $quantity): void
    {
        $quantity = max(1, min(50, $quantity));
        $buttons = [];
        $stmt = Database::connection()->prepare('SELECT p.device_price_rub,p.device_price_crypto,p.crypto_asset FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.id=? AND s.user_id=? AND s.status="active"');
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        $pricing = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');
        $rub = (float) $pricing['device_price_rub'];
        $crypto = (float) $pricing['device_price_crypto'];
        $asset = (string) $pricing['crypto_asset'];
        if ($rub > 0 && (string) Config::get('yookassa.shop_id') !== '' && (string) Config::get('yookassa.secret_key') !== '') {
            $buttons[] = [['text' => 'ЮKassa · ' . self::money($rub * $quantity) . ' ₽', 'callback_data' => 'upgrade:pay:y:' . $subscriptionId . ':' . $quantity]];
        }
        if ($crypto > 0 && (string) Config::get('cryptopay.token') !== '') {
            $buttons[] = [['text' => 'Crypto Bot · ' . rtrim(rtrim(number_format($crypto * $quantity, 8, '.', ''), '0'), '.') . ' ' . $asset, 'callback_data' => 'upgrade:pay:c:' . $subscriptionId . ':' . $quantity]];
        }
        if ($buttons === []) {
            throw new RuntimeException('Для расширения не настроены способы оплаты.');
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], 'Добавить <b>' . $quantity . '</b> устройств. Выберите способ оплаты:', ['inline_keyboard' => $buttons]);
    }

    private function sendTrafficChoice(array $user, int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare('SELECT s.traffic_gb,p.name,p.traffic_addon_enabled,p.traffic_package_gb FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.id=? AND s.user_id=? AND s.status="active" AND s.expires_at>?');
        $stmt->execute([$subscriptionId, (int) $user['id'], Database::now()]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');
        if ((int) $subscription['traffic_addon_enabled'] !== 1 || (int) $subscription['traffic_package_gb'] < 1 || (int) $subscription['traffic_gb'] < 1) {
            throw new RuntimeException('Покупка трафика для этой подписки недоступна.');
        }
        $buttons = [];
        foreach ([1, 2, 3, 5, 10] as $quantity) {
            $buttons[] = [['text' => '+' . ((int) $subscription['traffic_package_gb'] * $quantity) . ' ГБ', 'callback_data' => 'traffic:q:' . $subscriptionId . ':' . $quantity]];
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], '<b>Добавить трафик · ' . self::e($subscription['name']) . "</b>\nВ одном пакете: " . (int) $subscription['traffic_package_gb'] . ' ГБ.', ['inline_keyboard' => $buttons]);
    }

    private function sendTrafficPaymentChoice(array $user, int $subscriptionId, int $quantity): void
    {
        $quantity = max(1, min(100, $quantity));
        $stmt = Database::connection()->prepare('SELECT p.traffic_package_gb,p.traffic_price_rub,p.traffic_price_crypto,p.crypto_asset FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.id=? AND s.user_id=? AND s.status="active"');
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        $pricing = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');
        $buttons = [];
        if ((float) $pricing['traffic_price_rub'] > 0 && (string) Config::get('yookassa.shop_id') !== '' && (string) Config::get('yookassa.secret_key') !== '') {
            $buttons[] = [['text' => 'ЮKassa · ' . self::money((float) $pricing['traffic_price_rub'] * $quantity) . ' ₽', 'callback_data' => 'traffic:pay:y:' . $subscriptionId . ':' . $quantity]];
        }
        if ((float) $pricing['traffic_price_crypto'] > 0 && (string) Config::get('cryptopay.token') !== '') {
            $buttons[] = [['text' => 'Crypto Bot · ' . rtrim(rtrim(number_format((float) $pricing['traffic_price_crypto'] * $quantity, 8, '.', ''), '0'), '.') . ' ' . $pricing['crypto_asset'], 'callback_data' => 'traffic:pay:c:' . $subscriptionId . ':' . $quantity]];
        }
        if ($buttons === []) {
            throw new RuntimeException('Для покупки трафика не настроены способы оплаты.');
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], 'Добавить <b>' . ((int) $pricing['traffic_package_gb'] * $quantity) . ' ГБ</b>. Выберите способ оплаты:', ['inline_keyboard' => $buttons]);
    }

    private function sendTrafficResetPaymentChoice(array $user, int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare('SELECT s.traffic_gb,p.traffic_reset_enabled,p.traffic_reset_price_rub,p.traffic_reset_price_crypto,p.crypto_asset FROM subscriptions s JOIN plans p ON p.id=s.plan_id WHERE s.id=? AND s.user_id=? AND s.status="active"');
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        $pricing = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Активная подписка не найдена.');
        if ((int) $pricing['traffic_reset_enabled'] !== 1 || (int) $pricing['traffic_gb'] < 1) {
            throw new RuntimeException('Сброс трафика для этого тарифа выключен.');
        }
        $buttons = [];
        if ((float) $pricing['traffic_reset_price_rub'] > 0 && (string) Config::get('yookassa.shop_id') !== '' && (string) Config::get('yookassa.secret_key') !== '') {
            $buttons[] = [['text' => 'ЮKassa · ' . self::money((float) $pricing['traffic_reset_price_rub']) . ' ₽', 'callback_data' => 'trafficreset:pay:y:' . $subscriptionId]];
        }
        if ((float) $pricing['traffic_reset_price_crypto'] > 0 && (string) Config::get('cryptopay.token') !== '') {
            $buttons[] = [['text' => 'Crypto Bot · ' . rtrim(rtrim(number_format((float) $pricing['traffic_reset_price_crypto'], 8, '.', ''), '0'), '.') . ' ' . $pricing['crypto_asset'], 'callback_data' => 'trafficreset:pay:c:' . $subscriptionId]];
        }
        if ($buttons === []) {
            throw new RuntimeException('Для сброса трафика не настроены способы оплаты.');
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $this->telegram->sendMessage((int) $user['telegram_id'], "<b>Сброс трафика</b>\nПосле оплаты счётчики 3X‑UI будут обнулены.", ['inline_keyboard' => $buttons]);
    }

    private function redeemPromoChoice(array $user, string $action, ?int $subscriptionId = null): void
    {
        if ((string) ($user['bot_state'] ?? '') !== 'awaiting_promo_choice') {
            throw new RuntimeException('Сначала отправьте промокод заново.');
        }
        $state = $this->users->stateData($user);
        $code = trim((string) ($state['promo_code'] ?? ''));
        if ($code === '') {
            throw new RuntimeException('Промокод не найден в текущем действии.');
        }
        try {
            $subscription = $this->promoCodes->redeem($user, $code, $action, $subscriptionId);
            $this->sendPromoResult($user, $subscription);
        } catch (Throwable $exception) {
            $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('promo_error', ['error' => self::e($exception->getMessage())]));
        }
    }

    private function handlePromoCode(array $user, string $code): void
    {
        try {
            $offer = $this->promoCodes->preview($user, $code);
            if ($offer['subscriptions'] !== []) {
                $this->users->setState((int) $user['id'], 'awaiting_promo_choice', ['promo_code' => (string) $offer['code']]);
                $buttons = [];
                foreach ($offer['subscriptions'] as $subscription) {
                    $name = mb_substr((string) $subscription['display_name'] . ' #' . (int) $subscription['id'], 0, 34);
                    $buttons[] = [[
                        'text' => $this->t('button_promo_extend', ['subscription' => $name]),
                        'callback_data' => 'promo:extend:' . (int) $subscription['id'],
                    ]];
                }
                $buttons[] = [['text' => $this->t('button_promo_new'), 'callback_data' => 'promo:new']];
                $buttons[] = [['text' => $this->t('button_menu'), 'callback_data' => 'main']];
                $this->telegram->sendMessage(
                    (int) $user['telegram_id'],
                    $this->t('promo_choice', ['plan' => self::e($offer['plan_name']), 'days' => (int) $offer['duration_days']]),
                    ['inline_keyboard' => $buttons]
                );
                return;
            }
            $this->sendPromoResult($user, $this->promoCodes->redeem($user, $code));
        } catch (Throwable $exception) {
            $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('promo_error', ['error' => self::e($exception->getMessage())]));
        }
    }

    private function sendPromoResult(array $user, array $subscription): void
    {
        $this->users->setState((int) $user['id'], null);
        $text = ($subscription['promo_action'] ?? '') === 'extend'
            ? $this->t('promo_extended', [
                'subscription' => self::e(trim((string) ($subscription['display_name'] ?? '')) ?: (string) $subscription['plan_name']),
                'expires' => date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])),
            ])
            : $this->t('promo_success', [
                'plan' => self::e($subscription['plan_name']),
                'expires' => date('d.m.Y H:i', strtotime((string) $subscription['expires_at'])),
            ]);
        $this->telegram->sendMessage(
            (int) $user['telegram_id'],
            $text,
            ['inline_keyboard' => [[['text' => 'Мой DNS', 'callback_data' => 'access'], ['text' => $this->t('button_menu'), 'callback_data' => 'main']]]],
        );
    }

    private function sendDevices(array $user, int $subscriptionId): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT s.id,s.device_limit,p.name plan_name,COALESCE(NULLIF(sn.display_name,""),p.name) display_name,
                    (SELECT COUNT(*) FROM subscriptions sx WHERE sx.user_id=s.user_id) subscription_count
             FROM subscriptions s JOIN plans p ON p.id=s.plan_id
             LEFT JOIN subscription_names sn ON sn.subscription_id=s.id AND sn.user_id=s.user_id
             WHERE s.id=? AND s.user_id=?'
        );
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        $subscription = $stmt->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Подписка не найдена.');
        $devices = $this->subscriptionService->devices($subscriptionId);
        $displayName = (string) $subscription['display_name'] . ((int) $subscription['subscription_count'] > 1 ? ' #' . $subscriptionId : '');
        $buttons = [];
        foreach (array_slice($devices, 0, 20) as $device) {
            $buttons[] = [[
                'text' => $this->t('button_delete_device', ['device' => mb_substr((string) $device['display_name'] . ' ' . (string) $device['short_id'], 0, 32)]),
                'callback_data' => 'device:delete:' . $subscriptionId . ':' . (int) $device['id'],
            ]];
        }
        $buttons[] = [['text' => $this->t('button_back_access'), 'callback_data' => 'access']];
        $text = $devices === []
            ? $this->t('devices_empty', ['subscription' => self::e($displayName)])
            : $this->t('devices_intro', [
                'subscription' => self::e($displayName),
                'used' => count($devices),
                'limit' => (int) $subscription['device_limit'],
                'free' => max(0, (int) $subscription['device_limit'] - count($devices)),
            ]);
        $this->telegram->sendMessage((int) $user['telegram_id'], $text, ['inline_keyboard' => $buttons]);
    }

    private function deleteDevice(array $user, int $subscriptionId, int $deviceId): void
    {
        $stmt = Database::connection()->prepare('SELECT id FROM subscriptions WHERE id=? AND user_id=?');
        $stmt->execute([$subscriptionId, (int) $user['id']]);
        if (!$stmt->fetchColumn() || !$this->subscriptionService->removeDevice($subscriptionId, $deviceId)) {
            throw new RuntimeException('Устройство уже удалено или не найдено.');
        }
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('device_deleted'));
        $this->sendDevices($user, $subscriptionId);
    }

    private function sendReferral(array $user): void
    {
        if (!(bool) Config::get('referrals.enabled', true)) {
            throw new RuntimeException('Реферальная программа сейчас выключена.');
        }
        $profile = $this->referrals->ensureProfile((int) $user['id']);
        if ((int) $profile['is_enabled'] !== 1) {
            throw new RuntimeException('Реферальная программа недоступна для вашего аккаунта.');
        }
        $summary = $this->referrals->summary((int) $user['id']);
        $account = $this->referrals->payoutAccount((int) $user['id']);
        $minimum = max(1, (float) Config::get('referrals.minimum_withdrawal_rub', 500));
        $botUsername = ltrim((string) Config::get('telegram.username'), '@');
        $url = $botUsername !== ''
            ? 'https://t.me/' . $botUsername . '?start=ref_' . $profile['referral_code']
            : 'ref_' . $profile['referral_code'];
        $text = $this->t('referral_overview', [
            'percent' => self::money((float) $profile['commission_percent']),
            'attracted' => (int) $summary['attracted'],
            'paid' => (int) $summary['paid'],
            'earned' => self::money((float) $summary['earned']),
            'balance' => self::money((float) $profile['balance_rub']),
            'phone' => self::e($account ? ReferralService::maskPhone((string) $account['phone']) : 'не добавлен'),
            'minimum' => self::money($minimum),
            'url' => self::e($url),
        ]);
        $pending = array_values(array_filter(
            $this->referrals->withdrawals((int) $user['id'], 5),
            static fn (array $withdrawal): bool => (string) $withdrawal['status'] === 'pending',
        ));
        if ($pending !== []) {
            $text .= "\n\nЗаявка на вывод " . self::money((float) $pending[0]['amount_rub']) . ' ₽ ожидает обработки.';
        }
        $buttons = [[['text' => $this->t('button_referral_phone'), 'callback_data' => 'referral:phone']]];
        if (
            (bool) Config::get('referrals.withdrawals_enabled', true)
            && $account !== null
            && (float) $profile['balance_rub'] + 0.00001 >= $minimum
            && $pending === []
        ) {
            $buttons[] = [['text' => $this->t('button_referral_withdraw'), 'callback_data' => 'referral:withdraw']];
        }
        $buttons[] = [['text' => $this->t('button_menu'), 'callback_data' => 'main']];
        $this->telegram->sendMessage((int) $user['telegram_id'], $text, ['inline_keyboard' => $buttons]);
    }

    private function startReferralPhone(array $user): void
    {
        $this->users->setState((int) $user['id'], 'awaiting_referral_phone');
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('referral_phone_prompt'), [
            'keyboard' => [[['text' => 'Отправить мой номер', 'request_contact' => true]]],
            'resize_keyboard' => true,
            'one_time_keyboard' => true,
        ]);
    }

    private function startReferralWithdrawal(array $user): void
    {
        $profile = $this->referrals->ensureProfile((int) $user['id']);
        if ($this->referrals->payoutAccount((int) $user['id']) === null) {
            $this->startReferralPhone($user);
            return;
        }
        $minimum = max(1, (float) Config::get('referrals.minimum_withdrawal_rub', 500));
        if ((float) $profile['balance_rub'] + 0.00001 < $minimum) {
            throw new RuntimeException('Недостаточно средств для минимального вывода.');
        }
        $this->users->setState((int) $user['id'], 'awaiting_referral_withdrawal');
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('referral_withdrawal_prompt', [
            'balance' => self::money((float) $profile['balance_rub']),
            'minimum' => self::money($minimum),
        ]));
    }

    private function sendSupport(array $user): void
    {
        $stmt = Database::connection()->prepare('SELECT * FROM tickets WHERE user_id=? ORDER BY (status="closed"),last_message_at DESC LIMIT 8');
        $stmt->execute([$user['id']]);
        $buttons = [];
        foreach ($this->faq->categories(true) as $category) {
            $buttons[] = [['text' => '❓ ' . $category['title'], 'callback_data' => 'faqcat:' . $category['code']]];
        }
        $buttons[] = [['text' => $this->t('button_new_ticket'), 'callback_data' => 'ticket:new']];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ticket) {
            $closed = (string) $ticket['status'] === 'closed';
            $buttons[] = [[
                'text' => ($closed ? '✅ ' : '') . '#' . $ticket['public_id'] . ' · ' . mb_substr($ticket['subject'], 0, 30),
                'callback_data' => 'ticket:' . $ticket['id'],
            ]];
        }
        $buttons[] = [['text' => $this->t('button_menu'), 'callback_data' => 'main']];
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('support_intro'), ['inline_keyboard' => $buttons]);
    }

    /** @param array<string,mixed> $ticket */
    private function openTicketMarkup(array $ticket): array
    {
        return ['inline_keyboard' => [
            [['text' => $this->t('button_close_ticket'), 'callback_data' => 'ticket:close:' . (int) $ticket['id']]],
            [['text' => $this->t('button_back_support'), 'callback_data' => 'support']],
        ]];
    }

    private function closedTicketMarkup(): array
    {
        return ['inline_keyboard' => [
            [['text' => $this->t('button_new_ticket'), 'callback_data' => 'ticket:new']],
            [['text' => $this->t('button_back_support'), 'callback_data' => 'support']],
        ]];
    }

    private function sendFaqCategory(array $user, string $code): void
    {
        $items = $this->faq->items($code, true);
        if ($items === []) {
            throw new RuntimeException('В этом разделе пока нет ответов.');
        }
        $buttons = [];
        foreach ($items as $item) {
            $buttons[] = [['text' => $item['question'], 'callback_data' => 'faq:' . $item['code']]];
        }
        $buttons[] = [['text' => $this->t('button_back_support'), 'callback_data' => 'support']];
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('faq_category', ['title' => self::e($items[0]['category_title'])]), ['inline_keyboard' => $buttons]);
    }

    private function sendFaqItem(array $user, string $code): void
    {
        $item = $this->faq->item($code);
        if ($item === null) {
            throw new RuntimeException('Ответ не найден.');
        }
        $this->telegram->sendMessage(
            (int) $user['telegram_id'],
            $this->t('faq_item', ['question' => self::e($item['question']), 'answer' => self::e($item['answer'])]),
            ['inline_keyboard' => [[['text' => $this->t('button_other_questions'), 'callback_data' => 'faqcat:' . $item['category_code']], ['text' => $this->t('button_contact_support'), 'callback_data' => 'ticket:new']]]]
        );
    }

    private function executeMenuAction(array $user, string $type, string $value): void
    {
        if ($type === 'url') {
            $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('open_link'), ['inline_keyboard' => [[['text' => $this->t('button_go'), 'url' => $value]]]]);
            return;
        }
        if ($value === 'start') {
            $this->users->setState((int) $user['id'], null);
            $this->sendMainMenu($user, true);
        } elseif ($value === 'back' || $value === 'main') {
            $this->users->setState((int) $user['id'], null);
            $this->sendMainMenu($user);
        } elseif ($value === 'plans') {
            $this->sendPlans($user);
        } elseif ($value === 'access') {
            $this->sendAccess($user);
        } elseif ($value === 'referral') {
            $this->sendReferral($user);
        } elseif ($value === 'promo') {
            $this->startPromoInput($user);
        } elseif ($value === 'instructions') {
            $this->sendInstructions($user);
        } elseif ($value === 'support') {
            $this->sendSupport($user);
        } elseif ($value === 'web') {
            $this->sendWebLink($user);
        } elseif ($value === 'password_reset') {
            $this->sendPasswordReset($user);
        } else {
            throw new RuntimeException('Действие кнопки больше не поддерживается.');
        }
    }

    private function startPromoInput(array $user): void
    {
        $this->users->setState((int) $user['id'], 'awaiting_promo_code');
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('promo_prompt'));
    }

    private function sendInstructions(array $user): void
    {
        $rows = Database::connection()->query('SELECT id,title FROM instructions WHERE is_active=1 ORDER BY sort_order,id')->fetchAll(PDO::FETCH_ASSOC);
        $buttons = [];
        foreach ($rows as $row) {
            $buttons[] = [['text' => $row['title'], 'callback_data' => 'instruction:' . $row['id']]];
        }
        $buttons[] = [['text' => $this->t('button_menu'), 'callback_data' => 'main']];
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('instructions_intro'), ['inline_keyboard' => $buttons]);
    }

    private function sendInstruction(array $user, int $id): void
    {
        $stmt = Database::connection()->prepare('SELECT * FROM instructions WHERE id=? AND is_active=1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Инструкция не найдена');
        }
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('instruction_item', ['title' => self::e($row['title']), 'body' => self::e($row['body'])]), [
            'inline_keyboard' => [[['text' => $this->t('button_instruction_list'), 'callback_data' => 'instructions']]],
        ]);
    }

    private function sendWebLink(array $user): void
    {
        $url = $this->users->createLoginLink((int) $user['id'], (int) ($user['auth_epoch'] ?? 0));
        $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('cabinet_link'), [
            'inline_keyboard' => [
                [['text' => $this->t('button_open_cabinet'), 'url' => $url]],
                [['text' => $this->t('button_reset_password'), 'callback_data' => 'password_reset']],
            ],
        ]);
    }

    private function sendPasswordReset(array $user): void
    {
        if (!$this->emailAuth->beginTelegramPasswordResetForUser((int) $user['id'])) {
            $this->telegram->sendMessage((int) $user['telegram_id'], $this->t('password_reset_unavailable'), [
                'inline_keyboard' => [[['text' => $this->t('button_open_cabinet'), 'callback_data' => 'web']]],
            ]);
        }
    }

    private static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function money(float $value): string
    {
        return number_format($value, 2, ',', ' ');
    }

    private static function compactMoney(float $value): string
    {
        $decimals = abs($value - round($value)) < 0.00001 ? 0 : 2;
        return number_format($value, $decimals, ',', ' ');
    }

    private function t(string $key, array $variables = []): string
    {
        return $this->botTexts->render($key, $variables);
    }
}
