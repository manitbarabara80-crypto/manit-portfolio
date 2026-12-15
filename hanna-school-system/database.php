<?php
declare(strict_types=1);

function database(): PDO
{
    $configFile = __DIR__ . '/database.php.local';
    if (!is_file($configFile)) {
        throw new RuntimeException('Database configuration is missing.');
    }

    $config = require $configFile;
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $config['host'],
        $config['port'],
        $config['database']
    );

    return new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
