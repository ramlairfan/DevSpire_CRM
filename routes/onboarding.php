<?php
/**
 * routes/onboarding.php
 *
 * Module 3 (CRM-1.1) Part 2 onboarding-completion route, dispatched
 * through the shared Router (same pattern as routes/tenant.php and
 * routes/auth.php).
 *
 *   POST ?action=complete -> OnboardingController::complete()
 *
 * Token confirmation (GET) is served through index.php?route=setup
 * since it renders a full page, not JSON — same split as
 * onboard/onboarded vs routes/tenant.php in Part 1.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/../controllers/OnboardingController.php';

$controller = new OnboardingController();
$router = new Router();

$router->post('complete', fn() => $controller->complete());

$action = $_GET['action'] ?? '';
$router->dispatch($_SERVER['REQUEST_METHOD'], $action);
