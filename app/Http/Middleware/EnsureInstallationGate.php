<?php

namespace App\Http\Middleware;

use App\Services\Installation\InstallationState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureInstallationGate
{
    public function __construct(private readonly InstallationState $installation) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->installation->isFresh()) {
            return $next($request);
        }

        if (! $request->is('install')) {
            $navigation = in_array($request->method(), ['GET', 'HEAD'], true)
                && ! $request->is('api', 'api/*', 'up')
                && ! $request->expectsJson();

            return $this->protect($navigation
                ? response('', 302, ['Location' => '/install'])
                : response('Installation is required.', 503));
        }

        return $this->protect($next($request));
    }

    private function protect(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }
}
