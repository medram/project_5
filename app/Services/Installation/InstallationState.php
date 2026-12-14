<?php

namespace App\Services\Installation;

final class InstallationState
{
    public function isFresh(): bool
    {
        $env = app()->environmentFilePath();
        $marker = storage_path('app/private/installation.complete');
        $request = app()->bound('request') ? request() : null;
        $key = $request?->attributes->has('installation.original_app_key')
            ? $request->attributes->get('installation.original_app_key')
            : config('app.key');

        return ! file_exists($env)
            && ! is_link($env)
            && ($key === null || $key === '')
            && ! file_exists($marker)
            && ! is_link($marker)
            && ! app()->configurationIsCached()
            && ! app()->routesAreCached();
    }

    public function setupKey(): ?string
    {
        $path = storage_path('app/private/installer.key');
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $key = trim((string) file_get_contents($path));

        return preg_match('/\A[0-9a-f]{64}\z/i', $key) === 1 ? $key : null;
    }
}
