<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use App\Controllers\OrderController;
use App\Repositories\OrderRepository;
use App\Services\OrderService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$controller = new OrderController(new OrderService(new OrderRepository()));
$controller->create();
