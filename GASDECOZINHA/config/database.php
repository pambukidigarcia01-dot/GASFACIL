<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

/**
 * Compatibilidade com os módulos existentes. Novos serviços devem usar
 * App\Core\Database::connection() diretamente.
 */
function getConnection(): PDO
{
    return \App\Core\Database::connection();
}
