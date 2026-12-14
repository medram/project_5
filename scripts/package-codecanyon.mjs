#!/usr/bin/env node
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, statSync } from 'node:fs';
import { basename, dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const manifestFile = join(root, 'app/Services/Installation/ReleaseManifest.php');
const version = readFileSync(manifestFile, 'utf8').match(/VERSION = '([^']+)'/)?.[1];

if (!version) {
    console.error('Could not read ReleaseManifest::VERSION.');
    process.exit(1);
}

const output = resolve(process.argv[2] ?? join(root, 'dist', `linkpilot-${version}-codecanyon.zip`));
const outputDirectory = dirname(output);
mkdirSync(outputDirectory, { recursive: true });

function has(command) {
    return spawnSync('sh', ['-c', `command -v ${command} >/dev/null 2>&1`]).status === 0;
}

function run(command, arguments_) {
    console.log(`+ ${[command, ...arguments_].join(' ')}`);
    const result = spawnSync(command, arguments_, { cwd: root, stdio: 'inherit' });
    if (result.error) {
        console.error(result.error.message);
        process.exit(1);
    }
    if (result.status !== 0) {
        process.exit(result.status ?? 1);
    }
}

const geolite = join(root, 'uploads', 'GeoLite2-City.mmdb');
if (!existsSync(geolite) || statSync(geolite).size < 1_000_000) {
    const envFile = join(root, '.env');
    const hasKey = Boolean(process.env.MAXMIND_LICENSE_KEY)
        || (existsSync(envFile) && /^MAXMIND_LICENSE_KEY=\S+/m.test(readFileSync(envFile, 'utf8')));

    if (hasKey) {
        console.log('GeoLite2 database is missing; downloading it with the same updater.');
        run('bash', [join(root, 'scripts/update-geolite.sh')]);
    } else {
        console.warn('GeoLite2 database is missing and MAXMIND_LICENSE_KEY is not set; packaging continues without it.');
    }
}

if (['php', 'composer', 'npm', 'node', 'zip'].every(has)) {
    run('bash', [join(root, 'scripts/package-codecanyon.sh'), output]);
} else if (has('docker')) {
    const image = 'linkpilot-codecanyon-builder';
    console.log('PHP, Composer or zip is missing locally; using a disposable Docker builder.');

    run('docker', [
        'build', '--quiet',
        '--file', join(root, 'docker/php/Dockerfile'),
        '--tag', image,
        join(root, 'docker'),
    ]);

    const user = typeof process.getuid === 'function' && typeof process.getgid === 'function'
        ? ['--user', `${process.getuid()}:${process.getgid()}`]
        : [];

    run('docker', [
        'run', '--rm',
        ...user,
        '--volume', `${root}:/source:ro`,
        '--volume', `${outputDirectory}:/out`,
        '--env', 'HOME=/tmp/home',
        '--env', 'COMPOSER_HOME=/tmp/home/.composer',
        '--env', 'npm_config_cache=/tmp/home/.npm',
        '--workdir', '/source',
        '--entrypoint', 'bash',
        image,
        '-c', 'mkdir -p "$HOME" && cd /source && bash scripts/package-codecanyon.sh "$1"',
        '_',
        `/out/${basename(output)}`,
    ]);
} else {
    console.error('Install PHP 8.4+, Composer, Node 22 and zip, or install Docker, then rerun npm run package:codecanyon.');
    process.exit(1);
}

if (!existsSync(output)) {
    console.error(`The packager finished without creating ${output}.`);
    process.exit(1);
}

const megabytes = (statSync(output).size / 1024 / 1024).toFixed(1);
console.log(`CodeCanyon archive: ${output} (${megabytes} MB)`);
