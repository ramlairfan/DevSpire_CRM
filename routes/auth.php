<?php
/**
 * routes/auth.php
 *
 *   POST ?action=login   -> AuthController::login()
 *   POST ?action=logout  -> AuthController::logout()
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/AuthController.php';

$controller = new AuthController();
$router = new Router();

$router->post('login', fn() => $controller->login());
$router->post('logout', fn() => $controller->logout());

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
