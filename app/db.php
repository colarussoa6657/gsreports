<?php
declare(strict_types=1);

function databasePath(): string
{
    return getenv('GSREPORTS_DB') ?: dirname(__DIR__) . '/var/reporting.sqlite';
}

function localSetup(): bool
{
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
        && in_array(strtolower(parse_url('http://'.($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST) ?: ''), ['localhost','127.0.0.1','[::1]'], true);
}

function database(bool $create = false): PDO
{
    $path = databasePath();
    if (!$create && !is_file($path)) {
        throw new RuntimeException('Run the importer first.');
    }
    if ($create && !is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout=30000');
    if ($create) {
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
    } else {
        $db->exec('PRAGMA query_only=ON');
    }
    return $db;
}
