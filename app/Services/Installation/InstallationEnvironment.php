<?php

namespace App\Services\Installation;

use Dotenv\Dotenv;
use Illuminate\Support\Env;
use RuntimeException;

final class InstallationEnvironment
{
    /** @param array<string, string|bool> $values */
    public function serialize(array $values): string
    {
        $lines = [];
        foreach ($values as $name => $value) {
            if (is_bool($value)) {
                $lines[] = $name.'='.($value ? 'true' : 'false');

                continue;
            }

            $literal = $this->needsLaravelQuoting($value) ? "'".$value."'" : $value;
            $escaped = strtr($literal, [
                '\\' => '\\\\', '"' => '\\"', '$' => '\\$',
                "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\f" => '\\f', "\v" => '\\v',
            ]);
            $lines[] = $name.'="'.$escaped.'"';
        }

        $contents = implode("\n", $lines)."\n";
        $parsed = Dotenv::parse($contents);
        foreach ($values as $name => $expected) {
            if (! array_key_exists($name, $parsed)) {
                throw new RuntimeException('An environment value could not be represented safely.');
            }
            $probe = 'LINKPILOT_SETUP_VERIFY_'.strtoupper(bin2hex(random_bytes(12)));
            $_ENV[$probe] = $parsed[$name];
            try {
                if (Env::get($probe) !== $expected) {
                    throw new RuntimeException('An environment value could not be represented safely.');
                }
            } finally {
                unset($_ENV[$probe]);
            }
        }

        return $contents;
    }

    private function needsLaravelQuoting(string $value): bool
    {
        return in_array(strtolower($value), ['true', '(true)', 'false', '(false)', 'empty', '(empty)', 'null', '(null)'], true)
            || preg_match('/\A([\'"])(.*)\1\z/', $value) === 1;
    }
}
