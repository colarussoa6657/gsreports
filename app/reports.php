<?php
declare(strict_types=1);

// Aggregate in SQL before joining labor and activity; joining raw events to shifts multiplies both.
function dailyFacts(PDO $db, string $first, string $last): array
{
    $sql = <<<'SQL'
WITH activity AS (
 SELECT COALESCE(a.client,e.campaign) client,e.caller,e.day,MAX(e.username) username,
        COUNT(*) events,SUM(COALESCE(r.dial,f.dial,0)) dials,SUM(COALESCE(r.delivery,f.delivery,0)) deliveries,
        COUNT(*)-COUNT(COALESCE(r.dial,f.dial)) missing_dial, COUNT(*)-COUNT(COALESCE(r.delivery,f.delivery)) missing_delivery,0 actual,0 scheduled
 FROM events e LEFT JOIN aliases a ON a.campaign=e.campaign
 LEFT JOIN rules r ON r.campaign=e.campaign AND r.code=e.code
 LEFT JOIN rules f ON f.campaign=e.campaign AND f.code='*'
 WHERE e.day BETWEEN ? AND ? GROUP BY 1,2,3
 UNION ALL
 SELECT client,caller,day,'',0,0,0,0,0,
        SUM(CASE WHEN kind='actual' THEN hours ELSE 0 END),
        SUM(CASE WHEN kind='scheduled' THEN hours ELSE 0 END)
 FROM time_entries WHERE day BETWEEN ? AND ? GROUP BY client,caller,day
)
SELECT client,caller,day,MAX(username) username,SUM(events) events,SUM(dials) dials,
 SUM(deliveries) deliveries,SUM(missing_dial) missing_dial,SUM(missing_delivery) missing_delivery,SUM(actual) actual,SUM(scheduled) scheduled
FROM activity GROUP BY client,caller,day
SQL;
    $q=$db->prepare($sql);
    $q->execute([$first,$last,$first,$last]);
    return $q->fetchAll();
}

function bucket(): array
{
    return array_fill_keys(['events','dials','deliveries','missing_dial','missing_delivery','actual','scheduled'],0);
}
function addFacts(array &$totals, array $r): void
{
    foreach ($totals as $key=>$v) $totals[$key]+=$r[$key];
}
function addGroup(array &$groups, string $key, array $r): void
{
    $groups[$key] ??= bucket();
    addFacts($groups[$key],$r);
}
function ratio(?float $a, ?float $b): ?float
{
    return $a!==null && $b>0 ? $a/$b : null;
}
function covers(array $coverage,string $kind,string $first,string $last): bool
{
    return isset($coverage[$kind]) && $coverage[$kind]['first']<=$first && $coverage[$kind]['last']>=$last;
}
function metrics(array $r,bool $actual,bool $scheduled): array
{
    $d=$r['missing_delivery'] ? null : $r['deliveries'];
    $calls=$r['missing_dial'] ? null : $r['dials'];
    $h=$actual ? $r['actual'] : null;
    return ['hours'=>$h,'deliveries'=>$d,'hpd'=>ratio($h,$d),'dials'=>$calls,'dph'=>ratio($calls,$h),
        'scheduled'=>$scheduled ? $r['scheduled'] : null,'events'=>$r['events']];
}
function keyed(PDO $db,string $table,string $key): array
{
    return array_column($db->query("SELECT * FROM $table")->fetchAll(),null,$key);
}
function selected(array $row,array $filter,array $keys): bool
{
    foreach ($keys as $k) if (($filter[$k]??'')!=='' && ($row[$k]??'')!==$filter[$k]) return false;
    return true;
}
function loadReport(PDO $db,string $view,string $from,string $to,array $filters): array
{
    $clients=keyed($db,'clients','client');
    $callers=keyed($db,'callers','caller');
    $coverage=keyed($db,'coverage','kind');
    $contracts=$db->query('SELECT * FROM contracts ORDER BY billed,month')->fetchAll();
    $sources=$db->query("SELECT DISTINCT COALESCE(a.client,s.campaign) client FROM snapshots s LEFT JOIN aliases a ON a.campaign=s.campaign WHERE kind='events'")->fetchAll(PDO::FETCH_COLUMN);
    $known=array_fill_keys($sources,true);
    $clientNames=array_unique(array_merge(array_keys($clients),$sources,array_column($contracts,'client'),
        $db->query('SELECT DISTINCT client FROM time_entries')->fetchAll(PDO::FETCH_COLUMN)));
    sort($clientNames,SORT_NATURAL|SORT_FLAG_CASE);
    $pickClient=fn($name)=>selected(($clients[$name]??[])+['client'=>$name],$filters,['client','manager','status','type']);
    $allowed=array_fill_keys(array_filter($clientNames,$pickClient),true);
    $cycles=[]; $planned=[]; $monthly=[]; $byCaller=[]; $byClient=[]; $current=[]; $labels=[]; $all=bucket();
    $overview=$view==='clients';
    foreach ($contracts as $c) {
        if (!isset($allowed[$c['client']])) continue;
        if ($c['billed']<=$to) $cycles[$c['client']][]=$c;
        $month=substr($c['month'],0,7);
        if ($month>=substr($from,0,7) && $month<=substr($to,0,7) && $c['hours']!==null)
            $planned[$month]=($planned[$month]??0)+$c['hours'];
    }
    $earliest=[];
    foreach (dailyFacts($db,$overview?'0001-01-01':$from,$to) as $r) {
        $name=$r['client']; $id=$r['caller'];
        if (!isset($allowed[$name])) continue;
        $caller=$callers[$id]??[];
        if (!selected(['caller'=>$id,'caller_status'=>$caller['status']??''],$filters,['caller','caller_status'])) continue;
        $labels[$id]=($caller['label']??'') ?: ($r['username'] ?: ($labels[$id]??$id));
        $earliest[$name]=min($earliest[$name]??$r['day'],$r['day']);
        addFacts($all,$r); addGroup($byCaller,$id,$r); addGroup($byClient,$name,$r);
        addGroup($monthly,substr($r['day'],0,7),$r);
        $history=$cycles[$name]??[];
        if ($history && $r['day'] >= $history[array_key_last($history)]['billed']) addGroup($current,$name,$r);
    }
    $actual=covers($coverage,'actual',$from,$to); $scheduled=covers($coverage,'scheduled',$from,$to);
    return compact('clients','callers','coverage','clientNames','allowed','known','cycles','planned','monthly','byCaller','byClient','current','labels','all','earliest','actual','scheduled');
}
