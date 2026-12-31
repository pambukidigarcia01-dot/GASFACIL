<?php
declare(strict_types=1);

namespace App\Core;

final class Session
{
    public static function start(string $name = 'gasfacil_session'): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function token(string $key = 'csrf_token'): string
    {
        self::start();
        if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
            $_SESSION[$key] = bin2hex(random_bytes(32));
        }
        return $_SESSION[$key];
    }

    public static function verify(string $submitted, string $key = 'csrf_token'): bool
    {
        self::start();
        return is_string($submitted) && isset($_SESSION[$key]) && hash_equals((string)$_SESSION[$key], $submitted);
    }

    public static function destroy(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $parameters = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $parameters['path'], $parameters['domain'] ?? '', $parameters['secure'], $parameters['httponly']);
        }
        session_destroy();
    }
}
