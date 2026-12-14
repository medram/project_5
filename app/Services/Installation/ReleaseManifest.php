<?php

namespace App\Services\Installation;

final class ReleaseManifest
{
    public const VERSION = '1.0.0';

    /**
     * Application source copied into the buyer's linkpilot directory. Build
     * outputs, private runtime state and developer-only files never appear here.
     *
     * @return list<string>
     */
    public static function sourcePaths(): array
    {
        return [
            'app',
            'artisan',
            'bootstrap/app.php',
            'bootstrap/providers.php',
            'composer.json',
            'composer.lock',
            'config',
            'database/migrations',
            'documentation',
            'package.json',
            'package-lock.json',
            'phpstan.neon',
            'pint.json',
            'public/favicon.ico',
            'public/favicon.svg',
            'public/index.php',
            'public/.htaccess',
            'public/robots.txt',
            'public/apple-touch-icon.png',
            'resources/css',
            'resources/js',
            'resources/views',
            'routes',
            'scripts/update-geolite.sh',
            'tsconfig.json',
            'vite.config.ts',
        ];
    }

    /**
     * Exceptions to the allowlist: generated route helpers are rebuilt by the
     * build, and commits often leave other agents' scratch tests inside the
     * frontend tree.
     *
     * @return list<string>
     */
    public static function sourceExclusions(): array
    {
        return [
            'resources/js/routes',
            'resources/js/actions',
            'resources/js/wayfinder',
        ];
    }
}
