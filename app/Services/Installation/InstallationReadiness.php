<?php

namespace App\Services\Installation;

final class InstallationReadiness
{
    /** @return array<string, array{label: string, ready: bool, detail: string}> */
    public function checks(?string $driver = null): array
    {
        $extensions = ['bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'gd', 'hash', 'iconv', 'json', 'libxml', 'mbstring', 'openssl', 'pcre', 'PDO', 'session', 'tokenizer'];
        $missing = array_values(array_filter($extensions, fn (string $extension): bool => ! extension_loaded($extension)));
        if (! function_exists('idn_to_ascii')) {
            $missing[] = 'IDN support';
        }
        $gd = extension_loaded('gd') ? gd_info() : [];
        $imageFormats = ! empty($gd['PNG Support']) && ! empty($gd['JPEG Support']) && ! empty($gd['WebP Support']);
        $paths = [
            storage_path('app/private'),
            storage_path('framework/cache/data'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
            app()->bootstrapPath('cache'),
            dirname(app()->environmentFilePath()),
        ];
        $writable = array_reduce($paths, fn (bool $result, string $path): bool => $result && is_dir($path) && is_writable($path), true);
        $drivers = $this->availableDrivers();
        $selectedDriver = $driver === 'sqlite' ? 'sqlite' : ($driver === 'mysql' || $driver === 'mariadb' ? 'mysql' : null);

        return [
            'php' => [
                'label' => 'PHP version',
                'ready' => version_compare(PHP_VERSION, '8.4.1', '>=') && version_compare(PHP_VERSION, '8.6.0', '<'),
                'detail' => 'PHP 8.4.1 or newer on the 8.4 or 8.5 branch is required.',
            ],
            'extensions' => [
                'label' => 'PHP extensions',
                'ready' => $missing === [] && $imageFormats,
                'detail' => $missing === [] ? 'GD must support PNG, JPEG and WebP.' : 'Missing: '.implode(', ', $missing),
            ],
            'database' => [
                'label' => 'Database driver',
                'ready' => $selectedDriver === null ? $drivers !== [] : in_array($selectedDriver, $drivers, true),
                'detail' => $selectedDriver === null ? 'The selected database needs its PDO driver.' : 'The selected database needs PDO '.$selectedDriver.'.',
            ],
            'permissions' => [
                'label' => 'Private storage and configuration',
                'ready' => $writable,
                'detail' => 'The application, private storage, framework and bootstrap cache directories must be writable during setup.',
            ],
            'assets' => [
                'label' => 'Built application assets',
                'ready' => $this->assetsExist(),
                'detail' => 'The complete public/build directory and its manifest are required.',
            ],
        ];
    }

    /** @return list<string> */
    public function availableDrivers(): array
    {
        if (! class_exists(\PDO::class)) {
            return [];
        }

        return array_values(array_map('strval', \PDO::getAvailableDrivers()));
    }

    public function ready(string $driver): bool
    {
        foreach ($this->checks($driver) as $check) {
            if (! $check['ready']) {
                return false;
            }
        }

        return true;
    }

    public function canPublishEnvironment(): bool
    {
        if (! function_exists('link')) {
            return false;
        }

        $directory = dirname(app()->environmentFilePath());
        $probe = $directory.'/.linkpilot-publish-probe-'.bin2hex(random_bytes(16));
        $target = $probe.'.link';
        $handle = @fopen($probe, 'x');
        if ($handle === false) {
            return false;
        }

        $linked = false;
        try {
            @chmod($probe, 0600);
            if (fwrite($handle, 'linkpilot') !== 9 || ! fflush($handle)) {
                return false;
            }
            $linked = @link($probe, $target);

            return $linked && ! @link($probe, $target) && @file_get_contents($target) === 'linkpilot';
        } finally {
            fclose($handle);
            if ($linked) {
                @unlink($target);
            }
            @unlink($probe);
        }
    }

    private function assetsExist(): bool
    {
        $root = public_path('build');
        $raw = @file_get_contents($root.'/manifest.json');
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($manifest) || $manifest === []) {
            return false;
        }

        foreach ($manifest as $entry) {
            if (! is_array($entry)) {
                return false;
            }
            foreach (['css', 'assets', 'imports', 'dynamicImports'] as $list) {
                if (isset($entry[$list]) && ! is_array($entry[$list])) {
                    return false;
                }
            }
            foreach (array_merge([$entry['file'] ?? null], $entry['css'] ?? [], $entry['assets'] ?? []) as $file) {
                if (! is_string($file) || $file === '' || str_contains($file, '..') || str_starts_with($file, '/') || ! is_file($root.'/'.$file)) {
                    return false;
                }
            }
            foreach (array_merge($entry['imports'] ?? [], $entry['dynamicImports'] ?? []) as $import) {
                if (! is_string($import) || ! isset($manifest[$import])) {
                    return false;
                }
            }
        }

        return true;
    }
}
