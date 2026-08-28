<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Domain;

use Closure;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Logger;
use Vpn\Cabinet\Core\MailService;
use Vpn\Cabinet\Product\ProductEventService;
use Vpn\Cabinet\Product\ProductEventTaxonomy;
use Vpn\Cabinet\Security\AuthRateLimiter;
use Vpn\Cabinet\Telegram\TelegramApi;

final class EmailAuthService
{
    public function __construct(
        private readonly MailService $mail = new MailService(),
        private readonly AutoDemoService $autoDemo = new AutoDemoService(),
        private readonly TelegramApi $telegram = new TelegramApi(),
        private readonly BotTextService $botTexts = new BotTextService(),
        private readonly AuthRateLimiter $limiter = new AuthRateLimiter(),
        private readonly ?Closure $mailSender = null,
        private readonly ProductEventService $productEvents = new ProductEventService(),
    ) {
    }

    public function beginRegistration(string $name, string $email, string $password, string $source = ''): void
    {
        $name = mb_substr(trim($name), 0, 120);
        $email = self::normalizeEmail($email);
        if (mb_strlen($name) < 2) {
            throw new InvalidArgumentException('Укажите имя.');
        }
        self::assertEmail($email);
        if (mb_strlen($password) < 10 || mb_strlen($password) > 200) {
            throw new InvalidArgumentException('Пароль должен содержать от 10 до 200 символов.');
        }
        $this->limiter->consume(AuthRateLimiter::REGISTRATION_OTP, $email, $source);

        $occupied = Database::connection()->prepare(
            'SELECT user_id FROM email_accounts WHERE email=?
             UNION ALL
             SELECT id FROM users WHERE LOWER(email)=? AND email_verified_at IS NOT NULL LIMIT 1'
        );
        $occupied->execute([$email, $email]);
        if ($occupied->fetchColumn()) {
            // Keep the public response generic while preserving roughly comparable password work.
            password_hash($password, PASSWORD_DEFAULT);
            return;
        }

        $code = (string) random_int(100000, 999999);
        $payload = json_encode([
            'name' => $name,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = $this->codeHash($email, $code, 'register');
        $previous = $this->replaceVerificationCode($email, 'register', null, $hash, $payload);
        try {
            $this->sendMail(
                $email,
                'Код подтверждения ' . (string) Config::get('app.name', 'DNS Cabinet'),
                "Ваш код подтверждения: {$code}\n\nКод действует 15 минут. Если вы не создавали аккаунт, просто игнорируйте письмо.",
            );
        } catch (Throwable $exception) {
            $this->restoreVerificationCode($email, 'register', $hash, $previous);
            throw $exception;
        }
    }

    public function verifyRegistration(string $email, string $code): int
    {
        $email = self::normalizeEmail($email);
        $code = trim($code);
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new RuntimeException('Неверный или истёкший код подтверждения.');
        }
        $userId = Database::transaction(function (PDO $pdo) use ($email, $code): int {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT * FROM email_verification_codes WHERE email=? AND purpose="register"'
            ));
            $stmt->execute([$email]);
            $verification = $stmt->fetch(PDO::FETCH_ASSOC);
            if (
                !$verification
                || strtotime((string) $verification['expires_at']) < time()
                || (int) $verification['attempts'] >= 5
            ) {
                throw new RuntimeException('Неверный или истёкший код подтверждения.');
            }
            if (!hash_equals((string) $verification['code_hash'], $this->codeHash($email, $code, 'register'))) {
                $pdo->prepare('UPDATE email_verification_codes SET attempts=attempts+1 WHERE email=? AND purpose="register"')
                    ->execute([$email]);
                return 0;
            }
            $occupied = $pdo->prepare(
                'SELECT user_id FROM email_accounts WHERE email=?
                 UNION ALL
                 SELECT id FROM users WHERE LOWER(email)=? AND email_verified_at IS NOT NULL LIMIT 1'
            );
            $occupied->execute([$email, $email]);
            if ($occupied->fetchColumn()) {
                throw new RuntimeException('Неверный или истёкший код подтверждения.');
            }
            $payload = json_decode((string) $verification['payload'], true);
            if (!is_array($payload) || !isset($payload['name'], $payload['password_hash'])) {
                throw new RuntimeException('Неверный или истёкший код подтверждения.');
            }
            $userId = 0;
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $syntheticTelegramId = -random_int(1000000000, 900000000000000);
                try {
                    $insert = $pdo->prepare(
                        'INSERT INTO users (telegram_id,first_name,email,email_verified_at,language_code,last_seen_at) VALUES (?,?,?,?,'
                        . '"ru",?)'
                    );
                    $insert->execute([
                        $syntheticTelegramId,
                        mb_substr((string) $payload['name'], 0, 120),
                        $email,
                        Database::now(),
                        Database::now(),
                    ]);
                    $userId = (int) $pdo->lastInsertId();
                    break;
                } catch (\PDOException $exception) {
                    if ((string) $exception->getCode() !== '23000') {
                        throw $exception;
                    }
                }
            }
            if ($userId < 1) {
                throw new RuntimeException('Не удалось создать пользователя.');
            }
            $pdo->prepare('INSERT INTO email_accounts (email,user_id,password_hash,verified_at) VALUES (?,?,?,?)')
                ->execute([$email, $userId, (string) $payload['password_hash'], Database::now()]);
            $pdo->prepare('DELETE FROM email_verification_codes WHERE email=? AND purpose="register"')->execute([$email]);
            return $userId;
        });
        if ($userId < 1) {
            throw new RuntimeException('Неверный или истёкший код подтверждения.');
        }
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id=?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            $createdAt = (string) ($user['created_at'] ?? Database::now());
            $verifiedAt = (string) ($user['email_verified_at'] ?? Database::now());
            $this->productEvents->recordSafely(
                ProductEventTaxonomy::REGISTERED,
                $userId,
                'user',
                $userId,
                'web',
                [],
                $createdAt,
            );
            $this->productEvents->recordSafely(
                ProductEventTaxonomy::EMAIL_VERIFIED,
                $userId,
                'user',
                $userId,
                'web',
                [],
                $verifiedAt,
            );
            $this->autoDemo->grantIfEnabled($user);
        }
        return $userId;
    }

    public function authenticate(string $email, string $password, string $source = ''): ?int
    {
        $email = self::normalizeEmail($email);
        $this->limiter->consume(AuthRateLimiter::LOGIN, $email, $source);
        $stmt = Database::connection()->prepare('SELECT user_id,password_hash FROM email_accounts WHERE email=?');
        $stmt->execute([$email]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account || !password_verify($password, (string) $account['password_hash'])) {
            usleep(500000);
            return null;
        }
        $this->limiter->clearIdentifier(AuthRateLimiter::LOGIN, $email);
        return (int) $account['user_id'];
    }

    public function reauthenticate(int $userId, string $password, string $source = ''): void
    {
        $stmt = Database::connection()->prepare('SELECT email,password_hash FROM email_accounts WHERE user_id=?');
        $stmt->execute([$userId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account) {
            throw new RuntimeException('Для этой учётной записи войдите повторно через связанный Telegram.');
        }
        $email = self::normalizeEmail((string) $account['email']);
        $this->limiter->consume(AuthRateLimiter::LOGIN, $email, $source);
        if (!password_verify($password, (string) $account['password_hash'])) {
            usleep(500000);
            throw new RuntimeException('Текущий пароль указан неверно.');
        }
        $this->limiter->clearIdentifier(AuthRateLimiter::LOGIN, $email);
    }

    public function beginPasswordReset(string $email, string $channel, string $source = ''): bool
    {
        $email = self::normalizeEmail($email);
        self::assertEmail($email);
        if (!in_array($channel, ['email', 'telegram'], true)) {
            throw new InvalidArgumentException('Выберите способ получения кода.');
        }
        $this->limiter->consume(AuthRateLimiter::PASSWORD_RESET_OTP, $email, $source);
        $stmt = Database::connection()->prepare(
            'SELECT a.email,a.user_id,u.telegram_id FROM email_accounts a JOIN users u ON u.id=a.user_id WHERE a.email=?'
        );
        $stmt->execute([$email]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account || ($channel === 'telegram' && (int) $account['telegram_id'] < 1)) {
            usleep(350000);
            return false;
        }
        $this->issuePasswordReset($account, $channel);
        return true;
    }

    public function beginTelegramPasswordResetForUser(int $userId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.email,a.user_id,u.telegram_id FROM email_accounts a JOIN users u ON u.id=a.user_id WHERE a.user_id=?'
        );
        $stmt->execute([$userId]);
        $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$account || (int) $account['telegram_id'] < 1) {
            return false;
        }
        $this->limiter->consume(
            AuthRateLimiter::PASSWORD_RESET_OTP,
            (string) $account['email'],
            'telegram:' . (string) $account['telegram_id'],
        );
        $this->issuePasswordReset($account, 'telegram');
        return true;
    }

    public function resetPassword(string $email, string $code, string $password): int
    {
        $email = self::normalizeEmail($email);
        $code = trim($code);
        self::assertEmail($email);
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new RuntimeException('Неверный или истёкший код восстановления.');
        }
        if (mb_strlen($password) < 10 || mb_strlen($password) > 200) {
            throw new InvalidArgumentException('Пароль должен содержать от 10 до 200 символов.');
        }
        $userId = Database::transaction(function (PDO $pdo) use ($email, $code, $password): int {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT * FROM email_verification_codes WHERE email=? AND purpose="password_reset"'
            ));
            $stmt->execute([$email]);
            $verification = $stmt->fetch(PDO::FETCH_ASSOC);
            if (
                !$verification
                || strtotime((string) $verification['expires_at']) < time()
                || (int) $verification['attempts'] >= 5
            ) {
                throw new RuntimeException('Неверный или истёкший код восстановления.');
            }
            if (!hash_equals((string) $verification['code_hash'], $this->codeHash($email, $code, 'password_reset'))) {
                $pdo->prepare('UPDATE email_verification_codes SET attempts=attempts+1 WHERE email=? AND purpose="password_reset"')
                    ->execute([$email]);
                return 0;
            }
            $userId = (int) ($verification['user_id'] ?? 0);
            $payload = json_decode((string) $verification['payload'], true);
            if ($userId < 1 && is_array($payload)) {
                $userId = (int) ($payload['user_id'] ?? 0);
            }
            $account = $pdo->prepare('SELECT user_id FROM email_accounts WHERE email=?');
            $account->execute([$email]);
            if ($userId < 1 || (int) ($account->fetchColumn() ?: 0) !== $userId) {
                throw new RuntimeException('Неверный или истёкший код восстановления.');
            }
            $pdo->prepare('UPDATE email_accounts SET password_hash=?,updated_at=? WHERE email=? AND user_id=?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), Database::now(), $email, $userId]);
            $pdo->prepare('UPDATE users SET auth_epoch=auth_epoch+1,updated_at=? WHERE id=?')
                ->execute([Database::now(), $userId]);
            self::revokeUserCapabilities($pdo, $userId);
            return $userId;
        });
        if ($userId < 1) {
            throw new RuntimeException('Неверный или истёкший код восстановления.');
        }
        return $userId;
    }

    public function accountForUser(int $userId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT email,user_id,verified_at,created_at,updated_at FROM email_accounts WHERE user_id=?');
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function beginEmailChange(
        int $userId,
        string $email,
        bool $recentlyReauthenticated = false,
        string $source = '',
    ): void {
        if (!$recentlyReauthenticated) {
            throw new RuntimeException('Для смены email подтвердите личность повторно.');
        }
        $email = self::normalizeEmail($email);
        self::assertEmail($email);
        $this->limiter->consume(AuthRateLimiter::EMAIL_CHANGE_OTP, $email, $source);
        $user = Database::connection()->prepare('SELECT id,email,email_verified_at FROM users WHERE id=?');
        $user->execute([$userId]);
        $profile = $user->fetch(PDO::FETCH_ASSOC);
        if (!$profile) {
            throw new RuntimeException('Пользователь не найден.');
        }
        if (self::normalizeEmail((string) ($profile['email'] ?? '')) === $email && !empty($profile['email_verified_at'])) {
            throw new RuntimeException('Этот email уже подтверждён в профиле.');
        }
        $occupied = Database::connection()->prepare(
            'SELECT user_id FROM email_accounts WHERE email=?
             UNION ALL
             SELECT id FROM users WHERE LOWER(email)=? AND email_verified_at IS NOT NULL AND id<>? LIMIT 1'
        );
        $occupied->execute([$email, $email, $userId]);
        $occupiedBy = (int) ($occupied->fetchColumn() ?: 0);
        if ($occupiedBy > 0 && $occupiedBy !== $userId) {
            throw new RuntimeException('Этот email нельзя использовать для аккаунта.');
        }
        $code = (string) random_int(100000, 999999);
        $payload = json_encode(['user_id' => $userId], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = $this->codeHash($email, $code, 'email_change');
        $previous = $this->replaceVerificationCode($email, 'email_change', $userId, $hash, $payload);
        try {
            $this->sendMail(
                $email,
                'Подтверждение email ' . (string) Config::get('app.name', 'DNS Cabinet'),
                "Код подтверждения email: {$code}\n\nКод действует 15 минут. Если вы не меняли email в личном кабинете, просто игнорируйте письмо.",
            );
        } catch (Throwable $exception) {
            $this->restoreVerificationCode($email, 'email_change', $hash, $previous);
            throw $exception;
        }
    }

    public function verifyEmailChange(
        int $userId,
        string $email,
        string $code,
        bool $recentlyReauthenticated = false,
    ): void {
        if (!$recentlyReauthenticated) {
            throw new RuntimeException('Для смены email подтвердите личность повторно.');
        }
        $email = self::normalizeEmail($email);
        $code = trim($code);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\d{6}$/', $code)) {
            throw new RuntimeException('Неверный или истёкший код подтверждения.');
        }
        $result = Database::transaction(function (PDO $pdo) use ($userId, $email, $code): ?array {
            $stmt = $pdo->prepare(Database::forUpdate(
                'SELECT * FROM email_verification_codes WHERE email=? AND purpose="email_change"'
            ));
            $stmt->execute([$email]);
            $verification = $stmt->fetch(PDO::FETCH_ASSOC);
            if (
                !$verification
                || strtotime((string) $verification['expires_at']) < time()
                || (int) $verification['attempts'] >= 5
                || (int) ($verification['user_id'] ?? 0) !== $userId
            ) {
                throw new RuntimeException('Неверный или истёкший код подтверждения.');
            }
            if (!hash_equals((string) $verification['code_hash'], $this->codeHash($email, $code, 'email_change'))) {
                $pdo->prepare('UPDATE email_verification_codes SET attempts=attempts+1 WHERE email=? AND purpose="email_change"')
                    ->execute([$email]);
                return null;
            }
            $occupied = $pdo->prepare(
                'SELECT user_id FROM email_accounts WHERE email=? AND user_id<>?
                 UNION ALL
                 SELECT id FROM users WHERE LOWER(email)=? AND email_verified_at IS NOT NULL AND id<>?
                 LIMIT 1'
            );
            $occupied->execute([$email, $userId, $email, $userId]);
            if ($occupied->fetchColumn()) {
                throw new RuntimeException('Этот email нельзя использовать для аккаунта.');
            }
            $account = $pdo->prepare('SELECT email FROM email_accounts WHERE user_id=?');
            $account->execute([$userId]);
            $oldEmail = (string) ($account->fetchColumn() ?: '');
            if ($oldEmail !== '') {
                $pdo->prepare('UPDATE email_accounts SET email=?,verified_at=?,updated_at=? WHERE user_id=?')
                    ->execute([$email, Database::now(), Database::now(), $userId]);
            }
            $pdo->prepare('UPDATE users SET email=?,email_verified_at=?,auth_epoch=auth_epoch+1,updated_at=? WHERE id=?')
                ->execute([$email, Database::now(), Database::now(), $userId]);
            self::revokeUserCapabilities($pdo, $userId);
            return ['old_email' => $oldEmail];
        });
        if ($result === null) {
            throw new RuntimeException('Неверный или истёкший код подтверждения.');
        }
        $oldEmail = (string) ($result['old_email'] ?? '');
        if ($oldEmail !== $email && filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                $this->sendMail(
                    $oldEmail,
                    'Email аккаунта изменён',
                    "Email для входа в кабинет изменён. Если это были не вы, немедленно обратитесь в поддержку.",
                );
            } catch (Throwable $exception) {
                Logger::warning('Could not send old-email security notification', ['type' => $exception::class]);
            }
        }
    }

    public function changePassword(int $userId, string $currentPassword, string $newPassword): bool
    {
        if (mb_strlen($newPassword) < 10 || mb_strlen($newPassword) > 200) {
            throw new InvalidArgumentException('Новый пароль должен содержать от 10 до 200 символов.');
        }
        return Database::transaction(function (PDO $pdo) use ($userId, $currentPassword, $newPassword): bool {
            $user = $pdo->prepare(Database::forUpdate('SELECT email,email_verified_at FROM users WHERE id=?'));
            $user->execute([$userId]);
            $profile = $user->fetch(PDO::FETCH_ASSOC);
            if (!$profile) {
                throw new RuntimeException('Пользователь не найден.');
            }
            $email = self::normalizeEmail((string) ($profile['email'] ?? ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || empty($profile['email_verified_at'])) {
                throw new RuntimeException('Сначала подтвердите email в профиле.');
            }
            $account = $pdo->prepare('SELECT email,password_hash FROM email_accounts WHERE user_id=?');
            $account->execute([$userId]);
            $existing = $account->fetch(PDO::FETCH_ASSOC);
            if ($existing && !password_verify($currentPassword, (string) $existing['password_hash'])) {
                throw new RuntimeException('Текущий пароль указан неверно.');
            }
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $created = false;
            if ($existing) {
                $pdo->prepare('UPDATE email_accounts SET email=?,password_hash=?,verified_at=?,updated_at=? WHERE user_id=?')
                    ->execute([$email, $hash, Database::now(), Database::now(), $userId]);
            } else {
                $occupied = $pdo->prepare(
                    'SELECT user_id FROM email_accounts WHERE email=? AND user_id<>?
                     UNION ALL
                     SELECT id FROM users WHERE LOWER(email)=? AND email_verified_at IS NOT NULL AND id<>?
                     LIMIT 1'
                );
                $occupied->execute([$email, $userId, $email, $userId]);
                if ($occupied->fetchColumn()) {
                    throw new RuntimeException('Этот email нельзя использовать для аккаунта.');
                }
                $pdo->prepare(
                    'INSERT INTO email_accounts (email,user_id,password_hash,verified_at,created_at,updated_at) VALUES (?,?,?,?,?,?)'
                )->execute([$email, $userId, $hash, Database::now(), Database::now(), Database::now()]);
                $created = true;
            }
            $pdo->prepare('UPDATE users SET auth_epoch=auth_epoch+1,updated_at=? WHERE id=?')
                ->execute([Database::now(), $userId]);
            self::revokeUserCapabilities($pdo, $userId);
            return $created;
        });
    }

    private function issuePasswordReset(array $account, string $channel): void
    {
        $email = self::normalizeEmail((string) $account['email']);
        $userId = (int) $account['user_id'];
        $code = (string) random_int(100000, 999999);
        $payload = json_encode(['user_id' => $userId, 'channel' => $channel], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = $this->codeHash($email, $code, 'password_reset');
        $previous = $this->replaceVerificationCode($email, 'password_reset', $userId, $hash, $payload);
        $resetUrl = rtrim((string) Config::get('app.cabinet_url'), '/') . '/password/reset';
        try {
            if ($channel === 'email') {
                $this->sendMail(
                    $email,
                    'Восстановление пароля ' . (string) Config::get('app.name', 'DNS Cabinet'),
                    "Код для восстановления пароля: {$code}\n\nКод действует 15 минут. Введите его на странице:\n{$resetUrl}\n\nЕсли вы не запрашивали восстановление, просто игнорируйте письмо.",
                );
            } else {
                $this->telegram->sendMessage(
                    (int) $account['telegram_id'],
                    $this->botTexts->render('password_reset_code', ['code' => $code]),
                    ['inline_keyboard' => [[['text' => $this->botTexts->render('button_open_password_reset'), 'url' => $resetUrl]]]],
                );
            }
        } catch (Throwable $exception) {
            $this->restoreVerificationCode($email, 'password_reset', $hash, $previous);
            throw $exception;
        }
    }

    /** @return array<string,mixed>|null */
    private function replaceVerificationCode(
        string $email,
        string $purpose,
        ?int $userId,
        string $hash,
        string $payload,
    ): ?array {
        return Database::transaction(static function (PDO $pdo) use ($email, $purpose, $userId, $hash, $payload): ?array {
            $select = $pdo->prepare(Database::forUpdate(
                'SELECT * FROM email_verification_codes WHERE email=? AND purpose=?'
            ));
            $select->execute([$email, $purpose]);
            $previous = $select->fetch(PDO::FETCH_ASSOC) ?: null;
            $sql = Database::isSqlite()
                ? 'INSERT INTO email_verification_codes (email,purpose,user_id,code_hash,payload,attempts,expires_at,created_at)
                   VALUES (?,?,?,?,?,0,?,?) ON CONFLICT(email,purpose) DO UPDATE SET
                   user_id=excluded.user_id,code_hash=excluded.code_hash,payload=excluded.payload,attempts=0,
                   expires_at=excluded.expires_at,created_at=excluded.created_at'
                : 'INSERT INTO email_verification_codes (email,purpose,user_id,code_hash,payload,attempts,expires_at,created_at)
                   VALUES (?,?,?,?,?,0,?,?) ON DUPLICATE KEY UPDATE
                   user_id=VALUES(user_id),code_hash=VALUES(code_hash),payload=VALUES(payload),attempts=0,
                   expires_at=VALUES(expires_at),created_at=VALUES(created_at)';
            $pdo->prepare($sql)->execute([
                $email,
                $purpose,
                $userId,
                $hash,
                $payload,
                Database::after('+15 minutes'),
                Database::now(),
            ]);
            return $previous;
        });
    }

    /** @param array<string,mixed>|null $previous */
    private function restoreVerificationCode(string $email, string $purpose, string $failedHash, ?array $previous): void
    {
        Database::transaction(static function (PDO $pdo) use ($email, $purpose, $failedHash, $previous): void {
            $delete = $pdo->prepare(
                'DELETE FROM email_verification_codes WHERE email=? AND purpose=? AND code_hash=?'
            );
            $delete->execute([$email, $purpose, $failedHash]);
            if ($delete->rowCount() !== 1 || $previous === null) {
                return;
            }
            $pdo->prepare(
                'INSERT INTO email_verification_codes
                 (email,purpose,user_id,code_hash,payload,attempts,expires_at,created_at) VALUES (?,?,?,?,?,?,?,?)'
            )->execute([
                $previous['email'],
                $previous['purpose'],
                $previous['user_id'] ?? null,
                $previous['code_hash'],
                $previous['payload'],
                (int) $previous['attempts'],
                $previous['expires_at'],
                $previous['created_at'],
            ]);
        });
    }

    private static function revokeUserCapabilities(PDO $pdo, int $userId): void
    {
        $pdo->prepare('DELETE FROM login_tokens WHERE user_id=?')->execute([$userId]);
        $pdo->prepare('DELETE FROM telegram_link_tokens WHERE user_id=?')->execute([$userId]);
        $pdo->prepare('DELETE FROM email_verification_codes WHERE user_id=?')->execute([$userId]);
    }

    private function sendMail(string $to, string $subject, string $body): void
    {
        if ($this->mailSender !== null) {
            ($this->mailSender)($to, $subject, $body);
            return;
        }
        $this->mail->send($to, $subject, $body);
    }

    private function codeHash(string $email, string $code, string $purpose): string
    {
        return hash_hmac('sha256', $email . '|' . $code . '|' . $purpose, (string) Config::get('app.key'));
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function assertEmail(string $email): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            throw new InvalidArgumentException('Укажите корректный email.');
        }
    }
}
