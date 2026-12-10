<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

// All inputs are private local files. Publish completed exports by atomic rename.
function csvRows(string $file, array $required): Generator
{
    $stream = fopen($file, 'rb');
    if (!$stream) throw new RuntimeException("Cannot open $file");
    try {
        $header = fgetcsv($stream, 0, ',', '"', '');
        if (!$header) throw new RuntimeException('Empty CSV');
        $header = array_map('trim', $header);
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
        $missing = array_diff($required, $header);
        if ($missing) throw new RuntimeException('Missing columns: ' . implode(', ', $missing));
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            if ($row === [null]) continue;
            if (count($row) > count($header)) throw new RuntimeException('Too many CSV columns');
            yield array_combine($header, array_map('trim', array_pad($row, count($header), '')));
        }
    } finally { fclose($stream); }
}

function dateField(string $s, bool $optional = false): ?string
{
    if ($optional && $s === '') return null;
    foreach (['Y-m-d','n/j/Y','n/j/Y g:i:s A','n/j/Y H:i:s','Y-m-d H:i:s'] as $fmt) {
        $date = DateTimeImmutable::createFromFormat('!' . $fmt, $s);
        if ($date && !DateTimeImmutable::getLastErrors()) return $date->format('Y-m-d');
    }
    throw new RuntimeException("Invalid date: $s");
}
function numberField(string $s): ?float
{
    if ($s === '' || strtolower($s)==='null') return null;
    if (preg_match('/^\(([\d,.]+)\)$/',$s,$m)) $s='-'.$m[1];
    if (preg_match('/^(\d+) (\d+)\/(\d+)$/',$s,$m) && (int)$m[3]>0) return (float)$m[1]+(float)$m[2]/(float)$m[3];
    $s = str_replace([',','$'], '', $s);
    if (!is_numeric($s) || !is_finite((float)$s)) throw new RuntimeException("Invalid number: $s");
    return (float)$s;
}
function requiredKey(string $s): string
{
    if ($s === '') throw new RuntimeException('Blank identifier');
    return $s;
}
function flagField(string $s): ?int
{
    if ($s === '') return null;
    if (!in_array($s, ['0','1'], true)) throw new RuntimeException('Rules require 0 or 1');
    return (int)$s;
}

function importSnapshot(PDO $db, string $file, array $m): void
{
    [, $campaign, $hist, $stamp] = $m;
    $kind = $hist === '_Hist' ? 'events' : 'contacts';
    $previous = $db->prepare('SELECT stamp FROM snapshots WHERE campaign=? AND kind=?');
    $previous->execute([$campaign,$kind]);
    if ($previous->fetchColumn() > $stamp) return;
    // Replace each complete snapshot, including removals. Older files never roll it back.
    $db->prepare("DELETE FROM $kind WHERE campaign=?")->execute([$campaign]);
    $history = $kind === 'events';
    $fields = $history ? ['CallHistoryID','ContactID','UserID','Username','CallDateTime','ResultCode'] : ['ContactID'];
    $insert = $db->prepare($history ? 'INSERT INTO events VALUES(?,?,?,?,?,?,?)' : 'INSERT INTO contacts VALUES(?,?)');
    foreach (csvRows($file,$fields) as $row) {
        $values = $history
            ? [$campaign,requiredKey($row['CallHistoryID']),$row['ContactID'],$row['UserID'],$row['Username'],dateField($row['CallDateTime']),$row['ResultCode']]
            : [$campaign,requiredKey($row['ContactID'])];
        $insert->execute($values);
    }
    $db->prepare('INSERT OR REPLACE INTO snapshots VALUES(?,?,?)')->execute([$campaign,$kind,$stamp]);
}

