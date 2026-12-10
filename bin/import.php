<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/app/import.php';
try {
    if (count($argv)<3) throw new RuntimeException('Usage: php bin/import.php TYPE PATH [START END]');
    [, $kind, $path] = $argv;
    $db = database(true);
    $db->exec('BEGIN IMMEDIATE');
    if ($kind==='snapshots') {
        importDirectory($db,$path);
    } else {
        importLedger($db,$kind,$path,array_slice($argv,3));
    }
    $db->exec('COMMIT');
    echo "Imported $kind.\n";
} catch (Throwable $e) {
    if (isset($db)) { try { $db->exec('ROLLBACK'); } catch (PDOException) {} }
    fwrite(STDERR,$e->getMessage()."\n"); exit(1);
}
