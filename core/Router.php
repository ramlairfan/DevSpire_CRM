<?php
/**
 * core/Router.php
 *
 * Minimal front-controller router. Routes are matched on an explicit
 * "route" identifier (query string or POST field) rather than PATH_INFO,
 * so it works on any PHP setup without requiring mod_rewrite config.
 *
 * Usage:
 *   $router = new Router();
 *   $router->get('login', fn() => (new AuthController())->showLogin());
 *   $router->post('login', fn() => (new AuthController())->login(), [
 *       fn() => Middleware::csrf($input),
 *   ]);
 *   $router->dispatch($method, $route);
 */

declare(strict_types=1);

class Router
{
    /** @var array<string, array<string, array{0: callable, 1: callable[]}>> */
    private array $routes = [];

    /** Tracks which routes exist under other methods, for a clean 405. */
    private array $knownRoutes = [];

    public function get(string $route, callable $handler, array $middleware = []): void
    {
        $this->add('GET', $route, $handler, $middleware);
    }

    public function post(string $route, callable $handler, array $middleware = []): void
    {
        $this->add('POST', $route, $handler, $middleware);
    }

    public function put(string $route, callable $handler, array $middleware = []): void
    {
        $this->add('PUT', $route, $handler, $middleware);
    }

    public function delete(string $route, callable $handler, array $middleware = []): void
    {
        $this->add('DELETE', $route, $handler, $middleware);
    }

    private function add(string $method, string $route, callable $handler, array $middleware): void
    {
        $this->routes[$method][$route] = [$handler, $middleware];
        $this->knownRoutes[$route][] = $method;
    }

    /**
     * Dispatches the current request. Each middleware callable must
     * return bool; a false short-circuits the chain (the middleware
     * is responsible for emitting its own error response).
     */
    public function dispatch(string $method, string $route): void
    {
        $method = strtoupper($method);

        if (isset($this->routes[$method][$route])) {
            [$handler, $middleware] = $this->routes[$method][$route];

            foreach ($middleware as $check) {
                if ($check() === false) {
                    return;
                }
            }

            $handler();
            return;
        }

        if (!empty($this->knownRoutes[$route])) {
            http_response_code(405);
            header('Content-Type: application/json');
            echo json_encode([
                'success' => false,
                'message' => 'Method not allowed.',
                'allowed' => $this->knownRoutes[$route],
            ]);
            return;
        }

        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Route not found.']);
    }
}
