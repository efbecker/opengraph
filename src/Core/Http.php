<?php
declare(strict_types=1);

namespace OpenGraph\Core;

final class HttpException extends \RuntimeException
{
    /** @param array<string,mixed> $extra */
    public function __construct(public readonly int $status, string $message, public readonly array $extra = [])
    {
        parent::__construct($message, $status);
    }
}

final class Request
{
    /** @var array<string,string> */
    public array $params = [];
    private ?array $jsonCache = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $server,
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = '/' . trim(rawurldecode($path), '/');
        return new self(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $_GET, $_POST, $_SERVER);
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        if ($this->jsonCache === null) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw === '') {
                $this->jsonCache = [];
            } else {
                $d = json_decode($raw, true, 64);
                if (!is_array($d)) {
                    throw new HttpException(400, 'JSON inválido.');
                }
                $this->jsonCache = $d;
            }
        }
        return $this->jsonCache;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $ct = $this->server['CONTENT_TYPE'] ?? '';
        if (str_contains($ct, 'application/json')) {
            return $this->json()[$key] ?? $default;
        }
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function header(string $name): ?string
    {
        $k = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $this->server[$k] ?? null;
    }

    public function ip(): string
    {
        // Apache sets REMOTE_ADDR; if behind a trusted proxy configure mod_remoteip instead.
        return $this->server['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public function userAgent(): string
    {
        return mb_substr($this->server['HTTP_USER_AGENT'] ?? '', 0, 400);
    }

    public function isApi(): bool
    {
        return str_starts_with($this->path, '/api/') || str_starts_with($this->path, '/setup/api/');
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    public function intParam(string $name): int
    {
        $v = $this->params[$name] ?? '';
        if (!ctype_digit($v)) {
            throw new HttpException(404, 'Não encontrado.');
        }
        return (int) $v;
    }
}

final class Response
{
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    public static function redirect(string $to, int $status = 302): never
    {
        header('Location: ' . $to, true, $status);
        exit;
    }

    /** @param array<string,mixed> $vars */
    public static function view(string $template, array $vars = [], int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo View::render($template, $vars);
        exit;
    }
}

final class View
{
    /** @param array<string,mixed> $vars */
    public static function render(string $template, array $vars = []): string
    {
        $file = OG_ROOT . '/templates/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Template $template not found");
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }
}

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function asset(string $path): string
{
    $file = OG_ROOT . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : OG_VERSION;
    return '/assets/' . ltrim($path, '/') . '?v=' . $v;
}
