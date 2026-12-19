<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformFoundation\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\RequestId;
use VnrLabs\Beehive\PlatformFoundation\Context\RequestIdScope;

final readonly class CorrelateRequest
{
    public const string REQUEST_HEADER = 'X-Request-ID';

    public const string CORRELATION_HEADER = 'X-Correlation-ID';

    public function __construct(private RequestIdScope $scope, private Repository $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = new RequestId((string) Str::uuid());
        $correlation = new CorrelationId($this->trustedCorrelation($request) ?? (string) Str::uuid());

        return $this->scope->run($requestId, $correlation, static function () use ($next, $request, $requestId, $correlation): Response {
            $response = $next($request);
            $response->headers->set(self::REQUEST_HEADER, $requestId->value);
            $response->headers->set(self::CORRELATION_HEADER, $correlation->value);

            return $response;
        });
    }

    private function trustedCorrelation(Request $request): ?string
    {
        $peer = $request->server->get('REMOTE_ADDR');
        $values = $request->headers->all(self::CORRELATION_HEADER);

        if (! is_string($peer) || ! IpUtils::checkIp($peer, $this->config->get('platform-foundation.trusted_upstreams', []))
            || count($values) !== 1 || ! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}\z/', $values[0])) {
            return null;
        }

        return $values[0];
    }
}
