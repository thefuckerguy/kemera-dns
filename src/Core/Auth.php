<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

use PDO;
use RuntimeException;
use Vpn\Cabinet\Security\AdminSessionService;

final class Auth
{
    public static function user(): ?array
    {
        Web::startSession();
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id < 1) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM users WHERE id=? AND is_blocked=0');
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            !$user
            || !self::sessionIsCurrent(
                'user',
                (int) ($user['auth_epoch'] ?? -1),
                max(60, (int) Config::get('security.user_session_idle_seconds', 43200)),
                max(300, (int) Config::get('security.user_session_absolute_seconds', 604800)),
            )
        ) {
            self::clearAuthentication('user');
            return null;
        }
        $_SESSION['_auth_user_last_activity'] = time();
        return $user;
    }

    public static function requireUser(): array
    {
        $user = self::user();
        if ($user === null) {
            Web::flash('warning', 'Войдите по email или через Telegram-бота.');
            Web::redirect('/login');
        }
        return $user;
    }

    public static function loginUser(int $id): void
    {
        $stmt = Database::connection()->prepare('SELECT auth_epoch FROM users WHERE id=? AND is_blocked=0');
        $stmt->execute([$id]);
        $epoch = $stmt->fetchColumn();
        if ($epoch === false) {
            throw new RuntimeException('Пользователь недоступен.');
        }
        self::startAuthenticatedSession('user', $id, (int) $epoch, true);
    }

    public static function hasRecentUserAuthentication(int $userId): bool
    {
        $user = self::user();
        if ($user === null || (int) $user['id'] !== $userId) {
            return false;
        }
        $recentAt = (int) ($_SESSION['_auth_user_recent_at'] ?? 0);
        $ttl = max(60, (int) Config::get('security.recent_auth_seconds', 600));
        return $recentAt > 0 && $recentAt <= time() + 300 && $recentAt >= time() - $ttl;
    }

    public static function markUserReauthenticated(int $userId): void
    {
        $user = self::user();
        if ($user === null || (int) $user['id'] !== $userId) {
            throw new RuntimeException('Сессия повторной аутентификации недействительна.');
        }
        session_regenerate_id(true);
        $_SESSION['_auth_user_recent_at'] = time();
    }

    public static function refreshUserSession(int $userId, bool $recent = true): void
    {
        $stmt = Database::connection()->prepare('SELECT auth_epoch FROM users WHERE id=? AND is_blocked=0');
        $stmt->execute([$userId]);
        $epoch = $stmt->fetchColumn();
        if ($epoch === false) {
            self::clearAuthentication('user');
            return;
        }
        self::startAuthenticatedSession('user', $userId, (int) $epoch, $recent);
    }

    public static function admin(): ?array
    {
        Web::startSession();
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id < 1) {
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM admins WHERE id=? AND is_active=1');
        $stmt->execute([$id]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
        $sessionIsCurrent = $admin
            && self::sessionIsCurrent(
                'admin',
                (int) ($admin['auth_epoch'] ?? -1),
                max(60, (int) Config::get('security.admin_session_idle_seconds', 1800)),
                max(300, (int) Config::get('security.admin_session_absolute_seconds', 43200)),
            );
        if (!$sessionIsCurrent) {
            self::revokeCurrentAdminRegistry($id, 'expired_or_epoch');
            self::clearAuthentication('admin');
            return null;
        }
        $registryId = trim((string) ($_SESSION['_auth_admin_registry_id'] ?? ''));
        $sessions = new AdminSessionService();
        if ($registryId === '') {
            // Backward-compatible one-time adoption of a valid pre-T19 session.
            $registryId = $sessions->register(
                $id,
                session_id(),
                (int) ($_SESSION['_auth_admin_created_at'] ?? time()),
                Web::ip(),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            );
            $_SESSION['_auth_admin_registry_id'] = $registryId;
        }
        if (!$sessions->validateAndTouch($registryId, $id, session_id())) {
            self::clearAuthentication('admin');
            return null;
        }
        $_SESSION['_auth_admin_last_activity'] = time();
        return $admin;
    }

    public static function requireAdmin(): array
    {
        $admin = self::admin();
        if ($admin === null) {
            Web::redirect('/admin/login');
        }
        return $admin;
    }

    public static function canAdmin(string $section, ?array $admin = null): bool
    {
        $admin ??= self::admin();
        if (
            $admin === null
            || !AdminRoutePolicy::isKnownSection($section)
            || (int) ($admin['is_active'] ?? 0) !== 1
        ) {
            return false;
        }
        $role = (string) ($admin['role'] ?? '');
        if ($role === 'owner') {
            return true;
        }
        if ($role !== 'operator' || (int) ($admin['id'] ?? 0) < 1) {
            return false;
        }
        $stmt = Database::connection()->prepare('SELECT 1 FROM admin_permissions WHERE admin_id=? AND section_key=?');
        $stmt->execute([(int) $admin['id'], $section]);
        return (bool) $stmt->fetchColumn();
    }

    public static function loginAdmin(int $id): void
    {
        $stmt = Database::connection()->prepare('SELECT auth_epoch FROM admins WHERE id=? AND is_active=1');
        $stmt->execute([$id]);
        $epoch = $stmt->fetchColumn();
        if ($epoch === false) {
            throw new RuntimeException('Учётная запись сотрудника недоступна.');
        }
        self::startAuthenticatedSession('admin', $id, (int) $epoch, true);
    }

    public static function beginPendingAdminLogin(int $id): void
    {
        $stmt = Database::connection()->prepare('SELECT auth_epoch FROM admins WHERE id=? AND is_active=1');
        $stmt->execute([$id]);
        $epoch = $stmt->fetchColumn();
        if ($epoch === false) {
            throw new RuntimeException('Учётная запись сотрудника недоступна.');
        }
        Web::startSession();
        self::revokeCurrentAdminRegistry((int) ($_SESSION['admin_id'] ?? 0), 'login_replaced');
        session_regenerate_id(true);
        self::clearAuthentication('admin');
        $_SESSION['_auth_admin_pending_id'] = $id;
        $_SESSION['_auth_admin_pending_epoch'] = (int) $epoch;
        $_SESSION['_auth_admin_pending_created_at'] = time();
    }

    public static function pendingAdminLogin(): ?array
    {
        Web::startSession();
        $id = (int) ($_SESSION['_auth_admin_pending_id'] ?? 0);
        $epoch = $_SESSION['_auth_admin_pending_epoch'] ?? null;
        $createdAt = (int) ($_SESSION['_auth_admin_pending_created_at'] ?? 0);
        $ttl = max(60, (int) Config::get('security.admin_mfa_pending_login_seconds', 300));
        if ($id < 1 || !is_int($epoch) || $createdAt < time() - $ttl || $createdAt > time() + 300) {
            self::clearPendingAdminLogin();
            return null;
        }
        $stmt = Database::connection()->prepare('SELECT * FROM admins WHERE id=? AND is_active=1 AND auth_epoch=?');
        $stmt->execute([$id, $epoch]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$admin) {
            self::clearPendingAdminLogin();
            return null;
        }
        return $admin;
    }

    public static function completePendingAdminLogin(): array
    {
        $admin = self::pendingAdminLogin();
        if ($admin === null) {
            throw new RuntimeException('Проверка второго фактора истекла.');
        }
        self::loginAdmin((int) $admin['id']);
        return $admin;
    }

    public static function refreshAdminSession(int $adminId): void
    {
        $stmt = Database::connection()->prepare('SELECT auth_epoch FROM admins WHERE id=? AND is_active=1');
        $stmt->execute([$adminId]);
        $epoch = $stmt->fetchColumn();
        if ($epoch === false) {
            self::clearAuthentication('admin');
            return;
        }
        self::startAuthenticatedSession('admin', $adminId, (int) $epoch, true);
    }

    public static function currentAdminSessionId(): ?string
    {
        Web::startSession();
        $id = trim((string) ($_SESSION['_auth_admin_registry_id'] ?? ''));
        return $id !== '' ? $id : null;
    }

    public static function hasAdminStepUp(): bool
    {
        if (self::admin() === null) {
            return false;
        }
        $verifiedAt = (int) ($_SESSION['_auth_admin_step_up_at'] ?? 0);
        $ttl = max(60, (int) Config::get('security.admin_step_up_seconds', 300));
        return $verifiedAt > 0 && $verifiedAt <= time() + 300 && $verifiedAt >= time() - $ttl;
    }

    public static function markAdminStepUp(int $adminId): void
    {
        $admin = self::admin();
        if ($admin === null || (int) $admin['id'] !== $adminId) {
            throw new RuntimeException('Admin step-up session недействительна.');
        }
        $oldRegistryId = (string) ($_SESSION['_auth_admin_registry_id'] ?? '');
        if ($oldRegistryId !== '') {
            (new AdminSessionService())->revoke($adminId, $oldRegistryId, 'step_up_rotated');
        }
        $createdAt = (int) ($_SESSION['_auth_admin_created_at'] ?? time());
        session_regenerate_id(true);
        $_SESSION['_auth_admin_registry_id'] = (new AdminSessionService())->register(
            $adminId,
            session_id(),
            $createdAt,
            Web::ip(),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
        );
        $_SESSION['_auth_admin_step_up_at'] = time();
        $_SESSION['_auth_admin_recent_at'] = time();
    }

    public static function logout(): void
    {
        Web::startSession();
        self::revokeCurrentAdminRegistry((int) ($_SESSION['admin_id'] ?? 0), 'logout');
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    private static function startAuthenticatedSession(string $kind, int $id, int $epoch, bool $recent): void
    {
        Web::startSession();
        if ($kind === 'admin') {
            self::revokeCurrentAdminRegistry((int) ($_SESSION['admin_id'] ?? 0), 'rotated');
        }
        session_regenerate_id(true);
        self::clearAuthentication($kind);
        $now = time();
        $_SESSION[$kind . '_id'] = $id;
        $_SESSION['_auth_' . $kind . '_epoch'] = $epoch;
        $_SESSION['_auth_' . $kind . '_created_at'] = $now;
        $_SESSION['_auth_' . $kind . '_last_activity'] = $now;
        if ($recent) {
            $_SESSION['_auth_' . $kind . '_recent_at'] = $now;
        }
        if ($kind === 'admin') {
            $_SESSION['_auth_admin_step_up_at'] = $recent ? $now : 0;
            $_SESSION['_auth_admin_registry_id'] = (new AdminSessionService())->register(
                $id,
                session_id(),
                $now,
                Web::ip(),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            );
            self::clearPendingAdminLogin();
        }
    }

    private static function sessionIsCurrent(string $kind, int $epoch, int $idleTtl, int $absoluteTtl): bool
    {
        $now = time();
        $sessionEpoch = $_SESSION['_auth_' . $kind . '_epoch'] ?? null;
        $createdAt = (int) ($_SESSION['_auth_' . $kind . '_created_at'] ?? 0);
        $lastActivity = (int) ($_SESSION['_auth_' . $kind . '_last_activity'] ?? 0);
        return is_int($sessionEpoch)
            && $sessionEpoch === $epoch
            && $createdAt > 0
            && $lastActivity > 0
            && $createdAt <= $now + 300
            && $lastActivity <= $now + 300
            && $createdAt >= $now - $absoluteTtl
            && $lastActivity >= $now - $idleTtl;
    }

    private static function clearAuthentication(string $kind): void
    {
        unset(
            $_SESSION[$kind . '_id'],
            $_SESSION['_auth_' . $kind . '_epoch'],
            $_SESSION['_auth_' . $kind . '_created_at'],
            $_SESSION['_auth_' . $kind . '_last_activity'],
            $_SESSION['_auth_' . $kind . '_recent_at'],
        );
        if ($kind === 'admin') {
            unset($_SESSION['_auth_admin_registry_id'], $_SESSION['_auth_admin_step_up_at']);
        }
    }

    private static function clearPendingAdminLogin(): void
    {
        unset(
            $_SESSION['_auth_admin_pending_id'],
            $_SESSION['_auth_admin_pending_epoch'],
            $_SESSION['_auth_admin_pending_created_at'],
        );
    }

    private static function revokeCurrentAdminRegistry(int $adminId, string $reason): void
    {
        $registryId = trim((string) ($_SESSION['_auth_admin_registry_id'] ?? ''));
        if ($adminId > 0 && $registryId !== '') {
            (new AdminSessionService())->revoke($adminId, $registryId, $reason);
        }
    }
}
