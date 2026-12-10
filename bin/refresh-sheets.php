<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/app/sheets.php';
try { refreshSheets(database(true)); echo "Reference sheets refreshed.\n"; }
catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
