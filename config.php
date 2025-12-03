<?php
/**
 * Shared database connection helper.
 * Adjust credentials to match your local MySQL setup.
 */

const DB_HOST = '127.0.0.1';
const DB_NAME = 'fitness_tracker';
const DB_USER = 'root';
const DB_PASS = '';

/**
 * Returns a PDO instance connected to MySQL using UTF-8.
 */
function get_db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', DB_HOST, DB_NAME);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    }

    return $pdo;
}


