<?php

namespace App\Services\Installation;

use Closure;

final class InstallationLock
{
    public function __construct(private readonly InstallationState $installation) {}

    public function run(string $key, Closure $callback): mixed
    {
        $path = storage_path('app/private/installer.lock');
        $file = @fopen($path, 'c');
        abort_if($file === false, 503, 'The private setup lock is unavailable.');
        @chmod($path, 0600);

        $locked = false;
        try {
            $locked = flock($file, LOCK_EX | LOCK_NB);
            abort_unless($locked, 409, 'Another installation is in progress.');
            abort_unless($this->installation->isFresh(), 409, 'This installation is no longer available.');
            $currentKey = $this->installation->setupKey();
            abort_unless($currentKey !== null && hash_equals($currentKey, $key), 403);

            return $callback();
        } finally {
            if ($locked) {
                flock($file, LOCK_UN);
            }
            fclose($file);
        }
    }
}
