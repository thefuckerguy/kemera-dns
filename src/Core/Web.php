<?php

declare(strict_types=1);

namespace Vpn\Cabinet\Core;

final class Web
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name((string) Config::get('app.session_name', 'vpn_cabinet'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => str_starts_with((string) Config::get('app.url'), 'https://')
                || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (Config::get('app.trust_proxy', false) && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function csrfToken(): string
    {
        self::startSession();
        if (!isset($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(24));
        }
        return (string) $_SESSION['_csrf'];
    }

    public static function requireCsrf(): void
    {
        self::startSession();
        $provided = (string) ($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($provided === '' || !hash_equals((string) ($_SESSION['_csrf'] ?? ''), $provided)) {
            http_response_code(419);
            exit('Сессия формы устарела. Обновите страницу и повторите действие.');
        }
    }

    public static function flash(string $type, string $message): void
    {
        self::startSession();
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
        if ($type === 'error' && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $_SESSION['_old_input'] = self::filterOldInput($_POST);
        }
    }

    public static function old(string $key, mixed $default = ''): mixed
    {
        self::startSession();
        return array_key_exists($key, (array) ($_SESSION['_old_input'] ?? []))
            ? $_SESSION['_old_input'][$key]
            : $default;
    }

    public static function hasOldInput(): bool
    {
        self::startSession();
        return isset($_SESSION['_old_input']) && is_array($_SESSION['_old_input']);
    }

    public static function clearOldInput(): void
    {
        self::startSession();
        unset($_SESSION['_old_input']);
    }

    public static function pullFlash(): array
    {
        self::startSession();
        $items = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return is_array($items) ? $items : [];
    }

    public static function redirect(string $path): never
    {
        $url = str_starts_with($path, 'http://') || str_starts_with($path, 'https://')
            ? $path
            : '/' . ltrim($path, '/');
        header('Location: ' . $url, true, 302);
        exit;
    }

    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    public static function noStore(): void
    {
        header('Cache-Control: no-store, private, max-age=0');
        header('Pragma: no-cache');
        header('Referrer-Policy: no-referrer');
    }

    public static function tooManyRequests(int $retryAfter): never
    {
        self::noStore();
        http_response_code(429);
        header('Retry-After: ' . (string) max(1, $retryAfter));
        header('Content-Type: text/html; charset=utf-8');
        exit('<!doctype html><meta charset="utf-8"><title>Слишком много запросов</title><h1>Слишком много запросов</h1><p>Повторите попытку позже.</p>');
    }

    public static function ip(): string
    {
        if (Config::get('app.trust_proxy', false)) {
            $forwarded = trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
            if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
                return $forwarded;
            }
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public static function escape(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function filterOldInput(array $input): array
    {
        $filtered = [];
        foreach ($input as $key => $value) {
            $key = (string) $key;
            if (preg_match('/(?:^_|password|token|secret|api[_-]?key)/i', $key)) {
                continue;
            }
            if (is_array($value)) {
                $filtered[$key] = self::filterOldInput($value);
            } elseif (is_scalar($value) || $value === null) {
                $filtered[$key] = mb_substr((string) $value, 0, 10000);
            }
        }
        return $filtered;
    }
}
