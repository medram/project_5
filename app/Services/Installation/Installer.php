<?php

namespace App\Services\Installation;

use App\Enums\PlatformRoleCode;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Platform\PlatformRoleAssignments;
use App\Services\Settings\PlatformSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class Installer
{
    public function __construct(
        private readonly InstallationReadiness $readiness,
        private readonly InstallationEnvironment $environment,
    ) {}

    /** @param array<string, mixed> $input */
    public function install(array $input, string $origin): void
    {
        $driver = $input['db_driver'];
        $envPath = app()->environmentFilePath();
        $candidate = $envPath.'.install-candidate';
        $marker = storage_path('app/private/installation.complete');
        $sqlitePath = storage_path('app/private/linkpilot.sqlite');
        $committed = false;
        $candidateCreated = false;
        $connectionChanged = false;
        $previousDefault = DB::getDefaultConnection();
        $previousConnection = config('database.connections.'.$driver);
        $previousCache = config('cache.default');
        $stage = 'preflight';

        try {
            if (! $this->readiness->ready($driver)) {
                throw new InstallationFailure('The server is not ready for the selected database. Review the requirements above.');
            }
            if (file_exists($candidate) || is_link($candidate)) {
                throw new InstallationFailure('A previous setup candidate exists. Follow the installation recovery instructions before continuing.');
            }
            if (! $this->readiness->canPublishEnvironment()) {
                throw new InstallationFailure('The server cannot safely publish the configuration file. Check the directory permissions and hard-link support.');
            }

            $values = [
                'APP_NAME' => $input['site_name'],
                'APP_ENV' => 'production',
                'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
                'APP_DEBUG' => false,
                'APP_URL' => $origin,
                'INERTIA_SSR_ENABLED' => false,
                'DB_CONNECTION' => $driver,
                'DB_DATABASE' => $driver === 'sqlite' ? $sqlitePath : $input['db_database'],
                'SESSION_DRIVER' => 'database',
                'CACHE_STORE' => 'database',
                'QUEUE_CONNECTION' => 'database',
            ];
            if ($driver !== 'sqlite') {
                $values += [
                    'DB_HOST' => $input['db_host'],
                    'DB_PORT' => (string) $input['db_port'],
                    'DB_USERNAME' => $input['db_username'],
                    'DB_PASSWORD' => $input['db_password'] ?? '',
                ];
            }
            $this->assertNoInheritedOverrides($values);
            $contents = $this->environment->serialize($values);
            $this->writePrivateNewFile($candidate, $contents);
            $candidateCreated = true;

            $stage = 'connection';
            if ($driver === 'sqlite') {
                if (file_exists($sqlitePath) || is_link($sqlitePath)) {
                    throw new InstallationFailure('The SQLite database file already exists. Use a new, dedicated database.');
                }
                $this->writePrivateNewFile($sqlitePath, '');
            }

            $connection = (array) $previousConnection;
            $connection['url'] = null;
            $connection['database'] = $values['DB_DATABASE'];
            if ($driver !== 'sqlite') {
                $connection['host'] = $values['DB_HOST'];
                $connection['port'] = $values['DB_PORT'];
                $connection['username'] = $values['DB_USERNAME'];
                $connection['password'] = $values['DB_PASSWORD'];
                $connection['unix_socket'] = '';
                $connection['options'][\PDO::ATTR_TIMEOUT] = 5;
            }
            config(['database.connections.'.$driver => $connection, 'cache.default' => 'array']);
            DB::purge($driver);
            DB::setDefaultConnection($driver);
            $connectionChanged = true;

            $database = DB::connection($driver);
            $database->getPdo();
            $schema = $database->getSchemaBuilder();
            if ($schema->getTables() !== [] || $schema->getViews() !== []) {
                throw new InstallationFailure('The selected database is not empty. Use a new, dedicated database.');
            }
            if ($driver !== 'sqlite') {
                $otherObjects = $database->selectOne('SELECT (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE()) + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = DATABASE()) AS total');
                if ((int) $otherObjects->total !== 0) {
                    throw new InstallationFailure('The selected database is not empty. Use a new, dedicated database.');
                }
            }

            $stage = 'migration';
            @set_time_limit(300);
            $migrator = app('migrator');
            $migrator->usingConnection($driver, function () use ($migrator): void {
                $migrator->getRepository()->createRepository();
                $migrator->run(database_path('migrations'));
            });

            $database->transaction(function () use ($input): void {
                $user = User::query()->create([
                    'name' => $input['admin_name'],
                    'email' => $input['admin_email'],
                    'password' => $input['admin_password'],
                ]);
                $user->forceFill(['email_verified_at' => now()])->save();
                $role = PlatformRole::query()->where('code', PlatformRoleCode::SuperAdmin->value)->firstOrFail();
                app(PlatformRoleAssignments::class)->grantSystem($user, $role);
                app(PlatformSettings::class)->importSection('general', ['site_name' => $input['site_name']]);
            });
            $committed = true;

            $stage = 'publication';
            $this->writePrivateNewFile($marker, "LinkPilot installation completed.\n");
            if (! @link($candidate, $envPath)) {
                throw new InstallationFailure('Database setup completed, but configuration could not be published. Follow the recovery instructions; do not install into this database again.');
            }
            if (! @unlink($candidate) || ! @unlink(storage_path('app/private/installer.key'))) {
                throw new InstallationFailure('LinkPilot is installed, but the setup key or candidate file could not be removed. Remove them using the hosting file manager.');
            }
            $candidateCreated = false;
        } catch (InstallationFailure $error) {
            throw $error;
        } catch (Throwable) {
            throw new InstallationFailure(match ($stage) {
                'connection' => 'The database could not be opened. Check the connection details and use a new, dedicated database.',
                'migration' => 'Database setup did not finish. Use a new empty database before trying again.',
                'publication' => 'Database setup completed, but configuration could not be published. Follow the recovery instructions; do not install into this database again.',
                default => 'Setup could not start. Check the server requirements and private file permissions.',
            });
        } finally {
            if ($candidateCreated && ! $committed) {
                @unlink($candidate);
            }
            if ($connectionChanged) {
                DB::purge($driver);
                config(['database.connections.'.$driver => $previousConnection, 'cache.default' => $previousCache]);
                DB::setDefaultConnection($previousDefault);
                Cache::forgetDriver('array');
            }
        }
    }

    /** @param array<string, string|bool> $values */
    private function assertNoInheritedOverrides(array $values): void
    {
        $external = array_merge(getenv() ?: [], $_ENV, $_SERVER);
        foreach ($external as $name => $value) {
            if (! is_string($name) || ! preg_match('/\A(?:APP_|DB_|MYSQL_ATTR_|CACHE_|QUEUE_|SESSION_|INERTIA_SSR_)/', $name)) {
                continue;
            }
            if (! array_key_exists($name, $values) || ! is_scalar($value)
                || (string) $value !== (is_bool($values[$name]) ? ($values[$name] ? 'true' : 'false') : $values[$name])) {
                throw new InstallationFailure('The hosting environment overrides application settings. Remove the conflicting overrides or use the documented CLI setup.');
            }
        }
    }

    private function writePrivateNewFile(string $path, string $contents): void
    {
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'x');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new InstallationFailure('A required private file already exists or cannot be created. Follow the installation recovery instructions.');
        }

        $written = false;
        try {
            if (! @chmod($path, 0600) || fwrite($file, $contents) !== strlen($contents) || ! fflush($file)) {
                throw new InstallationFailure('A required private file could not be written. Check hosting permissions.');
            }
            $written = true;
        } finally {
            fclose($file);
            if (! $written) {
                @unlink($path);
            }
        }
    }
}
