<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

final class Http
{
    public static function jsonInput(): array
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($contentType, 'application/json') !== 0) {
            throw new InvalidArgumentException('Formato de solicitação inválido.', 415);
        }
        $decoded = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Não foi possível ler os dados enviados.', 400);
        }
        return $decoded;
    }

    public static function jsonResponse(int $status, array $payload): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
