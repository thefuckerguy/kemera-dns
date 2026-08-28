<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use InvalidArgumentException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;

final class TelegramUpdateClassifier
{
    /**
     * Returns only bounded, non-secret metadata that may be persisted.
     *
     * @return array{
     *   update_id:int,actor_type:string,actor_id:string,action_type:string,
     *   target_type:string,target_id:string,action_key:?string,is_callback:bool
     * }
     */
    public function classify(array $update): array
    {
        $updateId = $this->updateId($update['update_id'] ?? null);
        if (is_array($update['callback_query'] ?? null)) {
            return $this->callback($updateId, $update['callback_query']);
        }
        if (is_array($update['message'] ?? null)) {
            return $this->message($updateId, $update['message']);
        }
        if (is_array($update['my_chat_member'] ?? null)) {
            $actorId = $this->actorId($update['my_chat_member']['from']['id'] ?? null);
            return $this->context($updateId, $actorId, 'forum.detect', 'telegram_forum', 'configured', null, false);
        }

        return $this->context($updateId, 'unknown', 'update.ignored', 'telegram_update', (string) $updateId, null, false);
    }

    /** @return array<string,mixed> */
    private function callback(int $updateId, array $callback): array
    {
        $actorId = $this->actorId($callback['from']['id'] ?? null);
        $data = (string) ($callback['data'] ?? '');
        [$action, $targetType, $targetId] = $this->callbackAction($data, $actorId);
        $callbackId = trim((string) ($callback['id'] ?? ''));
        $fallback = implode('|', [
            $updateId,
            $actorId,
            (string) ($callback['message']['chat']['id'] ?? ''),
            (string) ($callback['message']['message_id'] ?? ''),
            hash('sha256', $data),
        ]);
        $keyMaterial = $callbackId !== '' ? $callbackId : $fallback;
        $applicationKey = (string) Config::get('app.key', '');
        $actionKey = 'callback:' . hash_hmac(
            'sha256',
            $keyMaterial,
            $applicationKey !== '' ? $applicationKey : 'vpn-cabinet-telegram-action',
        );

        return $this->context($updateId, $actorId, $action, $targetType, $targetId, $actionKey, true);
    }

    /** @return array<string,mixed> */
    private function message(int $updateId, array $message): array
    {
        $actorId = $this->actorId($message['from']['id'] ?? null);
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatType = (string) ($chat['type'] ?? '');
        $text = trim((string) ($message['text'] ?? $message['caption'] ?? ''));

        if ($chatType === 'private') {
            $state = $this->botState($actorId);
            if ($state === 'new_ticket') {
                return $this->context($updateId, $actorId, 'ticket.create', 'telegram_user', $actorId, null, false);
            }
            if ($state === 'awaiting_yookassa_email') {
                return $this->context($updateId, $actorId, 'payment.initiate', 'telegram_user', $actorId, null, false);
            }
            if (preg_match('/^\/start(?:@\w+)?\s+link_[A-Za-z0-9_-]{20,80}$/', $text) === 1) {
                return $this->context($updateId, $actorId, 'magic_link.consume', 'telegram_user', $actorId, null, false);
            }
            if ($text === '/password') {
                return $this->context($updateId, $actorId, 'magic_link.password_reset', 'telegram_user', $actorId, null, false);
            }
            return $this->context($updateId, $actorId, 'message.private', 'telegram_user', $actorId, null, false);
        }

        if ($chatType === 'supergroup' && isset($message['message_thread_id'])) {
            $action = preg_match('/^\/close(?:@\w+)?\b/i', $text) === 1
                ? 'support.close'
                : (preg_match('/^\/tpl(?:@\w+)?\b/i', $text) === 1 ? 'support.template' : 'support.reply');
            $target = mb_substr((string) ($chat['id'] ?? 'unknown') . ':' . (int) $message['message_thread_id'], 0, 64);
            return $this->context($updateId, $actorId, $action, 'telegram_forum_topic', $target, null, false);
        }

        return $this->context($updateId, $actorId, 'message.ignored', 'telegram_chat', 'unmanaged', null, false);
    }

    /** @return array{string,string,string} */
    private function callbackAction(string $data, string $actorId): array
    {
        if (preg_match('/^pay:[cybf]:(\d+)/', $data, $match) === 1) {
            return ['payment.initiate', 'plan', $match[1]];
        }
        if (preg_match('/^(?:renew:pay:[cyf]|upgrade:pay:[cy]|traffic:pay:[cy]|trafficreset:pay:[cy]):(\d+)/', $data, $match) === 1) {
            return ['payment.initiate', 'subscription', $match[1]];
        }
        if (in_array($data, ['web', 'password_reset'], true)) {
            return ['magic_link.create', 'telegram_user', $actorId];
        }
        if ($data === 'ticket:new') {
            return ['ticket.prepare', 'telegram_user', $actorId];
        }
        if (preg_match('/^ticket:close:(\d+)$/', $data, $match) === 1) {
            return ['ticket.close', 'ticket', $match[1]];
        }
        if (preg_match('/^device:delete:(\d+):(\d+)$/', $data, $match) === 1) {
            return ['device.delete', 'subscription', $match[1]];
        }
        if (preg_match('/^promo:(?:new|extend:\d+|code:)/i', $data) === 1) {
            return ['promo.redeem', 'telegram_user', $actorId];
        }
        if (preg_match('/^gate:/', $data) === 1) {
            return ['access_gate.answer', 'telegram_user', $actorId];
        }
        return ['callback.navigate', 'telegram_user', $actorId];
    }

    private function botState(string $actorId): string
    {
        if (preg_match('/^[1-9]\d{0,18}$/', $actorId) !== 1) {
            return '';
        }
        $stmt = Database::connection()->prepare('SELECT bot_state FROM users WHERE telegram_id=?');
        $stmt->execute([$actorId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    /** @return array<string,mixed> */
    private function context(
        int $updateId,
        string $actorId,
        string $action,
        string $targetType,
        string $targetId,
        ?string $actionKey,
        bool $callback,
    ): array {
        return [
            'update_id' => $updateId,
            'actor_type' => $actorId === 'unknown' ? 'unknown' : 'telegram_user',
            'actor_id' => mb_substr($actorId, 0, 32),
            'action_type' => mb_substr($action, 0, 64),
            'target_type' => mb_substr($targetType, 0, 32),
            'target_id' => mb_substr($targetId !== '' ? $targetId : 'none', 0, 64),
            'action_key' => $actionKey,
            'is_callback' => $callback,
        ];
    }

    private function actorId(mixed $value): string
    {
        $actorId = trim((string) $value);
        return preg_match('/^[1-9]\d{0,18}$/', $actorId) === 1 ? $actorId : 'unknown';
    }

    private function updateId(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        $string = trim((string) $value);
        if ($string === '' || preg_match('/^\d{1,19}$/', $string) !== 1) {
            throw new InvalidArgumentException('Telegram update_id отсутствует или некорректен.');
        }
        $validated = filter_var($string, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($validated === false) {
            throw new InvalidArgumentException('Telegram update_id выходит за допустимый диапазон.');
        }
        return (int) $validated;
    }
}
