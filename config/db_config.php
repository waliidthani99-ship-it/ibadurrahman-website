<?php
require_once __DIR__ . '/env.php';

function getDbConnection() {
    // Environment variables let Render use a managed/external MySQL instance.
    // Local defaults keep the existing XAMPP-style setup working unchanged.
    $host    = env('DB_HOST', '127.0.0.1');
    $port    = (int)env('DB_PORT', '3306');
    $dbname  = env('DB_NAME', 'madrasatul_ibadu_rahman');
    $username = env('DB_USER', 'root');
    $password = env('DB_PASS', '');
    $charset = 'utf8mb4';

    $dsn = "mysql:host=$host;port=$port;dbname=$dbname;charset=$charset";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    // Throw instead of die(): API callers must always receive valid JSON.
    return new PDO($dsn, $username, $password, $options);
}
