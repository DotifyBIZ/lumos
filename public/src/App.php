<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Controllers\HealthController;
use Dotify\Lumos\Database\Database;
use Dotify\Lumos\Exceptions\HttpException;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Http\Route;
use Dotify\Lumos\Http\Router;
use Dotify\Lumos\Http\Session;
use Dotify\Lumos\Security\Crypto;
use Dotify\Lumos\Security\Csrf;
use Dotify\Lumos\Security\SecurityHeaders;

/**
 * The application: reads the configuration, connects the services, matches the
 * request to a route, applies the checks the route asks for and sends the
 * response. Controllers receive the application in their constructor and use
 * the services it holds.
 */
final class App
{
    public const VERSION = '0.1.0';

    public readonly Events $events;

    public readonly Router $router;

    public readonly Logger $log;

    private ?Config $config = null;

    private ?Database $db = null;

    private ?Crypto $crypto = null;

    private ?Settings $settings = null;

    private ?Session $session = null;

    private ?Csrf $csrf = null;

    private ?Translator $translator = null;

    private string $locale = 'en';

    private ?Request $request = null;

    public function __construct(public readonly string $root, ?Config $config = null)
    {
        $this->events = new Events();
        $this->router = new Router();
        $this->log = new Logger($root . '/storage/logs', bin2hex(random_bytes(8)));
        $this->config = $config;
    }

