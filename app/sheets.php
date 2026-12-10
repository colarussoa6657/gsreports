<?php
declare(strict_types=1);
require_once __DIR__.'/import.php';

const REFERENCE_TABS=['clients'=>'Clients','callers'=>'Callers','contracts'=>'Contract Hours'];

function sheetId(string $url): string
{
    if (!preg_match('~^https://docs\.google\.com/spreadsheets/d/([A-Za-z0-9_-]+)(?:/[^\s]*)?$~D',$url,$m)) {
        throw new RuntimeException('Use a Google Sheets spreadsheet link.');
    }
    return $m[1];
}

// Public sheets use the CSV export endpoint. Private sheets use an externally supplied
// read-only Google API access token, never the browser session or stored user credentials.
function fetchSheetCsv(string $url,string $tab,string $file): void
{
    $id=sheetId($url);
    $token=getenv('GSREPORTS_GOOGLE_TOKEN');
    if ($token && preg_match('/[\r\n]/',$token)) throw new RuntimeException('Invalid Google API token.');
    $endpoint=$token
        ? 'https://sheets.googleapis.com/v4/spreadsheets/'.$id.'/values/'.rawurlencode("'".$tab."'")
        : 'https://docs.google.com/spreadsheets/d/'.$id.'/gviz/tq?'.http_build_query(['tqx'=>'out:csv','sheet'=>$tab]);
    $ctx=stream_context_create(['http'=>['timeout'=>90,'follow_location'=>$token?0:1,'header'=>$token?'Authorization: Bearer '.$token:'']]);
    $data=@file_get_contents($endpoint,false,$ctx);
    if ($data===false || preg_match('/^\s*</',$data)) throw new RuntimeException("Could not read $tab. For private sheets use a Google read-only access token or export the tab as CSV.");
    if (!$token) {
        if (file_put_contents($file,$data)===false) throw new RuntimeException('Could not stage sheet.');
        return;
    }
    $rows=json_decode($data,true,512,JSON_THROW_ON_ERROR)['values']??[];
    if (!$rows) throw new RuntimeException("No rows in $tab.");
    $out=fopen($file,'wb');
    if (!$out) throw new RuntimeException('Could not stage sheet.');
    try { foreach ($rows as $row) fputcsv($out,$row,',','"',''); } finally { fclose($out); }
}

function refreshSheets(PDO $db): void
{
    $urls=$db->query('SELECT source,url FROM sheet_sources')->fetchAll(PDO::FETCH_KEY_PAIR);
    $files=[];
    try {
        foreach (REFERENCE_TABS as $source=>$tab) {
            if (empty($urls[$source])) throw new RuntimeException("Save the $tab link first.");
            $files[$source]=tempnam(sys_get_temp_dir(),'gs-sheet-');
            fetchSheetCsv($urls[$source],$tab,$files[$source]);
        }
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($files as $source=>$file) importLedger($db,$source,$file,[]);
            $db->exec('COMMIT');
        } catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
    } finally { foreach ($files as $file) if ($file && is_file($file)) unlink($file); }
}
