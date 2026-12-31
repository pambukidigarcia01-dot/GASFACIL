<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/helpers.php';

use App\Security\AdminAuthenticator;

function startAdminSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('chama_gas_admin');
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Strict',
        'path' => '/',
    ]);
    session_start();
}

function adminCredentials(): array
{
    return (new AdminAuthenticator())->credentials();
}

function adminCsrfToken(): string
{
    startAdminSession();
    if (empty($_SESSION['admin_csrf'])) {
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf'];
}

function verifyAdminCsrf(): bool
{
    $submitted = $_POST['csrf_token'] ?? '';
    return is_string($submitted) && isset($_SESSION['admin_csrf']) && hash_equals($_SESSION['admin_csrf'], $submitted);
}

function isAdminAuthenticated(): bool
{
    startAdminSession();
    if (empty($_SESSION['admin_authenticated']) || empty($_SESSION['admin_last_activity'])) {
        return false;
    }
    if (time() - (int)$_SESSION['admin_last_activity'] > 1800) {
        unset($_SESSION['admin_authenticated'], $_SESSION['admin_last_activity']);
        return false;
    }
    $_SESSION['admin_last_activity'] = time();
    return true;
}

function requireAdmin(): void
{
    if (!isAdminAuthenticated()) {
        header('Location: login.php');
        exit;
    }
}

function adminStatusLabel(string $status): string
{
    return ['new' => 'Novo', 'confirmed' => 'Confirmado', 'delivering' => 'Em entrega', 'completed' => 'Concluído', 'cancelled' => 'Cancelado'][$status] ?? 'Desconhecido';
}