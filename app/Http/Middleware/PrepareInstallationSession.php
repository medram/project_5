<?php

namespace App\Http\Middleware;

use App\Services\Installation\InstallationReadiness;
use App\Services\Installation\InstallationState;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PrepareInstallationSession
{
    public function __construct(
        private readonly InstallationState $installation,
        private readonly InstallationReadiness $readiness,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->installation->isFresh(), 404);

        $loopback = in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->getHost(), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        abort_unless($request->isSecure() || $loopback, 403);

        $key = $this->installation->setupKey();
        if ($key === null) {
            abort_unless($request->isMethod('GET'), 403);

            return response()->view('install', ['armed' => false, 'checks' => $this->readiness->checks()]);
        }

        $sessionPath = storage_path('app/private/installer-sessions');
        if (! is_dir($sessionPath) && ! @mkdir($sessionPath, 0700, true) && ! is_dir($sessionPath)) {
            abort(503, 'The private setup session directory is not writable.');
        }
        abort_unless(is_writable($sessionPath), 503, 'The private setup session directory is not writable.');

        $originalKey = config('app.key');
        $originalSession = config('session');
        $request->attributes->set('installation.original_app_key', $originalKey);
        $binaryKey = hex2bin($key);
        if ($binaryKey === false) {
            abort(403);
        }
        $temporaryKey = hash_hmac('sha256', 'LinkPilot installation session', $binaryKey, true);
        config([
            'app.key' => 'base64:'.base64_encode($temporaryKey),
            'session.driver' => 'file',
            'session.files' => $sessionPath,
            'session.cookie' => 'linkpilot_install_session',
            'session.path' => '/install',
            'session.domain' => null,
            'session.secure' => $request->isSecure(),
            'session.http_only' => true,
            'session.same_site' => 'strict',
        ]);

        try {
            return $next($request);
        } finally {
            config(['app.key' => $originalKey, 'session' => $originalSession]);
            app()->forgetInstance('encrypter');
            app()->forgetInstance('session');
            app()->forgetInstance('session.store');
        }
    }
}
