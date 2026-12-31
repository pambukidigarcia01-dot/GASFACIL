<?php
declare(strict_types=1);

namespace App\Security;

use App\Core\Session;

final class AdminAuthenticator
{
    public function credentials(): array
    {
        return [
            getenv('ADMIN_USER') ?: '1234',
            getenv('ADMIN_PASSWORD') !== false ? (string)getenv('ADMIN_PASSWORD') : '@12345',
        ];
    }

    public function authenticate(string $username, string $password): bool
    {
        [$expectedUser, $expectedPassword] = $this->credentials();
        $userMatches = hash_equals($expectedUser, $username);
        $passwordMatches = hash_equals($expectedPassword, $password);
        return $userMatches && $passwordMatches;
    }

    public function beginAuthenticatedSession(): void
    {
        Session::start('chama_gas_admin');
        Session::regenerate();
        $_SESSION['admin_authenticated'] = true;
        $_SESSION['admin_last_activity'] = time();
        $_SESSION['admin_failed_attempts'] = 0;
        unset($_SESSION['admin_lock_until']);
    }
}
