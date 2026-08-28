<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Security;

use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Vpn\Cabinet\Core\Config;
use Vpn\Cabinet\Core\Crypto;
use Vpn\Cabinet\Core\Database;
use Vpn\Cabinet\Core\Id;

final class AdminMfaService
{
    private const RECOVERY_CODE_COUNT = 10;
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly ?Closure $clock = null,
        private readonly TotpAuthenticator $totp = new TotpAuthenticator(),
    ) {
    }

    public function isEnabled(int $adminId): bool
    {
        $stmt = $this->connection()->prepare(
            'SELECT 1 FROM admin_mfa_methods WHERE admin_id=? AND method_type="totp" AND status="active" LIMIT 1'
        );
        $stmt->execute([$adminId]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return array{secret:string,provisioning_uri:string,expires_at:string} */
    public function beginTotpSetup(int $adminId, string $issuer, string $account): array
    {
        $now = $this->now();
        $expiresAt = $this->at($now + max(300, (int) Config::get('security.admin_mfa_setup_seconds', 600)));
        $secret = $this->totp->generateSecret();
        $id = Id::uuid();
        $this->transaction(function (PDO $pdo) use ($adminId, $now, $expiresAt, $secret, $id): void {
            $pdo->prepare(
                'UPDATE admin_mfa_methods SET status="revoked",revoked_at=?
                 WHERE admin_id=? AND method_type="totp" AND status="pending"'
            )->execute([$this->at($now), $adminId]);
            $pdo->prepare(
                'INSERT INTO admin_mfa_methods
                 (id,admin_id,method_type,label,status,secret_ciphertext,setup_expires_at,created_at)
                 VALUES (?,? ,"totp","Authenticator app","pending",?,?,?)'
            )->execute([$id, $adminId, Crypto::encrypt($secret), $expiresAt, $this->at($now)]);
        });
        return [
            'secret' => $secret,
            'provisioning_uri' => $this->totp->provisioningUri($secret, trim($issuer) ?: 'VPN Cabinet', trim($account) ?: 'admin'),
            'expires_at' => $expiresAt,
        ];
    }

    /** @return array{secret:string,provisioning_uri:string,expires_at:string}|null */
    public function pendingTotpSetup(int $adminId, string $issuer, string $account): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT secret_ciphertext,setup_expires_at FROM admin_mfa_methods
             WHERE admin_id=? AND method_type="totp" AND status="pending" AND setup_expires_at>?
             ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute([$adminId, $this->at($this->now())]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $secret = (string) Crypto::decrypt((string) $row['secret_ciphertext']);
        return [
            'secret' => $secret,
            'provisioning_uri' => $this->totp->provisioningUri($secret, trim($issuer) ?: 'VPN Cabinet', trim($account) ?: 'admin'),
            'expires_at' => (string) $row['setup_expires_at'],
        ];
    }

    /** @return list<string> */
    public function confirmTotpSetup(int $adminId, string $code): array
    {
        $now = $this->now();
        $stmt = $this->connection()->prepare(
            'SELECT id,secret_ciphertext FROM admin_mfa_methods
             WHERE admin_id=? AND method_type="totp" AND status="pending" AND setup_expires_at>?
             ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute([$adminId, $this->at($now)]);
        $pending = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pending) {
            throw new RuntimeException('Настройка TOTP отсутствует или истекла.');
        }
        $secret = (string) Crypto::decrypt((string) $pending['secret_ciphertext']);
        $counter = $this->totp->matchingCounter($secret, $code, $now);
        if ($counter === null) {
            throw new RuntimeException('Неверный одноразовый код.');
        }

        return $this->transaction(function (PDO $pdo) use ($adminId, $pending, $counter, $now): array {
            $nowAt = $this->at($now);
            $activate = $pdo->prepare(
                'UPDATE admin_mfa_methods SET status="active",verified_at=?,last_used_counter=?,setup_expires_at=NULL
                 WHERE id=? AND admin_id=? AND status="pending" AND setup_expires_at>?'
            );
            $activate->execute([$nowAt, $counter, $pending['id'], $adminId, $nowAt]);
            if ($activate->rowCount() !== 1) {
                throw new RuntimeException('Настройка TOTP уже завершена или отозвана.');
            }
            $pdo->prepare(
                'UPDATE admin_mfa_methods SET status="revoked",revoked_at=?
                 WHERE admin_id=? AND method_type="totp" AND status="active" AND id<>?'
            )->execute([$nowAt, $adminId, $pending['id']]);
            $pdo->prepare('UPDATE admins SET auth_epoch=auth_epoch+1 WHERE id=?')->execute([$adminId]);
            return $this->replaceRecoveryCodes($pdo, $adminId, $now);
        });
    }

    /**
     * Consumes either a monotonically newer TOTP counter or one recovery code.
     *
     * @return 'totp'|'recovery'
     */
    public function verifySecondFactor(int $adminId, string $code): string
    {
        $row = $this->activeTotp($adminId);
        if ($row === null) {
            throw new RuntimeException('Двухфакторная аутентификация не настроена.');
        }
        $now = $this->now();
        $secret = (string) Crypto::decrypt((string) $row['secret_ciphertext']);
        $counter = $this->totp->matchingCounter($secret, $code, $now);
        if ($counter !== null) {
            $stmt = $this->connection()->prepare(
                'UPDATE admin_mfa_methods SET last_used_counter=?
                 WHERE id=? AND admin_id=? AND status="active"
                   AND (last_used_counter IS NULL OR last_used_counter<?)'
            );
            $stmt->execute([$counter, $row['id'], $adminId, $counter]);
            if ($stmt->rowCount() === 1) {
                return 'totp';
            }
            throw new RuntimeException('Одноразовый код уже использован.');
        }

        if ($this->consumeRecoveryCode($adminId, $code, $now)) {
            return 'recovery';
        }
        throw new RuntimeException('Неверный одноразовый или recovery-код.');
    }

    /** @return 'password'|'totp'|'recovery' */
    public function verifyStepUp(array $admin, string $password, string $secondFactorCode): string
    {
        if (!password_verify($password, (string) ($admin['password_hash'] ?? ''))) {
            throw new RuntimeException('Не удалось подтвердить личность.');
        }
        if (!$this->isEnabled((int) $admin['id'])) {
            return 'password';
        }
        return $this->verifySecondFactor((int) $admin['id'], $secondFactorCode);
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(int $adminId): array
    {
        if (!$this->isEnabled($adminId)) {
            throw new RuntimeException('Сначала включите TOTP.');
        }
        return $this->transaction(fn (PDO $pdo): array => $this->replaceRecoveryCodes($pdo, $adminId, $this->now()));
    }

    public function disable(int $adminId): void
    {
        $now = $this->now();
        $this->transaction(function (PDO $pdo) use ($adminId, $now): void {
            $nowAt = $this->at($now);
            $pdo->prepare(
                'UPDATE admin_mfa_methods SET status="revoked",revoked_at=?
                 WHERE admin_id=? AND status IN ("pending","active")'
            )->execute([$nowAt, $adminId]);
            $pdo->prepare(
                'UPDATE admin_recovery_codes SET revoked_at=?
                 WHERE admin_id=? AND used_at IS NULL AND revoked_at IS NULL'
            )->execute([$nowAt, $adminId]);
            $pdo->prepare('UPDATE admins SET auth_epoch=auth_epoch+1 WHERE id=?')->execute([$adminId]);
        });
    }

    /** @return array{available:int,used:int} */
    public function recoverySummary(int $adminId): array
    {
        $stmt = $this->connection()->prepare(
            'SELECT
               SUM(CASE WHEN used_at IS NULL AND revoked_at IS NULL THEN 1 ELSE 0 END) available,
               SUM(CASE WHEN used_at IS NOT NULL THEN 1 ELSE 0 END) used_count
             FROM admin_recovery_codes WHERE admin_id=?'
        );
        $stmt->execute([$adminId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['available' => (int) ($row['available'] ?? 0), 'used' => (int) ($row['used_count'] ?? 0)];
    }

    public function totpCode(string $secret, ?int $timestamp = null): string
    {
        return $this->totp->code($secret, $timestamp ?? $this->now());
    }

    private function activeTotp(int $adminId): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT id,secret_ciphertext,last_used_counter FROM admin_mfa_methods
             WHERE admin_id=? AND method_type="totp" AND status="active" ORDER BY verified_at DESC LIMIT 1'
        );
        $stmt->execute([$adminId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function consumeRecoveryCode(int $adminId, string $code, int $now): bool
    {
        $normalized = self::normalizeRecoveryCode($code);
        if (strlen($normalized) !== 12) {
            return false;
        }
        $stmt = $this->connection()->prepare(
            'SELECT id,code_hash FROM admin_recovery_codes
             WHERE admin_id=? AND used_at IS NULL AND revoked_at IS NULL ORDER BY created_at DESC LIMIT 50'
        );
        $stmt->execute([$adminId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!password_verify($normalized, (string) $row['code_hash'])) {
                continue;
            }
            $consume = $this->connection()->prepare(
                'UPDATE admin_recovery_codes SET used_at=? WHERE id=? AND admin_id=? AND used_at IS NULL AND revoked_at IS NULL'
            );
            $consume->execute([$this->at($now), $row['id'], $adminId]);
            return $consume->rowCount() === 1;
        }
        return false;
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(PDO $pdo, int $adminId, int $now): array
    {
        $nowAt = $this->at($now);
        $pdo->prepare(
            'UPDATE admin_recovery_codes SET revoked_at=?
             WHERE admin_id=? AND used_at IS NULL AND revoked_at IS NULL'
        )->execute([$nowAt, $adminId]);
        $batchId = Id::uuid();
        $insert = $pdo->prepare(
            'INSERT INTO admin_recovery_codes (id,admin_id,batch_id,code_hash,created_at) VALUES (?,?,?,?,?)'
        );
        $codes = [];
        for ($index = 0; $index < self::RECOVERY_CODE_COUNT; $index++) {
            $normalized = $this->newRecoveryCode();
            $insert->execute([Id::uuid(), $adminId, $batchId, password_hash($normalized, PASSWORD_DEFAULT), $nowAt]);
            $codes[] = implode('-', str_split($normalized, 4));
        }
        return $codes;
    }

    private function newRecoveryCode(): string
    {
        $code = '';
        $maximum = strlen(self::RECOVERY_ALPHABET) - 1;
        for ($index = 0; $index < 12; $index++) {
            $code .= self::RECOVERY_ALPHABET[random_int(0, $maximum)];
        }
        return $code;
    }

    private static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private function connection(): PDO
    {
        return $this->pdo ?? Database::connection();
    }

    private function transaction(callable $callback): mixed
    {
        $pdo = $this->connection();
        if ($pdo->inTransaction()) {
            return $callback($pdo);
        }
        if (Database::isSqlite()) {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }
        try {
            $result = $callback($pdo);
            if (Database::isSqlite()) {
                $pdo->exec('COMMIT');
            } else {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $exception) {
            if (Database::isSqlite()) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (Throwable) {
                }
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function at(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
