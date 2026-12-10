<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/sheets.php';
if (!localSetup()) { http_response_code(403); exit('Open setup from localhost on the reporting computer.'); }
session_start();
$_SESSION['import_token'] ??= bin2hex(random_bytes(32));
$error='';
$message='';
$urls=[];
$path='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!is_string($_POST['token']??null) || !hash_equals($_SESSION['import_token'],$_POST['token'])) {
        http_response_code(403); exit('Reload the import page and try again.');
    }
    $path=is_string($_POST['folder']??null) ? trim($_POST['folder'], " \t\n\r\"") : '';
    try {
        $action=$_POST['action']??'snapshots';
        if ($action==='sheets') {
            foreach (REFERENCE_TABS as $key=>$tab) {
                $url=is_string($_POST[$key]??null)?trim($_POST[$key]):'';
                sheetId($url);
                $urls[$key]=$url;
            }
            $db=database(true);
            $db->beginTransaction();
            $save=$db->prepare('INSERT OR REPLACE INTO sheet_sources VALUES(?,?)');
            foreach ($urls as $key=>$url) $save->execute([$key,$url]);
            $db->commit();
            set_time_limit(0);
            refreshSheets($db);
            $message='Reference sheets refreshed.';
        } else {
        if (!is_dir($path) || !is_readable($path)) throw new RuntimeException('Choose a readable local folder containing the extracted VanillaSoft CSV files.');
        set_time_limit(0);
        $db=database(true);
        $db->exec('BEGIN IMMEDIATE');
        importDirectory($db,$path);
        $db->exec('COMMIT');
        $latest=$db->query('SELECT MAX(day) FROM events')->fetchColumn();
        $query=$latest ? '?'.http_build_query(['from'=>$latest,'to'=>$latest]) : '';
        header('Location: index.php'.$query,true,303); exit;
        }
    } catch (Throwable $e) {
        if (isset($db)) { try { $db->exec('ROLLBACK'); } catch (PDOException) {} }
        $error=$e->getMessage();
    }
}
$warnings=[];
try {
    if (is_file(databasePath())) {
        $read=database();
        $urls+=$read->query('SELECT source,url FROM sheet_sources')->fetchAll(PDO::FETCH_KEY_PAIR);
        $warnings=$read->query('SELECT source,COUNT(*) count FROM sheet_rows WHERE warning IS NOT NULL GROUP BY source')->fetchAll();
    }
} catch (PDOException) { /* Older databases are upgraded on the next import. */ }
function h(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="report.css"><title>Import VanillaSoft exports</title></head><body>
<header><b>GenSales</b><span>Reporting</span></header><main><a href="index.php">Caller Summary</a><h1>Import VanillaSoft exports</h1>
<p>Download and extract the export folder, or use a folder synced by Google Drive. In File Explorer, open the folder containing the VanillaSoft CSV files and copy the path from the address bar.</p>
<?php if ($error): ?><p role="alert"><?=h($error)?></p><?php endif ?>
<form method="post"><input type="hidden" name="token" value="<?=h($_SESSION['import_token'])?>"><label>Export folder on this computer<input size="48" name="folder" required value="<?=h($path)?>" placeholder="C:\GenSales\export"></label><button>Import and open Caller Summary</button></form>
<h2>Reference sheets</h2><p>Save each link once. Refresh these sheets whenever client, caller or contract records change.</p>
<?php if ($message): ?><p><?=h($message)?></p><?php endif ?>
<form method="post"><input type="hidden" name="action" value="sheets"><input type="hidden" name="token" value="<?=h($_SESSION['import_token'])?>">
<?php foreach (REFERENCE_TABS as $key=>$name): ?><label><?=h($name)?><input type="url" name="<?=h($key)?>" value="<?=h($urls[$key]??'')?>" required></label><?php endforeach ?>
<button>Save links and refresh</button></form>
<?php foreach ($warnings as $w): ?><p><?=h($w['source'])?>: <?=h((string)$w['count'])?> source rows need review. See sheet_rows.warning in SQL.</p><?php endforeach ?></main></body></html>
