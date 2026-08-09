<?php
/**
 * core/bootstrap.php
 *
 * Single shared bootstrap for every entry point (index.php and the
 * routes/*.php action files). Keeps config loading, session startup,
 * and core class loading in one place instead of repeated per file.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/Csrf.php';
require_once __DIR__ . '/Validator.php';
require_once __DIR__ . '/Middleware.php';
require_once __DIR__ . '/AuthMiddleware.php';
require_once __DIR__ . '/TenantMiddleware.php';
require_once __DIR__ . '/RoleMiddleware.php';
require_once __DIR__ . '/PlanMiddleware.php';
require_once __DIR__ . '/Router.php';

Session::start();