    public function run(): void
    {
        try {
            $this->handle(Request::fromGlobals())->send();
        } catch (\Throwable $exception) {
            // handle() answers every error itself; this only catches a failure while doing so.
            error_log('Lumos: ' . $exception::class . ': ' . $exception->getMessage());
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
                header("Content-Security-Policy: default-src 'none'");
                header('X-Content-Type-Options: nosniff');
                header('Cache-Control: no-store');
            }
            echo 'Something went wrong.';
        }
    }

    /** Handles one request and always returns a response, errors included. */
    public function handle(Request $request): Response
    {
        $this->request = $request;
        $area = 'site';
        try {
            if (!$this->isInstalled()) {
                return $this->finish($this->notInstalled($request), 'install');
            }
            $this->registerRoutes();

            $match = $this->router->match($request->method, $request->path);
            if ($match->route === null) {
                if ($match->allowedMethods !== []) {
                    throw new HttpException(405, 'Method not allowed', ['Allow' => implode(', ', $match->allowedMethods)]);
                }
                throw HttpException::notFound();
            }
            $area = $match->route->area();
            if ($match->route->option('boot', true) !== false) {
                $this->boot($request);
            }

            return $this->finish($this->dispatch($request, $match->route, $match->params), $area);
        } catch (HttpException $exception) {
            return $this->finish($this->httpError($request, $exception, $area), $area);
        } catch (\Throwable $exception) {
            $this->log->error('Unhandled exception', [
                'type' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile() . ':' . $exception->getLine(),
                'path' => $request->path,
            ]);

            return $this->finish($this->serverError($request, $area), $area);
        }
    }

    public function isInstalled(): bool
    {
        return $this->config !== null || Config::exists($this->root);
    }

    public function config(): Config
    {
        return $this->config ??= Config::load($this->root);
    }

    public function db(): Database
    {
        return $this->db ??= Database::connect($this->config()->database());
    }

    public function crypto(): Crypto
    {
        return $this->crypto ??= new Crypto($this->config()->appKey());
    }

    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db(), $this->crypto());
    }

    public function session(): Session
    {
        if ($this->session === null) {
            $request = $this->request();
            $idleMinutes = $this->isInstalled() ? $this->settings()->int('security.session_idle_minutes', 120) : 120;
            $this->session = new Session(
                $this->root . '/storage/sessions',
                $request->isSecure(),
                $request->basePath,
                max(5, $idleMinutes) * 60,
            );
        }

        return $this->session;
    }

    public function csrf(): Csrf
    {
        return $this->csrf ??= new Csrf($this->session());
    }

    public function translator(): Translator
    {
        return $this->translator ??= new Translator($this->locale, $this->languageDirectories());
    }

    /** Changes the interface language for the rest of this request. */
    public function setLocale(string $locale): void
    {
        if (Translator::isLocaleCode($locale) && $locale !== $this->locale) {
            $this->locale = $locale;
            $this->translator = null;
        }
    }

    public function request(): Request
    {
        return $this->request ?? throw new \LogicException('No request is being handled.');
    }

    /**
     * Folders holding lang/<code>.php files: the core first, so modules and themes can override.
     *
     * @return list<string>
     */
    public function languageDirectories(): array
    {
        return [$this->root . '/lang'];
    }

    /** @param list<string> $extraPaths template folders searched before the core views */
    public function view(array $extraPaths = []): View
    {
        $request = $this->request();

        return new View(
            [...$extraPaths, $this->root . '/views'],
            $this->translator(),
            $request->basePath,
            ['app' => $this, 'request' => $request],
            self::VERSION,
        );
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->view()->render($template, $data), $status);
    }

    /** @param array<string, string|int> $query */
    public function url(string $path, array $query = []): string
    {
        return View::path($this->request()->basePath, $path, $query);
    }

    public function redirect(string $path, int $status = 302): Response
    {
        return Response::redirect($this->url($path), $status);
    }

    private function boot(Request $request): void
    {
        $request->trustProxies($this->settings()->list('security.trusted_proxies'));
        $this->setLocale($this->settings()->string('site.locale', 'en'));
    }

    private function registerRoutes(): void
    {
        $this->router->get('/api/v1/health', [HealthController::class, 'show'], ['area' => 'api', 'boot' => false]);
        $this->events->dispatch('routes.register', ['router' => $this->router]);
    }

    /** @param array<string, string> $params */
    private function dispatch(Request $request, Route $route, array $params): Response
    {
        $area = $route->area();
        if ($area === 'admin' || $area === 'install') {
            $this->session()->start();
            if ($request->changesState() && $route->option('csrf', true) !== false && !$this->csrf()->isValid($request)) {
                throw new HttpException(419, 'The form has expired. Go back, reload the page and try again.');
            }
        }

        $handler = $route->handler;
        if (is_array($handler) && count($handler) === 2 && is_string($handler[0]) && is_string($handler[1])) {
            [$class, $method] = $handler;
            $response = (new $class($this))->{$method}($request, $params);
        } elseif (is_callable($handler)) {
            $response = $handler($request, $params, $this);
        } else {
            throw new \LogicException('Route ' . $route->pattern . ' has no valid handler.');
        }
        if (!$response instanceof Response) {
            throw new \LogicException('Route ' . $route->pattern . ' did not return a response.');
        }

        return $response;
    }

    private function finish(Response $response, string $area): Response
    {
        $extra = [];
        if ($area === 'site') {
            try {
                $extra = $this->events->filter('csp.site', []);
            } catch (\Throwable $exception) {
                $this->log->error('The csp.site filter failed', ['type' => $exception::class, 'message' => $exception->getMessage()]);
            }
        }
        SecurityHeaders::apply($response, $area, $this->request()->isSecure(), is_array($extra) ? $extra : [], $this->hstsEnabled());
        $response->withHeader('X-Request-Id', $this->log->requestId());

        return $response;
    }

    /**
     * HSTS only when the settings were read and allow it: a site that turned it
     * off must never send it, not even on a 404 that never read the settings.
     */
    private function hstsEnabled(): bool
    {
        try {
            return $this->settings?->bool('security.hsts', true) ?? false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The error page, or plain HTML when even that cannot be rendered. */
    private function errorPage(int $status, string $title, string $message): string
    {
        try {
            return $this->view()->render('errors/message', ['status' => $status, 'title' => $title, 'message' => $message]);
        } catch (\Throwable $exception) {
            $this->log->error('The error page failed', ['type' => $exception::class, 'message' => $exception->getMessage()]);

            return '<!doctype html><meta charset="utf-8"><title>' . htmlspecialchars($title) . '</title><h1>'
                . htmlspecialchars($title) . '</h1><p>' . htmlspecialchars($message) . '</p>';
        }
    }

    private function notInstalled(Request $request): Response
    {
        if ($request->path === '/api/v1/health') {
            return Response::json(['status' => 'not-installed'], 503);
        }

        return Response::html($this->view()->render('errors/message', [
            'status' => 503,
            'title' => $this->translator()->t('Lumos is not set up yet'),
            'message' => $this->translator()->t(
                'Upload is complete. Open the installer to connect the database and create the first account.'
            ),
        ]), 503);
    }

    private function httpError(Request $request, HttpException $exception, string $area): Response
    {
        if ($area === 'api' || $request->wantsJson()) {
            $code = match ($exception->status) {
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                419 => 'csrf_token_mismatch',
                429 => 'rate_limited',
                default => 'error',
            };
            $response = Response::jsonError($exception->status, $code, $this->translator()->t($exception->getMessage()));
        } else {
            $response = Response::html($this->errorPage(
                $exception->status,
                $this->translator()->t($exception->status === 404 ? 'Page not found' : 'This did not work'),
                $this->translator()->t($exception->getMessage()),
            ), $exception->status);
        }
        foreach ($exception->headers as $name => $value) {
            $response->withHeader($name, $value);
        }

        return $response;
    }

    private function serverError(Request $request, string $area): Response
    {
        if ($area === 'api' || $request->wantsJson()) {
            return Response::jsonError(500, 'server_error', 'Something went wrong. Reference: ' . $this->log->requestId());
        }

        try {
            $html = $this->view()->render('errors/message', [
                'status' => 500,
                'title' => $this->translator()->t('Something went wrong'),
                'message' => $this->translator()->t('The error has been recorded. Reference: %s', $this->log->requestId()),
            ]);
        } catch (\Throwable) {
            $html = '<!doctype html><title>Error</title><p>Something went wrong. Reference: '
                . htmlspecialchars($this->log->requestId()) . '</p>';
        }

        return Response::html($html, 500);
    }
}
