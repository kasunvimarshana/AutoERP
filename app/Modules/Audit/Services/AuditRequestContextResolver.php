<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Services;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Core\Http\Middleware\RequestCorrelationIdMiddleware;

final class AuditRequestContextResolver
{
    private const GENERATED_REQUEST_ID = 'audit.generated_request_id';

    public function __construct(private readonly Container $container) {}

    /** @return array<string, string|null> */
    public function resolve(): array
    {
        $request = $this->container->make(Request::class);
        $route = $request->route();
        $requestId = $request->attributes->get(RequestCorrelationIdMiddleware::ATTRIBUTE);
        if ($route === null && $requestId === null) {
            return $this->withoutRequest();
        }

        $routeName = is_object($route) && method_exists($route, 'getName') ? $route->getName() : null;
        $headerName = (string) config('audit.request_id_header', 'X-Request-ID');

        if (! is_string($requestId) || $requestId === '') {
            $requestId = trim((string) $request->header($headerName, ''));
            if ($requestId === '') {
                $requestId = $request->attributes->get(self::GENERATED_REQUEST_ID) ?? (string) Str::uuid();
                $request->attributes->set(self::GENERATED_REQUEST_ID, $requestId);
            }
        }

        return [
            'request_id' => $this->snapshot($requestId, 100),
            'request_method' => $this->snapshot(strtoupper($request->method()), 12),
            'route_name' => is_string($routeName) && trim($routeName) !== '' ? mb_substr($routeName, 0, 255) : null,
            'route_path' => '/'.ltrim($this->snapshot($request->path(), 254), '/'),
            'ip_address' => ($ip = $request->ip()) !== null ? $this->snapshot($ip, 45) : null,
            'user_agent' => ($agent = $request->userAgent()) !== null ? $this->snapshot($agent, 500) : null,
        ];
    }

    /** @return array<string, null> */
    public function withoutRequest(): array
    {
        return [
            'request_id' => null,
            'request_method' => null,
            'route_name' => null,
            'route_path' => null,
            'ip_address' => null,
            'user_agent' => null,
        ];
    }

    private function snapshot(string $value, int $limit): string
    {
        return mb_substr(mb_convert_encoding(str_replace("\0", '', $value), 'UTF-8', 'UTF-8'), 0, $limit);
    }
}
