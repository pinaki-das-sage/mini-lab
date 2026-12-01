<?php
/**
 * Purpose: Reads simple project environment settings without exposing credentials to the browser.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

/**
 * Reads KEY=value lines. Values are literal; matching outer quotes are optional.
 * A missing file is allowed when settings are supplied by the process environment.
 *
 * @return array<string, string>
 */
function intelliFlowReadEnvFile(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('Cannot read the project .env file.');
    }

    $settings = [];
    foreach ($lines as $index => $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }

        $separator = strpos($line, '=');
        $name = $separator === false ? '' : trim(substr($line, 0, $separator));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) || array_key_exists($name, $settings)) {
            throw new RuntimeException('Invalid or duplicate setting in .env on line ' . ($index + 1) . '.');
        }

        $value = trim(substr($line, $separator + 1));
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            if (strlen($value) < 2 || substr($value, -1) !== $value[0]) {
                throw new RuntimeException('Unclosed quoted value in .env on line ' . ($index + 1) . '.');
            }
            $value = substr($value, 1, -1);
        }
        $settings[$name] = $value;
    }

    return $settings;
}

/** Process environment settings take precedence, including intentionally empty values. */
function intelliFlowEnv(string $name, string $default = ''): string
{
    $value = getenv($name);
    if ($value !== false) {
        return $value;
    }

    static $settings = null;
    if ($settings === null) {
        $settings = intelliFlowReadEnvFile(dirname(__DIR__, 3) . '/.env');
    }

    return $settings[$name] ?? $default;
}
