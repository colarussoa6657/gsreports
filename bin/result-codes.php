<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/db.php';
try {
    $db=database();
    $sql=<<<'SQL'
SELECT e.campaign,e.code,r.dial,r.delivery,COUNT(*) records
FROM events e LEFT JOIN rules r ON e.campaign=r.campaign AND e.code=r.code
GROUP BY e.campaign,e.code ORDER BY e.campaign,records DESC,e.code
SQL;
    fputcsv(STDOUT,['Campaign','ResultCode','Dial','Deliverable','ActivityRecords'],',','"','');
    foreach ($db->query($sql) as $r) fputcsv(STDOUT,array_values($r),',','"','');
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
