<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Install LinkPilot</title>
    <style>
        :root { color-scheme: light; --page: #f5f5f5; --surface: #fff; --ink: #18181b; --muted: #52525b; --border: #92929b; --accent: #0a6fd0; --error: #a52226; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--page); color: var(--ink); font: 16px/1.5 -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        main { max-width: 800px; margin: 0 auto; padding: 40px 20px 64px; }
        h1 { font-size: 24px; line-height: 32px; margin: 0 0 8px; }
        h2, legend { font-size: 18px; line-height: 24px; font-weight: 600; margin: 0 0 12px; }
        p { margin: 0 0 16px; }
        .intro, .help { color: var(--muted); }
        .panel { background: var(--surface); border: 1px solid #dedee0; border-radius: 16px; margin-top: 24px; padding: 24px; }
        .checks { display: grid; gap: 8px; list-style: none; margin: 0; padding: 0; }
        .checks li { display: flex; gap: 12px; justify-content: space-between; }
        .status { font-weight: 600; white-space: nowrap; }
        .needs-attention, .error { color: var(--error); }
        .help, .error { font-size: 14px; line-height: 20px; margin: 4px 0 0; }
        code { overflow-wrap: anywhere; }
        fieldset { border: 0; margin: 0; min-width: 0; padding: 0; }
        fieldset + fieldset { margin-top: 24px; }
        .fields { display: grid; gap: 16px; }
        .field { min-width: 0; }
        label { display: block; font-weight: 600; margin-bottom: 8px; }
        input, select { width: 100%; min-height: 44px; border: 1px solid var(--border); border-radius: 8px; background: var(--surface); color: var(--ink); font: inherit; padding: 8px 12px; }
        [aria-invalid="true"] { border: 2px solid var(--error); }
        button { min-height: 44px; margin-top: 24px; padding: 8px 20px; border: 0; border-radius: 8px; background: var(--accent); color: white; font: inherit; font-weight: 600; cursor: pointer; }
        button:disabled { opacity: .65; cursor: wait; }
        a { color: #095cae; }
        :focus-visible { outline: 3px solid var(--accent); outline-offset: 3px; }
        .error-summary { border: 2px solid var(--error); border-radius: 8px; margin-bottom: 24px; padding: 16px; }
        .error-summary ul { margin: 8px 0 0; padding-left: 20px; }
        #server-database { margin: 16px 0 0; }
        [hidden] { display: none !important; }
        @media (min-width: 640px) { .fields.two-column { grid-template-columns: repeat(2, minmax(0, 1fr)); } .wide { grid-column: 1 / -1; } }
        @media (max-width: 480px) { main { padding: 24px 16px 48px; } .panel { padding: 20px; } button { width: 100%; } }
    </style>
</head>
<body>
<main>
    <h1>Install LinkPilot</h1>
    @if ($complete ?? false)
        <section class="panel" aria-labelledby="complete-heading">
            <h2 id="complete-heading">Installation complete</h2>
            <p>Your site and administrator account are ready</p>
            <a href="/login">Continue to sign in</a>
        </section>
    @else
    <p class="intro">Prepare your publishing site and create its first administrator</p>

    <section class="panel" aria-labelledby="readiness-heading">
        <h2 id="readiness-heading">Before you begin</h2>
        <ul class="checks">
            @foreach ($checks as $key => $check)
                <li><span>{{ $check['label'] }}</span><span id="readiness-{{ $key }}" class="status {{ $check['ready'] ? '' : 'needs-attention' }}">{{ $check['ready'] ? 'Ready' : 'Needs attention' }}</span></li>
                @if ($key === 'database')
                    <li class="help" id="database-driver-help" @if ($check['ready']) hidden @endif>The selected database needs its matching PDO driver.</li>
                @elseif (! $check['ready'])
                    <li class="help">{{ $check['detail'] }}</li>
                @endif
            @endforeach
        </ul>
    </section>

    @if (! $armed)
        <section class="panel" aria-labelledby="prepare-heading">
            <h2 id="prepare-heading">Prepare your setup key</h2>
            <p>Create a private file at <code>storage/app/private/installer.key</code> containing a freshly generated 64-character hexadecimal key. Keep this key private.</p>
            <p>To generate one on your server, run <code>php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'</code> and save the output in that file.</p>
            <p>Reload this page after creating the file.</p>
        </section>
    @else
        <form class="panel" method="post" action="/install">
            @csrf
            @if ($errors->any())
                <div class="error-summary" id="error-summary" role="alert" tabindex="-1" aria-labelledby="error-heading">
                    <h2 id="error-heading">Check the following details</h2>
                    <ul>
                        @foreach ($errors->getMessages() as $field => $messages)
                            @foreach ($messages as $message)
                                <li>@if ($field === 'installation'){{ $message }}@else<a href="#{{ $field }}">{{ $message }}</a>@endif</li>
                            @endforeach
                        @endforeach
                    </ul>
                </div>
            @endif

            @php
                $groups = [
                    'Site' => [
                        ['site_name', 'Site name', 'text', 'LinkPilot', 'organization'],
                        ['site_url', 'Site origin', 'url', $origin, 'url'],
                    ],
                    'Administrator' => [
                        ['admin_name', 'Name', 'text', '', 'name'],
                        ['admin_email', 'Email', 'email', '', 'email'],
                        ['admin_password', 'Password', 'password', '', 'new-password'],
                        ['admin_password_confirmation', 'Confirm password', 'password', '', 'new-password'],
                    ],
                ];
                $databaseFields = [
                    ['db_host', 'Database host', 'text', '127.0.0.1', 'off'],
                    ['db_port', 'Port', 'number', '3306', 'off'],
                    ['db_database', 'Database name', 'text', '', 'off'],
                    ['db_username', 'Database user', 'text', '', 'off'],
                    ['db_password', 'Database password', 'password', '', 'new-password'],
                ];
            @endphp

            <fieldset>
                <legend>Setup authorization</legend>
                <div class="field">
                    <label for="setup_key">Setup key</label>
                    <input id="setup_key" name="setup_key" type="password" autocomplete="off" aria-describedby="setup-key-help" required>
                    <p class="help" id="setup-key-help">Enter the key stored in your private installer.key file</p>
                </div>
            </fieldset>

            @foreach ($groups as $heading => $fields)
                @if ($heading === 'Administrator')
                    <fieldset>
                        <legend>Database</legend>
                        <label for="db_driver">Database engine</label>
                        <select id="db_driver" name="db_driver" data-sqlite-ready="{{ in_array('sqlite', $drivers, true) ? 'true' : 'false' }}" data-mysql-ready="{{ in_array('mysql', $drivers, true) ? 'true' : 'false' }}" aria-invalid="{{ $errors->has('db_driver') ? 'true' : 'false' }}" @if ($errors->has('db_driver')) aria-describedby="db_driver-error" @endif>
                            @foreach (['sqlite' => 'SQLite', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('db_driver', 'sqlite') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('db_driver') <p class="error" id="db_driver-error">{{ $message }}</p> @enderror
                        <p class="help">Use a new, dedicated database. SQLite is stored in private application storage.</p>
                        <div id="server-database" class="fields two-column">
                            @foreach ($databaseFields as [$key, $label, $type, $default, $autocomplete])
                                <div class="field">
                                    <label for="{{ $key }}">{{ $label }}</label>
                                    <input id="{{ $key }}" name="{{ $key }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}" @if ($type !== 'password') value="{{ old($key, $default) }}" @endif aria-invalid="{{ $errors->has($key) ? 'true' : 'false' }}" @if ($errors->has($key)) aria-describedby="{{ $key }}-error" @endif>
                                    @error($key) <p class="error" id="{{ $key }}-error">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
                <fieldset>
                    <legend>{{ $heading }}</legend>
                    <div class="fields two-column">
                        @foreach ($fields as [$key, $label, $type, $default, $autocomplete])
                            <div class="field">
                                <label for="{{ $key }}">{{ $label }}</label>
                                <input id="{{ $key }}" name="{{ $key }}" type="{{ $type }}" autocomplete="{{ $autocomplete }}" @if ($type !== 'password') value="{{ old($key, $default) }}" @endif required aria-invalid="{{ $errors->has($key) ? 'true' : 'false' }}" @if ($errors->has($key)) aria-describedby="{{ $key }}-error" @endif>
                                @error($key) <p class="error" id="{{ $key }}-error">{{ $message }}</p> @enderror
                            </div>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <button type="submit">Install LinkPilot</button>
        </form>
        <script>
            const engine = document.getElementById('db_driver');
            const serverFields = document.getElementById('server-database');
            function updateDatabaseFields() {
                const sqlite = engine.value === 'sqlite';
                const ready = (sqlite ? engine.dataset.sqliteReady : engine.dataset.mysqlReady) === 'true';
                const status = document.getElementById('readiness-database');
                status.textContent = ready ? 'Ready' : 'Needs attention';
                status.classList.toggle('needs-attention', !ready);
                document.getElementById('database-driver-help').hidden = ready;
                serverFields.hidden = sqlite;
                serverFields.querySelectorAll('input').forEach((input) => { input.disabled = sqlite; });
            }
            engine.addEventListener('change', updateDatabaseFields);
            updateDatabaseFields();
            document.getElementById('error-summary')?.focus();
            const form = document.querySelector('form');
            const submit = form.querySelector('button[type="submit"]');
            form.addEventListener('submit', () => {
                submit.disabled = true;
                submit.textContent = 'Installing…';
            });
            window.addEventListener('pageshow', () => {
                submit.disabled = false;
                submit.textContent = 'Install LinkPilot';
            });
        </script>
    @endif
    @endif
</main>
</body>
</html>
