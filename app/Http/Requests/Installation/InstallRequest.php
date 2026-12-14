<?php

namespace App\Http\Requests\Installation;

use App\Concerns\PasswordValidationRules;
use App\Services\Domains\HostNormalizer;
use App\Services\Installation\InstallationState;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class InstallRequest extends FormRequest
{
    use PasswordValidationRules;

    public function authorize(): bool
    {
        $provided = $this->input('setup_key');
        $key = app(InstallationState::class)->setupKey();

        return is_string($provided) && $key !== null && hash_equals($key, $provided);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'setup_key' => ['required', 'string'],
            'site_name' => ['required', 'string', 'max:120'],
            'site_url' => ['required', 'string', 'max:2048'],
            'db_driver' => ['required', Rule::in(['sqlite', 'mysql', 'mariadb'])],
            'db_host' => ['exclude_if:db_driver,sqlite', 'required', 'string', 'max:253', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || app(HostNormalizer::class)->normalizeHostname($value) === null) {
                    $fail('Enter a valid database hostname or IP address.');
                }
            }],
            'db_port' => ['exclude_if:db_driver,sqlite', 'required', 'integer', 'between:1,65535'],
            'db_database' => ['exclude_if:db_driver,sqlite', 'required', 'string', 'regex:/\A[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}\z/'],
            'db_username' => ['exclude_if:db_driver,sqlite', 'required', 'string', 'max:191', 'not_regex:/[\x00-\x1F\x7F]/'],
            'db_password' => ['exclude_if:db_driver,sqlite', 'nullable', 'string', 'max:1024'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'email', 'max:255'],
            'admin_password' => $this->passwordRules(),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'site_url' => 'site origin',
            'db_driver' => 'database engine',
            'db_host' => 'database host',
            'db_port' => 'database port',
            'db_database' => 'database name',
            'db_username' => 'database user',
            'db_password' => 'database password',
            'admin_name' => 'administrator name',
            'admin_email' => 'administrator email',
            'admin_password' => 'administrator password',
        ];
    }

    /** @return array<int, Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $origin = $this->input('site_url');
            if (is_string($origin) && ! $this->matchesRequestOrigin($origin)) {
                $validator->errors()->add('site_url', 'Enter the same site origin as this setup page, without a path.');
            }
        }];
    }

    private function matchesRequestOrigin(string $origin): bool
    {
        $parts = parse_url($origin);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true) || $scheme !== $this->getScheme()) {
            return false;
        }

        $normalizer = app(HostNormalizer::class);
        $inputAuthority = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $input = $normalizer->parseAuthority($inputAuthority);
        $current = $normalizer->parseAuthority($this->getHttpHost());
        if ($input === null || $current === null) {
            return false;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;

        return $input['hostname'] === $current['hostname']
            && ($input['port'] ?? $defaultPort) === ($current['port'] ?? $defaultPort);
    }
}