function importLedger(PDO $db, string $kind, string $file, array $dates): void
{
    $layouts = [
        'clients'=>['Client','Status','Type','Account Manager','Campaign Start Date','Adjusted Hours','Fee','Deliverable Type'],
        'callers'=>['User ID','Caller','Caller Status'],
        'contracts'=>['Client','Bill Date','Contract Month','Contract Month Hours','Carryover Hours','Total Month Hours'],
        'aliases'=>['Campaign','Client'],
        'rules'=>['Campaign','ResultCode','Dial','Deliverable'],
        'actual'=>['EntryID','Date','Client','UserID','Hours'],
        'scheduled'=>['EntryID','Date','Client','UserID','Hours'],
    ];
    if (!isset($layouts[$kind])) throw new RuntimeException('Unknown import type');
    $time = in_array($kind,['actual','scheduled'],true);
    if ($time) {
        if (count($dates)!==2) throw new RuntimeException('Time imports require inclusive coverage START END');
        [$first,$last] = array_map('dateField',$dates);
        if ($last < $first) throw new RuntimeException('Invalid coverage interval');
        $db->prepare('DELETE FROM time_entries WHERE kind=?')->execute([$kind]);
        $db->prepare('INSERT OR REPLACE INTO coverage VALUES(?,?,?)')->execute([$kind,$first,$last]);
    } else {
        $db->exec("DELETE FROM $kind");
    }
    $fields = $layouts[$kind];
    $table = $time ? 'time_entries' : $kind;
    $marks = implode(',',array_fill(0,count($fields)+($time ? 1 : 0),'?'));
    $insert = $db->prepare("INSERT INTO $table VALUES($marks)");
    $sheet=in_array($kind,['clients','callers','contracts'],true);
    if ($sheet) {
        $db->prepare('DELETE FROM sheet_rows WHERE source=?')->execute([$kind]);
        $raw=$db->prepare('INSERT INTO sheet_rows VALUES(?,?,?,NULL)');
        $warn=$db->prepare('UPDATE sheet_rows SET warning=? WHERE source=? AND row_number=?');
    }
    $rowNumber=1;
    foreach (csvRows($file,$fields) as $r) {
        $rowNumber++;
        if ($sheet) $raw->execute([$kind,$rowNumber,json_encode($r,JSON_THROW_ON_ERROR)]);
        $v = array_map(fn($k)=>$r[$k],$fields);
        if (implode('',$v)==='') continue;
        try {
        requiredKey($v[0]);
        switch ($kind) {
            case 'clients':
                $v[4]=dateField($v[4],true); $v[5]=numberField($v[5]); $v[6]=numberField($v[6]); break;
            case 'contracts':
                $v[1]=dateField($v[1]); $v[2]=dateField($v[2]);
                foreach ([3,4,5] as $i) $v[$i]=numberField($v[$i]); break;
            case 'rules':
                $v[2]=flagField($v[2]); $v[3]=flagField($v[3]); break;
            case 'aliases': requiredKey($v[1]); break;
            case 'actual': case 'scheduled':
                $v[1]=dateField($v[1]); requiredKey($v[2]); requiredKey($v[3]);
                $v[4]=numberField($v[4]);
                if ($v[1]<$first || $v[1]>$last || $v[4]===null || $v[4]<0) throw new RuntimeException('Invalid time entry or outside coverage');
                array_unshift($v,$kind); break;
        }
        $insert->execute($v);
        } catch (RuntimeException $e) {
            if (!$sheet || ($e instanceof PDOException && $e->getCode()!=='23000')) throw $e;
            $warn->execute([$e instanceof PDOException?'Duplicate reporting key':$e->getMessage(),$kind,$rowNumber]);
        }
    }
}
function importDirectory(PDO $db, string $path): void
{
    if (!is_dir($path)) throw new RuntimeException('Expected a snapshot directory');
    $latest=[];
    foreach (new DirectoryIterator($path) as $file) {
        if (!$file->isFile() || !preg_match('/^VanillaSoft__(.+)_Full(_Hist)?_(\d{8})\.csv$/i',$file->getFilename(),$m)) continue;
        $key=$m[1].'/'.$m[2];
        if (!isset($latest[$key]) || $m[3]>$latest[$key][1][3]) $latest[$key]=[$file->getPathname(),$m];
    }
    if (!$latest) throw new RuntimeException('No VanillaSoft snapshots found');
    foreach ($latest as [$file,$m]) importSnapshot($db,$file,$m);
}
