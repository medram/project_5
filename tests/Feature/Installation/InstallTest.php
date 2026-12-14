<?php

namespace Tests\Feature\Installation;

use App\Services\Installation\InstallationEnvironment;
use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Exercise a fresh installation over HTTP without touching the developer's
 * environment, storage, database, cached bootstrap files, or running server.
 */
class InstallTest extends TestCase
{
    private static string $fixture;

    private Process $server;

    private string $origin;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $source = dirname(__DIR__, 3);
        self::$fixture = sys_get_temp_dir().'/linkpilot-install-test-'.bin2hex(random_bytes(8));
        $files = new Filesystem;
        $files->makeDirectory(self::$fixture, 0700, true);

        foreach (['app', 'config', 'routes', 'resources', 'vendor'] as $path) {
            (new Process(['cp', '-a', '--reflink=auto', "$source/$path", self::$fixture]))->mustRun();
        }

        foreach (['bootstrap', 'database', 'public'] as $path) {
            $files->makeDirectory(self::$fixture.'/'.$path, 0700, true);
        }
        foreach (['bootstrap/app.php', 'bootstrap/providers.php', 'public/index.php', 'artisan', 'composer.json'] as $path) {
            $files->copy("$source/$path", self::$fixture.'/'.$path);
        }
        (new Process(['cp', '-a', '--reflink=auto', "$source/database/migrations", self::$fixture.'/database']))->mustRun();
        if (is_dir("$source/public/build")) {
            (new Process(['cp', '-a', '--reflink=auto', "$source/public/build", self::$fixture.'/public']))->mustRun();
        }
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem)->deleteDirectory(self::$fixture);

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $files = new Filesystem;
        $files->deleteDirectory(self::$fixture.'/storage');
        $files->deleteDirectory(self::$fixture.'/bootstrap/cache');
        $files->delete([self::$fixture.'/.env', self::$fixture.'/.env.install-candidate', self::$fixture.'/cookies']);
        foreach (['bootstrap/cache', 'storage/app/private', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs'] as $path) {
            $files->makeDirectory(self::$fixture.'/'.$path, 0700, true);
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        self::assertNotFalse($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $this->origin = 'http://'.$address;

        $this->server = $this->startServer($address);
    }

    protected function tearDown(): void
    {
        $this->server->stop();

        parent::tearDown();
    }

    public function test_unarmed_setup_explains_the_private_key_without_creating_configuration(): void
    {
        $response = $this->request('GET', '/install');

        self::assertSame(200, $response['status']);
        self::assertStringContainsString('installer.key', $response['body']);
        self::assertStringContainsString('no-store', strtolower($response['headers']));
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_first_run_gate_stops_non_setup_requests_before_application_middleware(): void
    {
        $navigation = $this->request('GET', '/');
        self::assertSame(302, $navigation['status']);
        self::assertMatchesRegularExpression('/^Location:\s*\/install\s*$/mi', $navigation['headers']);

        self::assertSame(503, $this->request('GET', '/up')['status']);
        self::assertSame(503, $this->request('GET', '/api/v1/links')['status']);
        self::assertSame(503, $this->request('POST', '/', [])['status']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_armed_setup_requires_real_csrf_and_the_private_key(): void
    {
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(200, $page['status']);
        self::assertMatchesRegularExpression('/name="_token"\s+value="([^"]+)"/', $page['body']);
        preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token);

        self::assertSame(419, $this->request('POST', '/install', ['setup_key' => str_repeat('a', 64)])['status']);
        self::assertSame(403, $this->request('POST', '/install', ['_token' => $token[1], 'setup_key' => str_repeat('b', 64)])['status']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_invalid_form_preserves_safe_values_but_never_echoes_secrets(): void
    {
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));

        $response = $this->request('POST', '/install', [
            '_token' => $token[1],
            'setup_key' => str_repeat('a', 64),
            'site_name' => 'My publishing site',
            'site_url' => 'https://unrelated.example',
            'db_driver' => 'mysql',
            'db_host' => 'localhost;dbname=other',
            'db_port' => '70000',
            'db_database' => 'dedicated;other',
            'db_username' => 'buyer',
            'db_password' => 'secret database value',
            'admin_name' => 'Site owner',
            'admin_email' => 'owner@example.test',
            'admin_password' => 'SecretAdminPass123!',
            'admin_password_confirmation' => 'SecretAdminPass123!',
        ]);

        self::assertSame(302, $response['status']);
        $page = $this->request('GET', '/install');
        self::assertSame(200, $page['status']);
        self::assertStringContainsString('My publishing site', $page['body']);
        self::assertStringContainsString('site_url', $page['body']);
        self::assertStringContainsString('db_host', $page['body']);
        self::assertStringContainsString('db_port-error', $page['body']);
        self::assertStringContainsString('db_database-error', $page['body']);
        self::assertStringContainsString('database port', $page['body']);
        self::assertStringNotContainsString('secret database value', $page['body']);
        self::assertStringNotContainsString('SecretAdminPass123!', $page['body']);
        self::assertStringNotContainsString(str_repeat('a', 64), $page['body']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_installing_sqlite_creates_a_verified_super_administrator_and_prevents_replay(): void
    {
        $siteName = 'Buyer "links" ${APP_NAME} and O\'Reilly';
        $response = $this->installSqlite($siteName);

        self::assertSame(200, $response['status']);
        self::assertStringContainsString('Installation complete', $response['body']);
        self::assertStringContainsString('/login', $response['body']);
        self::assertStringNotContainsString('SecretAdminPass123!', $response['body']);
        self::assertFileExists(self::$fixture.'/.env');
        self::assertFileExists(self::$fixture.'/storage/app/private/installation.complete');
        self::assertFileDoesNotExist(self::$fixture.'/storage/app/private/installer.key');

        $environment = file_get_contents(self::$fixture.'/.env');
        self::assertIsString($environment);
        self::assertStringNotContainsString(str_repeat('a', 64), $environment);
        self::assertSame($siteName, Dotenv::parse($environment)['APP_NAME']);
        self::assertSame($siteName, $this->reopenedAppName());

        $database = new \PDO('sqlite:'.self::$fixture.'/storage/app/private/linkpilot.sqlite');
        $user = $database->query('SELECT id, email, password, email_verified_at, current_workspace_id FROM users')->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($user);
        self::assertSame('owner@example.test', $user['email']);
        self::assertNotNull($user['email_verified_at']);
        self::assertTrue(password_verify('SecretAdminPass123!', $user['password']));
        self::assertNotEmpty($user['current_workspace_id']);
        self::assertSame(1, (int) $database->query("SELECT count(*) FROM platform_role_user JOIN platform_roles ON platform_roles.id = platform_role_user.platform_role_id WHERE platform_roles.code = 'super_admin'")->fetchColumn());
        self::assertSame($siteName, json_decode($database->query("SELECT value FROM platform_settings WHERE section = 'general' AND key = 'site_name'")->fetchColumn(), true));
        self::assertSame(1, (int) $database->query('SELECT count(*) FROM users')->fetchColumn());

        $this->assertAdministratorCanSignIn();

        self::assertNotSame(200, $this->request('GET', '/install')['status']);
        self::assertNotSame(200, $this->request('POST', '/install', $this->validSubmission('replay'))['status']);
        self::assertSame(1, (int) $database->query('SELECT count(*) FROM users')->fetchColumn());
    }

    public function test_reserved_site_name_reopens_as_a_literal_string(): void
    {
        $response = $this->installSqlite('false');

        self::assertSame(200, $response['status']);
        self::assertSame('false', $this->reopenedAppName());
    }

    public function test_existing_sqlite_database_is_not_modified_or_activated(): void
    {
        $path = self::$fixture.'/storage/app/private/linkpilot.sqlite';
        $database = new \PDO('sqlite:'.$path);
        $database->exec('CREATE TABLE existing_data (value TEXT NOT NULL)');
        $database->exec("INSERT INTO existing_data VALUES ('keep this')");

        $response = $this->installSqlite('My publishing site');

        self::assertSame(302, $response['status']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
        self::assertSame('keep this', $database->query('SELECT value FROM existing_data')->fetchColumn());
        self::assertSame(1, (int) $database->query("SELECT count(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn());
    }

    public function test_database_connection_failure_does_not_leak_credentials_or_create_environment(): void
    {
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));
        $submission = array_merge($this->validSubmission($token[1]), [
            'db_driver' => 'mysql',
            'db_host' => '127.0.0.1',
            'db_port' => '1',
            'db_database' => 'dedicated',
            'db_username' => 'buyer',
            'db_password' => 'private-db-password',
        ]);
        $response = $this->request('POST', '/install', $submission);
        self::assertSame(302, $response['status']);
        $page = $this->request('GET', '/install');
        self::assertSame(200, $page['status']);
        self::assertStringNotContainsString('private-db-password', $page['body']);
        self::assertStringNotContainsString('SQLSTATE', $page['body']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
        foreach (glob(self::$fixture.'/storage/logs/*') ?: [] as $log) {
            $contents = file_get_contents($log);
            self::assertIsString($contents);
            self::assertStringNotContainsString('private-db-password', $contents);
        }
    }

    public function test_release_source_allowlist_contains_no_hidden_or_private_files(): void
    {
        $script = <<<'PHP'
            require $argv[1];
            echo json_encode(App\Services\Installation\ReleaseManifest::sourcePaths(), JSON_THROW_ON_ERROR);
        PHP;
        $process = new Process([PHP_BINARY, '-r', $script, self::$fixture.'/app/Services/Installation/ReleaseManifest.php'], self::$fixture);
        $process->mustRun();
        $paths = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertContains('app', $paths);
        $this->assertContains('artisan', $paths);
        $this->assertContains('database/migrations', $paths);
        $this->assertContains('documentation', $paths);
        $this->assertNotContains('tests', $paths);
        $this->assertNotContains('public/build', $paths);
        foreach ($paths as $path) {
            if ($path === 'public/.htaccess') {
                continue;
            }
            $this->assertFalse(str_starts_with($path, '.'), $path);
            $this->assertFalse(str_contains($path, '/.'), $path);
        }
    }

    public function test_ssr_keeps_its_existing_default_but_can_be_disabled_for_buyers(): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo json_encode(config('inertia.ssr.enabled'), JSON_THROW_ON_ERROR);
        PHP;
        foreach ([[null, true], ['false', false]] as [$setting, $expected]) {
            $command = [
                '/usr/bin/env', '-i', 'PATH='.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'HOME='.self::$fixture, 'APP_KEY=base64:'.base64_encode(str_repeat('x', 32)),
            ];
            if ($setting !== null) {
                $command[] = 'INERTIA_SSR_ENABLED='.$setting;
            }
            $process = new Process([...$command, PHP_BINARY, '-r', $script], self::$fixture);
            $process->mustRun();
            self::assertSame($expected, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function test_environment_values_round_trip_through_laravel_without_interpolation_or_coercion(): void
    {
        $values = [
            'LINKPILOT_TEST_SPACE' => 'Text with spaces',
            'LINKPILOT_TEST_QUOTES' => 'O\'Reilly "links"',
            'LINKPILOT_TEST_WRAPPED' => '"quoted"',
            'LINKPILOT_TEST_DOLLAR' => 'literal ${APP_KEY} and $HOME',
            'LINKPILOT_TEST_SLASH' => 'a\b\c',
            'LINKPILOT_TEST_TRUE' => 'true',
            'LINKPILOT_TEST_NULL' => '(null)',
            'LINKPILOT_TEST_FALSE' => 'false',
            'LINKPILOT_TEST_EMPTY' => '',
        ];
        $contents = (new InstallationEnvironment)->serialize($values);
        $parsed = Dotenv::parse($contents);

        foreach ($values as $name => $expected) {
            $_ENV[$name] = $parsed[$name];
            try {
                self::assertSame($expected, Env::get($name), $name);
            } finally {
                unset($_ENV[$name]);
            }
        }
    }

    public function test_externally_configured_app_keeps_the_install_short_link_even_with_an_unavailable_database(): void
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $route = app('router')->getRoutes()->match(Illuminate\Http\Request::create('/install', 'GET'));
            echo $route->getName();
        PHP;
        $process = new Process([
            '/usr/bin/env', '-i', 'PATH='.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
            'HOME='.self::$fixture, 'APP_KEY=base64:'.base64_encode(str_repeat('x', 32)),
            'DB_CONNECTION=sqlite', 'DB_DATABASE=/unavailable/database.sqlite',
            PHP_BINARY, '-r', $script,
        ], self::$fixture);
        $process->mustRun();

        self::assertSame('links.redirect', $process->getOutput());
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_disposable_mysql_or_mariadb_install_and_login(): void
    {
        $driver = getenv('LINKPILOT_TEST_ENGINE');
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            self::markTestSkipped('Set LINKPILOT_TEST_ENGINE and disposable database credentials for this engine proof.');
        }
        $host = (string) getenv('LINKPILOT_TEST_DB_HOST');
        $port = (string) getenv('LINKPILOT_TEST_DB_PORT');
        $name = (string) getenv('LINKPILOT_TEST_DB_NAME');
        $username = (string) getenv('LINKPILOT_TEST_DB_USER');
        $password = (string) getenv('LINKPILOT_TEST_DB_PASSWORD');
        $database = new \PDO("mysql:host={$host};port={$port};dbname={$name}", $username, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        self::assertSame([], $database->query('SHOW FULL TABLES')->fetchAll());

        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));
        $submission = array_merge($this->validSubmission($token[1]), [
            'db_driver' => $driver,
            'db_host' => $host,
            'db_port' => $port,
            'db_database' => $name,
            'db_username' => $username,
            'db_password' => $password,
        ]);

        $database->exec('CREATE TABLE linkpilot_test_sentinel (value VARCHAR(32) NOT NULL)');
        $database->exec("INSERT INTO linkpilot_test_sentinel VALUES ('keep this')");
        try {
            $refused = $this->request('POST', '/install', $submission);
            self::assertSame(302, $refused['status']);
            self::assertFileDoesNotExist(self::$fixture.'/.env');
            self::assertSame('keep this', $database->query('SELECT value FROM linkpilot_test_sentinel')->fetchColumn());
        } finally {
            $database->exec('DROP TABLE linkpilot_test_sentinel');
        }

        $page = $this->request('GET', '/install');
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));
        $submission['_token'] = $token[1];
        $response = $this->request('POST', '/install', $submission);
        self::assertSame(200, $response['status'], $response['headers'].substr($response['body'], 0, 500));
        self::assertStringContainsString('Installation complete', $response['body']);
        self::assertSame($password, $this->reopenedConfig('database.connections.'.$driver.'.password'));
        self::assertSame(1, (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn());
        self::assertSame(1, (int) $database->query("SELECT COUNT(*) FROM platform_role_user JOIN platform_roles ON platform_roles.id = platform_role_user.platform_role_id WHERE platform_roles.code = 'super_admin'")->fetchColumn());
        self::assertFileDoesNotExist(self::$fixture.'/storage/app/private/installer.key');

        foreach ([
            ['plan_stripe_prices', 'stripe_price_id'],
            ['plan_paypal_prices', 'paypal_plan_id'],
            ['paypal_subscriptions', 'paypal_subscription_id'],
        ] as [$table, $column]) {
            $query = $database->prepare('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $query->execute([$table, $column]);
            self::assertSame('utf8mb4_bin', $query->fetchColumn());
        }
        $this->assertAdministratorCanSignIn();
        self::assertNotSame(200, $this->request('GET', '/install')['status']);
    }

    public function test_inherited_database_overrides_are_rejected_before_any_database_write(): void
    {
        $this->server->stop();
        $this->server = $this->startServer(substr($this->origin, 7), ['DB_HOST=external.example']);

        $response = $this->installSqlite('Conflicting configuration');

        self::assertSame(302, $response['status']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
        self::assertFileDoesNotExist(self::$fixture.'/storage/app/private/linkpilot.sqlite');
        self::assertStringContainsString('hosting environment overrides', $this->request('GET', '/install')['body']);
    }

    public function test_an_existing_recovery_candidate_is_not_overwritten(): void
    {
        $candidate = self::$fixture.'/.env.install-candidate';
        file_put_contents($candidate, 'owner recovery candidate');

        $response = $this->installSqlite('Do not overwrite');

        self::assertSame(302, $response['status']);
        self::assertSame('owner recovery candidate', file_get_contents($candidate));
        self::assertFileDoesNotExist(self::$fixture.'/.env');
        self::assertFileDoesNotExist(self::$fixture.'/storage/app/private/linkpilot.sqlite');
        self::assertStringContainsString('previous setup candidate', $this->request('GET', '/install')['body']);
    }

    public function test_non_loopback_http_cannot_access_the_installer(): void
    {
        $response = $this->request('GET', '/install', null, ['Host: public.example']);

        self::assertSame(403, $response['status']);
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_completion_marker_closes_setup_without_an_environment_file(): void
    {
        $marker = self::$fixture.'/storage/app/private/installation.complete';
        file_put_contents($marker, 'owner completion marker');
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));

        self::assertNotSame(200, $this->request('GET', '/install')['status']);
        self::assertSame('owner completion marker', file_get_contents($marker));
        self::assertFileDoesNotExist(self::$fixture.'/.env');
    }

    public function test_a_published_environment_race_keeps_the_candidate_for_recovery(): void
    {
        $migration = self::$fixture.'/database/migrations/9999_01_01_000000_simulate_environment_race.php';
        file_put_contents($migration, ltrim(<<<'PHP'
            <?php
            return new class extends \Illuminate\Database\Migrations\Migration {
                public function up(): void { file_put_contents(base_path('.env'), "OWNER_CONFIGURATION\n"); }
                public function down(): void {}
            };
        PHP));
        try {
            $response = $this->installSqlite('Recovery test');
        } finally {
            unlink($migration);
        }

        $database = new \PDO('sqlite:'.self::$fixture.'/storage/app/private/linkpilot.sqlite');
        self::assertSame(1, (int) $database->query("SELECT count(*) FROM migrations WHERE migration = '9999_01_01_000000_simulate_environment_race'")->fetchColumn());
        self::assertSame(302, $response['status'], $response['headers'].substr($response['body'], 0, 1000));
        self::assertSame("OWNER_CONFIGURATION\n", file_get_contents(self::$fixture.'/.env'));
        self::assertFileExists(self::$fixture.'/.env.install-candidate');
        self::assertSame(0600, fileperms(self::$fixture.'/.env.install-candidate') & 0777);
        self::assertFileExists(self::$fixture.'/storage/app/private/installation.complete');
        self::assertFileExists(self::$fixture.'/storage/app/private/installer.key');
        self::assertSame(1, (int) $database->query('SELECT count(*) FROM users')->fetchColumn());
        self::assertNotSame(200, $this->request('GET', '/install')['status']);
        self::assertSame("OWNER_CONFIGURATION\n", file_get_contents(self::$fixture.'/.env'));
    }

    public function test_partial_migration_stays_unactivated_without_exposing_the_error(): void
    {
        $migration = self::$fixture.'/database/migrations/9999_01_01_000000_simulate_migration_failure.php';
        file_put_contents($migration, ltrim(<<<'PHP'
            <?php
            return new class extends \Illuminate\Database\Migrations\Migration {
                public function up(): void {
                    file_put_contents(storage_path('app/private/migration-ran'), 'yes');
                    throw new \RuntimeException('private simulated migration detail');
                }
                public function down(): void {}
            };
        PHP));
        try {
            $response = $this->installSqlite('Migration failure test');
        } finally {
            unlink($migration);
        }

        self::assertFileExists(self::$fixture.'/storage/app/private/migration-ran');
        self::assertSame(302, $response['status'], $response['headers'].substr($response['body'], 0, 1000));
        self::assertFileDoesNotExist(self::$fixture.'/.env');
        self::assertFileDoesNotExist(self::$fixture.'/.env.install-candidate');
        self::assertFileDoesNotExist(self::$fixture.'/storage/app/private/installation.complete');
        $database = new \PDO('sqlite:'.self::$fixture.'/storage/app/private/linkpilot.sqlite');
        self::assertGreaterThan(0, (int) $database->query("SELECT count(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn());
        $page = $this->request('GET', '/install');
        self::assertStringContainsString('new empty database', $page['body']);
        self::assertStringNotContainsString('private simulated migration detail', $page['body']);
        foreach (glob(self::$fixture.'/storage/logs/*') ?: [] as $log) {
            self::assertStringNotContainsString('private simulated migration detail', (string) file_get_contents($log));
        }
    }

    public function test_simultaneous_submissions_create_only_one_administrator(): void
    {
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        self::assertNotFalse($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $server = $this->startServer($address);

        $multi = curl_multi_init();
        $handles = [];
        try {
            foreach ([$this->origin, 'http://'.$address] as $origin) {
                $curl = curl_init($origin.'/install');
                $submission = $this->validSubmission($token[1]);
                $submission['site_url'] = $origin;
                curl_setopt_array($curl, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => http_build_query($submission),
                    CURLOPT_COOKIEFILE => self::$fixture.'/cookies',
                    CURLOPT_TIMEOUT => 90,
                ]);
                curl_multi_add_handle($multi, $curl);
                $handles[] = $curl;
            }
            do {
                curl_multi_exec($multi, $active);
                if ($active) {
                    curl_multi_select($multi, 1);
                }
            } while ($active);

            $statuses = array_map(fn ($curl) => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $handles);
            self::assertSame(1, count(array_filter($statuses, fn ($status) => $status === 200)), implode(', ', $statuses));
            self::assertCount(1, array_filter($statuses, fn ($status) => in_array($status, [404, 405, 409], true)), implode(', ', $statuses));
            $database = new \PDO('sqlite:'.self::$fixture.'/storage/app/private/linkpilot.sqlite');
            self::assertSame(1, (int) $database->query('SELECT COUNT(*) FROM users')->fetchColumn());
        } finally {
            foreach ($handles as $curl) {
                curl_multi_remove_handle($multi, $curl);
            }
            $server->stop();
        }
    }

    public function test_a_concurrent_submission_cannot_pass_the_private_installation_lock(): void
    {
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(200, $page['status']);
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));

        $lock = fopen(self::$fixture.'/storage/app/private/installer.lock', 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $response = $this->request('POST', '/install', $this->validSubmission($token[1]));
            self::assertSame(409, $response['status']);
            self::assertFileDoesNotExist(self::$fixture.'/.env');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_publication_preflight_fails_closed_without_hard_links_or_write_access(): void
    {
        $script = <<<'PHP'
            function app() {
                return new class {
                    public function environmentFilePath() { return getcwd().'/.env'; }
                };
            }
            require $argv[1];
            echo (new App\Services\Installation\InstallationReadiness)->canPublishEnvironment() ? 'ready' : 'blocked';
        PHP;
        $service = self::$fixture.'/app/Services/Installation/InstallationReadiness.php';

        $ready = new Process([PHP_BINARY, '-n', '-r', $script, $service], self::$fixture);
        $ready->mustRun();
        self::assertSame('ready', $ready->getOutput());
        self::assertFileDoesNotExist(self::$fixture.'/.env');

        $noLinks = new Process([PHP_BINARY, '-n', '-d', 'disable_functions=link', '-r', $script, $service], self::$fixture);
        $noLinks->mustRun();
        self::assertSame('blocked', $noLinks->getOutput());

        chmod(self::$fixture, 0500);
        try {
            $unwritable = new Process([PHP_BINARY, '-n', '-r', $script, $service], self::$fixture);
            $unwritable->mustRun();
            self::assertSame('blocked', $unwritable->getOutput());
        } finally {
            chmod(self::$fixture, 0700);
        }
    }

    public function test_readiness_reports_missing_extensions_and_database_driver(): void
    {
        $script = <<<'PHP'
            function storage_path($path) { return getcwd().'/storage/'.$path; }
            function public_path($path) { return getcwd().'/public/'.$path; }
            function app() {
                return new class {
                    public function bootstrapPath($path) { return getcwd().'/bootstrap/'.$path; }
                    public function environmentFilePath() { return getcwd().'/.env'; }
                };
            }
            require $argv[1];
            echo json_encode((new App\Services\Installation\InstallationReadiness)->checks('mysql'));
        PHP;
        $process = new Process([PHP_BINARY, '-n', '-r', $script, self::$fixture.'/app/Services/Installation/InstallationReadiness.php'], self::$fixture);
        $process->mustRun();
        $checks = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        self::assertFalse($checks['extensions']['ready']);
        self::assertFalse($checks['database']['ready']);
        self::assertStringContainsString('Missing:', $checks['extensions']['detail']);
    }

    public function test_an_existing_environment_file_never_opens_the_installer(): void
    {
        $environment = 'APP_KEY=base64:'.base64_encode(str_repeat('x', 32))."\nDB_CONNECTION=sqlite\nDB_DATABASE=/missing/installation.sqlite\n";
        file_put_contents(self::$fixture.'/.env', $environment);
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));

        $response = $this->request('GET', '/install');
        self::assertNotSame(200, $response['status']);
        self::assertStringNotContainsString('Prepare your setup key', $response['body']);
        self::assertSame($environment, file_get_contents(self::$fixture.'/.env'));
    }

    /** @param list<string> $environment */
    private function startServer(string $address, array $environment = []): Process
    {
        $server = new Process([
            '/usr/bin/env', '-i', 'PATH='.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
            'HOME='.self::$fixture, ...$environment, PHP_BINARY, '-S', $address, '-t', 'public', 'public/index.php',
        ], self::$fixture, timeout: 120);
        $server->start();
        $port = (int) substr(strrchr($address, ':'), 1);
        $deadline = microtime(true) + 10;
        do {
            $connection = @fsockopen('127.0.0.1', $port, $errorNumber, $errorMessage, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return $server;
            }
            usleep(20000);
        } while (microtime(true) < $deadline && $server->isRunning());

        $server->stop();
        self::fail('The isolated HTTP server did not start: '.$server->getErrorOutput());
    }

    private function assertAdministratorCanSignIn(): void
    {
        $login = $this->request('GET', '/login');
        self::assertSame(200, $login['status']);
        $cookies = file(self::$fixture.'/cookies', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($cookies);
        $xsrf = null;
        foreach ($cookies as $line) {
            $parts = explode("\t", $line);
            if (count($parts) === 7 && $parts[2] === '/' && $parts[5] === 'XSRF-TOKEN') {
                $xsrf = rawurldecode($parts[6]);
            }
        }
        self::assertNotNull($xsrf);
        $signIn = $this->request('POST', '/login', ['email' => 'owner@example.test', 'password' => 'SecretAdminPass123!'], ['X-XSRF-TOKEN: '.$xsrf]);
        self::assertSame(302, $signIn['status']);
        $admin = $this->request('GET', '/admin');
        self::assertSame(302, $admin['status']);
        self::assertStringContainsString('/admin/users', $admin['headers']);
        self::assertSame(200, $this->request('GET', '/admin/users')['status']);
    }

    /** @return array{status: int, headers: string, body: string} */
    private function installSqlite(string $siteName): array
    {
        file_put_contents(self::$fixture.'/storage/app/private/installer.key', str_repeat('a', 64));
        $page = $this->request('GET', '/install');
        self::assertSame(200, $page['status']);
        self::assertSame(1, preg_match('/name="_token"\s+value="([^"]+)"/', $page['body'], $token));
        $submission = $this->validSubmission($token[1]);
        $submission['site_name'] = $siteName;

        return $this->request('POST', '/install', $submission);
    }

    private function reopenedAppName(): mixed
    {
        return $this->reopenedConfig('app.name');
    }

    private function reopenedConfig(string $key): mixed
    {
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo json_encode(config($argv[1]), JSON_THROW_ON_ERROR);
        PHP;
        $process = new Process(['/usr/bin/env', '-i', 'PATH='.(getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'), 'HOME='.self::$fixture, PHP_BINARY, '-r', $script, $key], self::$fixture);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    private function validSubmission(string $token): array
    {
        return [
            '_token' => $token,
            'setup_key' => str_repeat('a', 64),
            'site_name' => 'My publishing site',
            'site_url' => $this->origin,
            'db_driver' => 'sqlite',
            'admin_name' => 'Site owner',
            'admin_email' => 'owner@example.test',
            'admin_password' => 'SecretAdminPass123!',
            'admin_password_confirmation' => 'SecretAdminPass123!',
        ];
    }

    /** @param array<string, string>|null $data
     * @return array{status: int, headers: string, body: string}
     */
    private function request(string $method, string $path, ?array $data = null, array $headers = []): array
    {
        $curl = curl_init($this->origin.$path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_COOKIEFILE => self::$fixture.'/cookies',
            CURLOPT_COOKIEJAR => self::$fixture.'/cookies',
            CURLOPT_TIMEOUT => 90,
            CURLOPT_REFERER => $this->origin.'/install',
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($data !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
        }
        $response = curl_exec($curl);
        self::assertIsString($response, curl_error($curl));
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $curl = null;

        return ['status' => $status, 'headers' => substr($response, 0, $headerSize), 'body' => substr($response, $headerSize)];
    }
}
