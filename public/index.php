<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/db.php';
require dirname(__DIR__).'/app/reports.php';

function esc(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function fmt(mixed $v,int $digits=0): string { return $v===null ? '—' : number_format((float)$v,$digits); }
function input(string $k,string $default=''): string { return isset($_GET[$k]) && is_string($_GET[$k]) ? $_GET[$k] : $default; }
function dayInput(string $key,string $default): string {
    $s=input($key,$default); $v=DateTimeImmutable::createFromFormat('!Y-m-d',$s);
    return $v && $v->format('Y-m-d')===$s ? $s : $default;
}
function filterBox(string $key,string $title,array $pairs): void {
    echo '<label>'.esc($title).'<select name="'.esc($key).'"><option value="">All</option>';
    foreach ($pairs as $id=>$label) if ((string)$id!=='') echo '<option value="'.esc($id).'"'.(input($key)===(string)$id?' selected':'').'>'.esc($label).'</option>';
    echo '</select></label>';
}
function choices(array $values): array {
    $values=array_unique(array_filter($values,fn($v)=>$v!==null && $v!==''));
    natcasesort($values); return array_combine($values,$values);
}
function table(array $headers,array $rows): void {
    echo '<div class="scroll"><table><thead><tr>';
    foreach ($headers as $h) echo '<th>'.esc($h).'</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) { echo '<tr>'; foreach ($row as $v) echo '<td>'.esc($v).'</td>'; echo '</tr>'; }
    if (!$rows) echo '<tr><td colspan="'.count($headers).'">No matching records.</td></tr>';
    echo '</tbody></table></div>';
}
function metricCells(array $m): array {
    return [fmt($m['hours'],2),fmt($m['deliveries']),fmt($m['hpd'],2),fmt($m['dials']),fmt($m['dph'],2),fmt($m['events'])];
}
function cards(array $items): void {
    echo '<section class="cards">'; foreach($items as $k=>$v) echo '<div><small>'.esc($k).'</small><strong>'.esc($v).'</strong></div>'; echo '</section>';
}
function guardedMetrics(array $r,bool $actual,bool $scheduled,bool $history): array {
    $m=metrics($r,$actual,$scheduled);
    if (!$history) foreach (['deliveries','hpd','dials','dph'] as $k) $m[$k]=null;
    return $m;
}
$views=['summary'=>'Caller Summary','performance'=>'Caller Performance','trends'=>'Monthly Trends','clients'=>'Client Overview'];
$view=input('view','summary'); if (!isset($views[$view])) $view='summary';
$today=new DateTimeImmutable('today'); $yesterday=$today->modify('-1 day')->format('Y-m-d');
$callerView=in_array($view,['summary','performance'],true);
$from=dayInput('from',$callerView?$yesterday:$today->modify('first day of this month')->format('Y-m-d'));
$to=dayInput('to',$callerView?$yesterday:$today->format('Y-m-d'));
$filters=[]; foreach (['manager','status','client','type','caller_status','caller'] as $k) $filters[$k]=input($k);
if (!$callerView) $filters['caller_status']=$filters['caller']='';
$error=null;
try {
    if ($view!=='clients' && $to<$from) throw new InvalidArgumentException('End date must follow start date.');
    $db=database(); $report=loadReport($db,$view,$from,$to,$filters); extract($report,EXTR_SKIP);
} catch (Throwable $e) {
    $error=$e instanceof InvalidArgumentException ? $e->getMessage() : 'Reporting data unavailable. Check the database path and run the importer.';
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $error='PHP needs the PDO SQLite driver. In XAMPP, enable extension=pdo_sqlite in Apache’s PHP configuration and restart Apache.';
    } elseif (!is_file(databasePath())) {
        $error='Load your first VanillaSoft export to create the reporting database.';
    }
    http_response_code($e instanceof InvalidArgumentException?400:503);
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=esc($views[$view])?> · GenSales</title><link rel="stylesheet" href="report.css"></head><body>
<header><b>GenSales</b><span>Reporting</span></header><nav><?php foreach($views as $id=>$label): ?><a <?= $id===$view?'aria-current="page"':'' ?> href="?<?=esc(http_build_query(array_filter(array_merge($filters,['view'=>$id,'from'=>$from,'to'=>$to]),fn($v)=>$v!=='')))?>"><?=esc($label)?></a><?php endforeach ?></nav>
<main><h1><?=esc($views[$view])?></h1><?php if (localSetup()): ?><p><a href="import.php">Import VanillaSoft exports</a></p><?php endif ?><?php if ($error): ?><p role="alert"><?=esc($error)?></p><?php else: ?>
<form method="get"><input type="hidden" name="view" value="<?=esc($view)?>"><?php
filterBox('manager','Account manager',choices(array_column($clients,'manager')));
filterBox('status','Client status',choices(array_column($clients,'status')));
filterBox('client','Client',choices($clientNames));
if ($callerView) {
    filterBox('caller_status','Caller status',choices(array_column($callers,'status')));
    $users=array_column($callers,'label','caller');
    foreach ($db->query("SELECT caller,MAX(username) label FROM events GROUP BY caller") as $u) $users[$u['caller']]??=$u['label'];
    asort($users,SORT_NATURAL|SORT_FLAG_CASE); filterBox('caller','Caller',$users);
} else filterBox('type','Billing type',choices(array_column($clients,'type')));
if ($view!=='clients'): ?><label>From<input type="date" name="from" value="<?=esc($from)?>"></label><?php endif ?>
<label><?=$view==='clients'?'As of':'Through'?><input type="date" name="to" value="<?=esc($to)?>"></label><button>Apply</button></form>
<?php
$history=$allowed && !array_diff_key($allowed,$known);
$total=guardedMetrics($all,$actual,$scheduled,(bool)$history);
if (!$actual && $view!=='clients') echo '<p class="notice">Actual hours are unavailable for part or all of this period. Import time worked to see hours and hourly rates.</p>';
if ($all['missing_dial'] || $all['missing_delivery']) echo '<p class="notice">Unclassified activity: '.fmt($all['missing_dial']).' records need a dial rule and '.fmt($all['missing_delivery']).' need a deliverable rule. Affected totals show a dash.</p>';
if (!$history && $allowed) echo '<p class="notice">Some selected clients have no linked activity snapshot. Check campaign aliases and export coverage.</p>';
$metricHeaders=['Hours worked','Deliverables','Hours / deliverable','Dials','Dials / hour','Activity records'];
if ($view==='summary') {
    $q=$db->prepare('SELECT COALESCE(a.client,e.campaign) client,e.caller,e.code,COUNT(*) n FROM events e LEFT JOIN aliases a ON a.campaign=e.campaign WHERE e.day BETWEEN ? AND ? GROUP BY 1,2,3');
    $q->execute([$from,$to]);
    $outcomes=[];
    foreach ($q as $row) {
        $id=$row['caller'];
        if (!isset($allowed[$row['client']]) || !selected(['caller'=>$id,'caller_status'=>$callers[$id]['status']??''],$filters,['caller','caller_status'])) continue;
        $code=$row['code'];
        $outcomes[$code]=($outcomes[$code]??0)+$row['n'];
    }
}
if ($callerView) {
    cards(array_combine($metricHeaders,metricCells($total)));
    $rows=[]; $points=[];
    if ($view==='summary') {
        uasort($byCaller,fn($a,$b)=>$b['events']<=>$a['events']);
        foreach ($byCaller as $id=>$r) $rows[]=array_merge([$labels[$id]?:'Unassigned'],metricCells(guardedMetrics($r,$actual,$scheduled,(bool)$history)));
        table(array_merge(['Caller'],$metricHeaders),$rows);
        arsort($outcomes);
        echo '<h2>Recorded outcomes</h2>';
        $detail=[];
        foreach ($outcomes as $code=>$n) $detail[]=[$code===''?'(blank)':$code,fmt($n)];
        table(['VanillaSoft result code','Activity records'],$detail);
    } else {
        foreach ($byCaller as $id=>$r) {
            $m=guardedMetrics($r,$actual,$scheduled,(bool)$history);
            if ($m['hpd']!==null && $m['dph']!==null) $points[]=[$labels[$id],$m['hpd'],$m['dph']];
        }
        echo '<h2>Caller productivity</h2>';
        if (!$points) echo '<p>No callers with worked hours and classified deliverables in this period.</p>';
        else {
            $mx=max(1,max(array_column($points,1))); $my=max(1,max(array_column($points,2)));
            echo '<svg class="plot" viewBox="0 0 700 185" role="img" aria-label="Caller productivity scatterplot"><path d="M45 10 V145 H680" fill="none" stroke="currentColor"/><text x="47" y="14">'.fmt($my,1).' dials/hour</text><text x="520" y="175">'.fmt($mx,1).' hours/deliverable</text>';
            foreach ($points as [$name,$x,$y]) echo '<circle cx="'.(48+610*$x/$mx).'" cy="'.(143-112*$y/$my).'" r="6"><title>'.esc($name.' · '.fmt($x,2).' hours/deliverable · '.fmt($y,2).' dials/hour').'</title></circle>';
            echo '</svg>';
        }
        echo '<h2>By client</h2>'; ksort($byClient,SORT_NATURAL|SORT_FLAG_CASE);
        foreach ($byClient as $name=>$r) $rows[]=array_merge([$name],metricCells(guardedMetrics($r,$actual,$scheduled,isset($known[$name]))));
        table(array_merge(['Client'],$metricHeaders),$rows);
    }
}
if ($view==='trends' || $view==='performance') {
    $rows=[]; $contractTotal=null;
    $chart=[];
    foreach (array_unique(array_merge(array_keys($monthly), $view==='trends'?array_keys($planned):[])) as $month) {
        $first=max($month.'-01',$from);
        $last=min((new DateTimeImmutable($month.'-01'))->format('Y-m-t'),$to);
        $m=guardedMetrics($monthly[$month]??bucket(),covers($coverage,'actual',$first,$last),covers($coverage,'scheduled',$first,$last),(bool)$history);
        $p=$planned[$month]??null;
        $chart[$month]=['Contract hours'=>$p,'Worked hours'=>$m['hours'],'Deliverables'=>$m['deliveries'],'Hours / deliverable'=>$m['hpd'],'Dials'=>$m['dials'],'Dials / hour'=>$m['dph']];
        if ($p!==null) $contractTotal=($contractTotal??0)+$p;
        $rows[$month]=array_merge([$month],$view==='trends'?[fmt($p,1),fmt($m['scheduled'],1),fmt($p!==null && $m['hours']!==null?$p-$m['hours']:null,1)]:[],metricCells($m));
    }
    ksort($rows);
    if ($view==='trends') cards(['Contract hours'=>fmt($contractTotal,1),'Scheduled hours'=>fmt($total['scheduled'],1),'Worked hours'=>fmt($total['hours'],1),'Deliverables'=>fmt($total['deliveries']),'Hours / deliverable'=>fmt($total['hpd'],2),'Dials / hour'=>fmt($total['dph'],2)]);
    ksort($chart);
    echo '<div class="charts">';
    foreach (($view==='trends'?['Contract hours','Worked hours','Deliverables','Hours / deliverable']:['Worked hours','Deliverables','Hours / deliverable','Dials','Dials / hour']) as $measure) {
        $values=array_filter(array_column($chart,$measure),fn($v)=>$v!==null);
        if (!$values) continue;
        $max=max(1,max($values));
        echo '<section><h3>'.esc($measure).'</h3>';
        foreach ($chart as $month=>$series) {
            $v=$series[$measure];
            echo '<div class="barrow"><span>'.esc($month).'</span><span class="track"><i style="width:'.($v===null?0:100*$v/$max).'%"></i></span><b>'.fmt($v,in_array($measure,['Deliverables','Dials'])?0:1).'</b></div>';
        }
        echo '</section>';
    }
    echo '</div><h2>Monthly breakdown</h2>';
    table(array_merge(['Month'],$view==='trends'?['Contract hours','Scheduled','Contract less worked¹']:[],$metricHeaders),$rows);
    if ($view==='trends') echo '<p>¹ Full contract-month allocation less worked hours in the selected dates. Campaign adjustments are excluded.</p>';
}
if ($view==='clients') {
    $rows=[];
    foreach ($allowed as $name=>$_) {
        $c=$clients[$name]??[]; $records=$cycles[$name]??[]; $cycle=$records?end($records):null;
        $start=min($c['start']??$to,$earliest[$name]??$to,$records[0]['billed']??$to);
        $life=guardedMetrics($byClient[$name]??bucket(),covers($coverage,'actual',$start,$to),false,isset($known[$name]));
        $period=guardedMetrics($current[$name]??bucket(),$cycle && covers($coverage,'actual',$cycle['billed'],$to),false,isset($known[$name]));
        $hours=$records?array_sum(array_column($records,'hours')):null;
        $ch=$cycle['hours']??null; $adj=$c['adjustment']??null;
        $rows[]=[$name,$c['type']??'—',$c['manager']??'—',$c['status']??'—',fmt($c['fee']??null,2),$c['start']??'—',$records[0]['billed']??'—',$cycle['billed']??'—',count($records),fmt($ch,1),fmt($period['hours'],1),fmt($ch!==null && $period['hours']!==null?$ch-$period['hours']:null,1),fmt($cycle?$period['deliveries']:null),fmt($cycle?$period['hpd']:null,1),fmt($hours,1),fmt($life['hours'],1),fmt($adj,1),fmt($hours!==null && $life['hours']!==null?$hours-$life['hours']+($adj??0):null,1),fmt($life['deliveries']),fmt($life['hpd'],1)];
    }
    table(['Client','Billing type','Manager','Status','Fee','Calling start','First bill','Last bill','Cycles','Cycle contract','Cycle worked','Cycle remaining','Cycle deliverables','Cycle hrs / delivery','Lifetime contract','Lifetime worked','Adjustment','Lifetime remaining','Lifetime deliverables','Lifetime hrs / delivery'],$rows);
    echo '<p>Current cycle starts on the latest bill date through the selected day. Lifetime remaining includes the signed campaign adjustment.</p>';
}
?><p class="foot">— indicates unavailable data or an undefined rate.</p><?php endif ?></main></body></html>
