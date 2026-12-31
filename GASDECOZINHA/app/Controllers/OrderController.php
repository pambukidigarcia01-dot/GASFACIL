<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http;
use App\Core\Session;
use App\Security\ApiRateLimiter;
use App\Services\OrderService;
use DomainException;
use Throwable;

final class OrderController
{
    public function __construct(private readonly OrderService $service) {}

    public function create(): never
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Allow: POST');
            Http::jsonResponse(405, ['success' => false, 'message' => 'Método não permitido.']);
        }

        try {
            $input = Http::jsonInput();
            Session::start('gasfacil_checkout');
            $submittedToken = is_string($input['csrf_token'] ?? null) ? (string)$input['csrf_token'] : '';
            if (!Session::verify($submittedToken, 'checkout_csrf')) {
                Http::jsonResponse(419, ['success' => false, 'message' => 'Sessão de checkout expirou. Atualize a página e tente novamente.']);
            }
            $limiter = new ApiRateLimiter();
            if (!$limiter->allow('order_create', 30, 600)) {
                Http::jsonResponse(429, ['success' => false, 'message' => 'Muitas tentativas. Aguarde alguns minutos antes de enviar outro pedido.']);
            }
            $result = $this->service->create($input);
            Http::jsonResponse(201, ['success' => true, 'message' => 'Pedido registrado. A venda será confirmada pela equipe.', ...$result]);
        } catch (DomainException $exception) {
            Http::jsonResponse($exception->getCode() ?: 422, ['success' => false, 'message' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            error_log('Falha ao criar pedido: ' . $exception->getMessage());
            Http::jsonResponse(500, ['success' => false, 'message' => 'Não foi possível salvar seu pedido agora. Verifique a conexão com o banco e tente novamente.']);
        }
    }
}
