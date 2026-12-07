<?php

declare(strict_types=1);

namespace Fixroom\Laravel\Http\Middleware;

use Closure;
use Fixroom\Client;
use Fixroom\Level;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One record per request: `GET /orders/{order} 200`, with the method, path
 * (never the query string), route, status and duration; 5xx as error, 4xx as
 * warn, the rest as info. Every record logged during the request carries its
 * `request.id`: the caller's `X-Request-ID` when it is a sensible one,
 * otherwise a new one, answered in the same header.
 *
 * The service provider adds it to the `web` and `api` groups when
 * `fixroom.log_requests` is on; paths in `fixroom.ignore_paths` are left out.
 */
class LogRequests
{
    public function __construct(private readonly Client $client)
    {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        if (!$this->client->isEnabled()) {
            return $next($request);
        }
        $started = hrtime(true);
        $id = self::requestId($request->headers->get('X-Request-ID'));
        $this->client->setAttributes(['request.id' => $id]);
        try {
            $response = $next($request);
        } catch (\Throwable $error) {
            $this->client->setAttributes(['request.id' => null]);
            throw $error;
        }
        try {
            if ($response instanceof Response && !$response->headers->has('X-Request-ID')) {
                $response->headers->set('X-Request-ID', $id);
            }
            $ignore = config('fixroom.ignore_paths', []);
            if (!(is_array($ignore) && $ignore !== [] && $request->is(...$ignore))) {
                $this->record($request, $response, $id, (hrtime(true) - $started) / 1e6);
            }
        } catch (\Throwable) {
            // Logging a request never breaks it.
        } finally {
            // In Octane the next request must not inherit this one's id.
            $this->client->setAttributes(['request.id' => null]);
        }
        return $response;
    }

    private function record(Request $request, mixed $response, string $id, float $durationMs): void
    {
        $status = $response instanceof Response ? $response->getStatusCode() : 200;
        $method = $request->getMethod();
        $path = '/' . ltrim($request->path(), '/');
        $route = $request->route();
        $uri = is_object($route) && method_exists($route, 'uri') ? '/' . ltrim((string) $route->uri(), '/') : null;
        $level = $status >= 500 ? Level::ERROR : ($status >= 400 ? Level::WARN : Level::INFO);
        $attributes = [
            'request.id' => $id,
            'http.request.method' => $method,
            'url.path' => $path,
            'http.response.status_code' => $status,
            'http.server.request.duration_ms' => round($durationMs, 1),
        ];
        if ($uri !== null) {
            $attributes['http.route'] = $uri;
        }
        $this->client->emit([
            'level' => $level,
            'message' => $method . ' ' . ($uri ?? $path) . ' ' . $status,
            'attributes' => $attributes,
            'event' => 'http.request',
        ]);
    }

    /** The incoming id when it is a sensible one, otherwise a new UUID. */
    public static function requestId(?string $incoming): string
    {
        if (is_string($incoming) && preg_match('/^[\w.:-]{1,128}$/', $incoming) === 1) {
            return $incoming;
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
