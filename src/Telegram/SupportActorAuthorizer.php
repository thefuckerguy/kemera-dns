<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Telegram;

use PDO;
use Vpn\Cabinet\Core\Auth;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Operations\CorrelationContext;

final class SupportActorAuthorizer
{
    public const REASON_ALLOWED = 'allowed';
    public const REASON_INVALID_ACTOR = 'invalid_actor';
    public const REASON_NOT_MAPPED = 'not_mapped';
    public const REASON_AMBIGUOUS_MAPPING = 'ambiguous_mapping';
    public const REASON_DISABLED = 'disabled';
    public const REASON_NO_SUPPORT_GRANT = 'no_support_grant';

    /** @return array{allowed:bool,telegram_id:string,admin:?array,reason:string} */
    public function authorize(mixed $telegramUserId, SupportForumAction $action): array
    {
        $telegramId = trim((string) $telegramUserId);
        if (preg_match('/^[1-9]\d{0,18}$/', $telegramId) !== 1) {
            return $this->decision(false, $telegramId !== '' ? $telegramId : 'unknown', null, self::REASON_INVALID_ACTOR);
        }

        $stmt = Database::connection()->prepare('SELECT * FROM admins WHERE telegram_id=? LIMIT 2');
        $stmt->execute([$telegramId]);
        $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($admins === []) {
            return $this->decision(false, $telegramId, null, self::REASON_NOT_MAPPED);
        }
        if (count($admins) !== 1) {
            return $this->decision(false, $telegramId, null, self::REASON_AMBIGUOUS_MAPPING);
        }

        $admin = $admins[0];
        if ((int) ($admin['is_active'] ?? 0) !== 1) {
            return $this->decision(false, $telegramId, $admin, self::REASON_DISABLED);
        }
        if (!Auth::canAdmin('support', $admin)) {
            return $this->decision(false, $telegramId, $admin, self::REASON_NO_SUPPORT_GRANT);
        }

        // Receiving a typed enum is the action allowlist. Unknown staff actions
        // cannot reach this authorization path.
        return $this->decision(true, $telegramId, $admin, self::REASON_ALLOWED);
    }

    /**
     * @param array{allowed:bool,telegram_id:string,admin:?array,reason:string} $decision
     * @param array<string,mixed>|null $ticket
     */
    public function audit(
        SupportForumAction $action,
        array $decision,
        ?array $ticket,
        string $forumChatId,
        int $forumTopicId,
        ?string $overrideReason = null,
    ): void {
        $allowed = $decision['allowed'] && $overrideReason === null;
        $context = [
            'telegram_actor_id' => $decision['telegram_id'],
            'forum_chat_id' => $forumChatId,
            'forum_topic_id' => $forumTopicId,
            'decision' => $allowed ? 'allowed' : 'denied',
            'reason' => $overrideReason ?? $decision['reason'],
        ];
        Database::connection()->prepare(
            'INSERT INTO audit_log (admin_id,user_id,action,entity_type,entity_id,context,ip_address,result,correlation_id)
             VALUES (?,?,?,?,?,?,NULL,?,?)'
        )->execute([
            isset($decision['admin']['id']) ? (int) $decision['admin']['id'] : null,
            isset($ticket['user_id']) ? (int) $ticket['user_id'] : null,
            'telegram.support.' . $action->value . '.' . ($allowed ? 'allowed' : 'denied'),
            isset($ticket['id']) ? 'ticket' : 'telegram_forum_topic',
            isset($ticket['id']) ? (string) $ticket['id'] : $forumChatId . ':' . $forumTopicId,
            json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $allowed ? 'success' : 'denied',
            CorrelationContext::ensure(),
        ]);
    }

    /** @return array{allowed:bool,telegram_id:string,admin:?array,reason:string} */
    private function decision(bool $allowed, string $telegramId, ?array $admin, string $reason): array
    {
        return [
            'allowed' => $allowed,
            'telegram_id' => $telegramId,
            'admin' => $admin,
            'reason' => $reason,
        ];
    }
}
