<?php
declare(strict_types=1);

/**
 * Smart Building Management - PDO MySQL Database Connection
 */

define('DB_HOST', getenv('RENTEASE_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('RENTEASE_DB_PORT') ?: '3306');
define('DB_NAME', getenv('RENTEASE_DB_NAME') ?: 'rentease_db');
define('DB_USER', getenv('RENTEASE_DB_USER') ?: 'root');
define('DB_PASS', getenv('RENTEASE_DB_PASS') !== false ? getenv('RENTEASE_DB_PASS') : '');
define('DB_CHARSET', 'utf8mb4');

/**
 * Returns a shared PDO database instance using prepared statements.
 */
function get_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $ex) {
        error_log('Smart Building Management DB Connection Error: ' . $ex->getMessage());
        http_response_code(500);
        exit('Database connection failed. Please ensure MySQL is running and rentease_db has been imported.');
    }

    return $pdo;
}
