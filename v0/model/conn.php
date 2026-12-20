<?php

/**
 * Loads the optional project-root .env file and creates a MySQL connection.
 * Process environment variables take precedence over values in .env.
 */
function createDatabaseConnection(): mysqli
{
    $envFile = dirname(__DIR__, 2) . '/.env';

    if (is_readable($envFile)) {
        $fileValues = parse_ini_file($envFile, false, INI_SCANNER_RAW);
        if ($fileValues !== false) {
            foreach ($fileValues as $key => $value) {
                if (getenv($key) === false) {
                    putenv($key . '=' . $value);
                    $_ENV[$key] = $value;
                }
            }
        }
    }

    $host = getenv('DB_HOST') ?: 'localhost';
    $user = getenv('DB_USER');
    $password = getenv('DB_PASSWORD');
    $database = getenv('DB_NAME') ?: 'ml_structure';

    if ($user === false || $password === false) {
        throw new RuntimeException(
            'Database configuration missing. Set DB_USER and DB_PASSWORD in the environment or project .env file.'
        );
    }

    return new mysqli($host, $user, $password, $database);
}
