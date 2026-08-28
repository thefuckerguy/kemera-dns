<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;

final class UserService
{
    public function __construct(
        private readonly AutoDemoService $autoDemo = new AutoDemoService(),
        private readonly ProductEventService $productEvents = new ProductEventService(),
    )
    {
    }

    public function upsertTelegram(array $telegramUser): array
    {
        $telegramId = (int) ($telegramUser['id'] ?? 0);
        if ($telegramId < 1) {
            throw new RuntimeException('Некорректный Telegram ID');
        }
        $pdo = Database::connection();
        $sql = Database::isSqlite()
            ? 'INSERT INTO users (telegram_id, username, first_name, last_name, language_code, last_seen_at)
               VALUES (?, ?, ?, ?, ?, ?)
               ON CONFLICT(telegram_id) DO UPDATE SET username=excluded.username, first_name=excluded.first_name,
                 last_name=excluded.last_name, language_code=excluded.language_code, last_seen_at=excluded.last_seen_at'
            : 'INSERT INTO users (telegram_id, username, first_name, last_name, language_code, last_seen_at)
               VALUES (?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE username=VALUES(username), first_name=VALUES(first_name),
                 last_name=VALUES(last_name), language_code=VALUES(language_code), last_seen_at=VALUES(last_seen_at)';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $telegramId,
            $telegramUser['username'] ?? null,
            $telegramUser['first_name'] ?? null,
            $telegramUser['last_name'] ?? null,
            $telegramUser['language_code'] ?? null,
            Database::now(),
        ]);
        $user = $this->findByTelegramId($telegramId) ?? throw new RuntimeException('Пользователь не найден после сохранения');
        $this->productEvents->recordSafely(
            ProductEventTaxonomy::REGISTERED,
            (int) $user['id'],
            'user',
            (int) $user['id'],
            'telegram',
            [],
            (string) ($user['created_at'] ?? Database::now()),
        );
        return $user;
    }

    public function grantAutoDemoIfEnabled(array $user): ?array
    {
        return $this->autoDemo->grantIfEnabled($user);
    }

    public function findByTelegramId(int $telegramId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE telegram_id = ?');
        $stmt->execute([$telegramId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function setState(int $userId, ?string $state, array $data = []): void
    {
        $stmt = Database::connection()->prepare('UPDATE users SET bot_state = ?, bot_state_data = ? WHERE id = ?');
        $stmt->execute([$state, $state === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $userId]);
    }

    public function stateData(array $user): array
    {
        $data = json_decode((string) ($user['bot_state_data'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    public function setReceiptEmail(int $userId, string $email): void
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            throw new RuntimeException('Некорректный email для чека.');
        }
        $stmt = Database::connection()->prepare('UPDATE users SET receipt_email=?,bot_state=NULL,bot_state_data=NULL,updated_at=? WHERE id=?');
        $stmt->execute([$email, Database::now(), $userId]);
    }

    /** @deprecated Receipt addresses are not verified login identities. */
    public function setEmail(int $userId, string $email): void
    {
        $this->setReceiptEmail($userId, $email);
    }

    public static function receiptEmail(array $user): string
    {
        $receipt = mb_strtolower(trim((string) ($user['receipt_email'] ?? '')));
        if (filter_var($receipt, FILTER_VALIDATE_EMAIL)) {
            return $receipt;
        }
        $verified = mb_strtolower(trim((string) ($user['email'] ?? '')));
        return !empty($user['email_verified_at']) && filter_var($verified, FILTER_VALIDATE_EMAIL) ? $verified : '';
    }

    public function createTelegramLink(int $userId, ?int $expectedAuthEpoch = null): string
    {
        $botUsername = ltrim(trim((string) Config::get('telegram.username', '')), '@');
        if ($botUsername === '') {
            throw new RuntimeException('Telegram-бот ещё не настроен.');
        }
        $plain = Id::token(24);
        $hash = hash('sha256', $plain);
        Database::transaction(static function (PDO $pdo) use ($userId, $expectedAuthEpoch, $hash): void {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT u.telegram_id,u.auth_epoch,(SELECT COUNT(*) FROM email_accounts a WHERE a.user_id=u.id) email_account_count FROM users u WHERE u.id=?'
            ));
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                throw new RuntimeException('Пользователь не найден.');
            }
            if ($expectedAuthEpoch !== null && (int) $user['auth_epoch'] !== $expectedAuthEpoch) {
                throw new RuntimeException('Сессия изменилась. Войдите повторно.');
            }
            if ((int) $user['telegram_id'] > 0) {
                throw new RuntimeException('Telegram уже связан с профилем.');
            }
            if ((int) $user['email_account_count'] < 1) {
                throw new RuntimeException('Сначала подтвердите email и установите пароль.');
            }
            $pdo->prepare('DELETE FROM telegram_link_tokens WHERE user_id=? AND used_at IS NULL')->execute([$userId]);
            $pdo->prepare('INSERT INTO telegram_link_tokens (token_hash,user_id,auth_epoch,expires_at,created_at) VALUES (?,?,?,?,?)')
                ->execute([$hash, $userId, (int) $user['auth_epoch'], Database::after('+15 minutes'), Database::now()]);
        });
        return 'https://t.me/' . rawurlencode($botUsername) . '?start=link_' . rawurlencode($plain);
    }

    /** @return array<string,mixed> */
    public function consumeTelegramLink(string $plain, array $telegramUser): array
    {
        $telegramId = (int) ($telegramUser['id'] ?? 0);
        if ($telegramId < 1 || ($telegramUser['is_bot'] ?? false) === true) {
            throw new RuntimeException('Не удалось определить Telegram-аккаунт.');
        }
        $hash = hash('sha256', trim($plain));
        return Database::transaction(static function (PDO $pdo) use ($hash, $telegramId, $telegramUser): array {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT * FROM telegram_link_tokens WHERE token_hash=?'));
            $stmt->execute([$hash]);
            $token = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$token || $token['used_at'] !== null || strtotime((string) $token['expires_at']) < time()) {
                throw new RuntimeException('Ссылка привязки истекла или уже использована. Создайте новую в кабинете.');
            }
            $targetId = (int) $token['user_id'];
            $target = $pdo->prepare(Database::forUpdate('SELECT * FROM users WHERE id=?'));
            $target->execute([$targetId]);
            $profile = $target->fetch(PDO::FETCH_ASSOC);
            if (
                !$profile
                || (int) $profile['telegram_id'] > 0
                || (int) ($token['auth_epoch'] ?? -1) !== (int) ($profile['auth_epoch'] ?? -2)
            ) {
                throw new RuntimeException('Этот профиль уже связан с Telegram.');
            }
            $occupied = $pdo->prepare('SELECT id FROM users WHERE telegram_id=? AND id<>?');
            $occupied->execute([$telegramId, $targetId]);
            if ($occupied->fetchColumn()) {
                throw new RuntimeException('Этот Telegram уже связан с другим профилем. Обратитесь в поддержку для объединения аккаунтов.');
            }
            $pdo->prepare(
                'UPDATE users SET telegram_id=?,username=?,first_name=COALESCE(NULLIF(?,""),first_name),last_name=?,language_code=?,last_seen_at=?,updated_at=? WHERE id=?'
            )->execute([
                $telegramId,
                mb_substr(trim((string) ($telegramUser['username'] ?? '')), 0, 64) ?: null,
                mb_substr(trim((string) ($telegramUser['first_name'] ?? '')), 0, 120),
                mb_substr(trim((string) ($telegramUser['last_name'] ?? '')), 0, 120) ?: null,
                mb_substr(trim((string) ($telegramUser['language_code'] ?? '')), 0, 12) ?: null,
                Database::now(),
                Database::now(),
                $targetId,
            ]);
            $pdo->prepare('UPDATE telegram_link_tokens SET used_at=? WHERE token_hash=?')->execute([Database::now(), $hash]);
            $result = $pdo->prepare('SELECT * FROM users WHERE id=?');
            $result->execute([$targetId]);
            return $result->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Не удалось сохранить привязку Telegram.');
        });
    }

    public function createLoginLink(int $userId, ?int $expectedAuthEpoch = null): string
    {
        $plain = Id::token(32);
        $hash = hash('sha256', $plain);
        Database::transaction(static function (PDO $pdo) use ($userId, $expectedAuthEpoch, $hash): void {
            $stmt = $pdo->prepare(Database::forUpdate('SELECT auth_epoch,is_blocked FROM users WHERE id=?'));
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user || (int) $user['is_blocked'] === 1) {
                throw new RuntimeException('Пользователь недоступен.');
            }
            if ($expectedAuthEpoch !== null && (int) $user['auth_epoch'] !== $expectedAuthEpoch) {
                throw new RuntimeException('Сессия изменилась. Запросите новую ссылку.');
            }
            $pdo->prepare('INSERT INTO login_tokens (user_id,token_hash,auth_epoch,expires_at) VALUES (?,?,?,?)')
                ->execute([$userId, $hash, (int) $user['auth_epoch'], Database::after('+10 minutes')]);
        });
        return rtrim((string) Config::get('app.cabinet_url'), '/') . '/auth/tg/' . rawurlencode($plain);
    }

    /** @return array{display:string}|null */
    public function previewLoginToken(string $plain): ?array
    {
        $hash = hash('sha256', trim($plain));
        $stmt = Database::connection()->prepare(
            'SELECT t.auth_epoch token_epoch,t.expires_at,t.used_at,u.auth_epoch,u.telegram_id,u.username,u.first_name,u.is_blocked
             FROM login_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=?'
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            !$row
            || $row['used_at'] !== null
            || strtotime((string) $row['expires_at']) < time()
            || (int) $row['is_blocked'] === 1
            || (int) $row['token_epoch'] !== (int) $row['auth_epoch']
        ) {
            return null;
        }
        $username = trim((string) ($row['username'] ?? ''));
        if ($username !== '') {
            $display = '@' . mb_substr($username, 0, 1) . str_repeat('•', max(3, min(8, mb_strlen($username) - 1)));
        } else {
            $telegramId = (string) abs((int) $row['telegram_id']);
            $display = 'Telegram ••••' . substr($telegramId, -4);
        }
        return ['display' => $display];
    }

    public function consumeLoginToken(string $plain): ?int
    {
        $hash = hash('sha256', $plain);
        return Database::transaction(static function (PDO $pdo) use ($hash): ?int {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT t.*,u.auth_epoch user_auth_epoch,u.is_blocked FROM login_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=?'
            ));
            $stmt->execute([$hash]);
            $token = $stmt->fetch(PDO::FETCH_ASSOC);
            if (
                !$token
                || $token['used_at'] !== null
                || strtotime((string) $token['expires_at']) < time()
                || (int) $token['is_blocked'] === 1
                || (int) ($token['auth_epoch'] ?? -1) !== (int) ($token['user_auth_epoch'] ?? -2)
            ) {
                return null;
            }
            $updated = $pdo->prepare('UPDATE login_tokens SET used_at=? WHERE id=? AND used_at IS NULL');
            $updated->execute([Database::now(), $token['id']]);
            if ($updated->rowCount() !== 1) {
                return null;
            }
            return (int) $token['user_id'];
        });
    }
}
