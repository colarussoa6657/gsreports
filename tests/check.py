"""Regression checks for cumulative snapshots, partial KPI coverage and reporting joins."""
import csv
import os
from pathlib import Path
import sqlite3
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("PHP_BIN", "php")
with tempfile.TemporaryDirectory() as tmp:
    folder = Path(tmp)
    env = dict(os.environ, GSREPORTS_DB=str(folder / "report.sqlite"))

    def write(name, rows):
        with (folder / name).open("w", newline="") as f:
            csv.writer(f).writerows(rows)

    def run(*args, valid=True):
        proc = subprocess.run([PHP, *map(str, args)], cwd=ROOT, env=env,
                              capture_output=True, text=True)
        assert (proc.returncode == 0) == valid, proc.stderr
        return proc.stdout

    def ingest(kind, name, *args):
        run("bin/import.php", kind, folder / name, *args)

    headers = ["CallHistoryID", "ContactID", "UserID", "Username", "CallDateTime", "ResultCode"]
    rows = [headers, ["1", "a", "s1", "Sample SDR", "5/1/2026 9:00:00 AM", "A"],
            ["2", "b", "s1", "Sample SDR", "5/1/2026 9:15:00 AM", "B"]]
    file = "VanillaSoft__Demo_Full_Hist_20260502.csv"
    write(file, rows)
    write("VanillaSoft__Demo_Full_Hist_20260501.csv", rows[:2])
    ingest("snapshots", ".")
    ingest("snapshots", ".")
    db = sqlite3.connect(env["GSREPORTS_DB"])
    assert db.execute("select count(*) from events").fetchone() == (2,)
    write(file, rows + [rows[1]])
    run("bin/import.php", "snapshots", folder, valid=False)
    assert db.execute("select count(*) from events").fetchone() == (2,)
    (folder / file).unlink()
    ingest("snapshots", ".")
    assert db.execute("select count(*) from events").fetchone() == (2,)
    write("rules.csv", [["Campaign", "ResultCode", "Dial", "Deliverable"],
                        ["Demo", "*", "", 0], ["Demo", "A", "", 1]])
    ingest("rules", "rules.csv")
    write("hours.csv", [["EntryID", "Date", "Client", "UserID", "Hours"],
                        ["t1", "2026-05-01", "Demo", "s1", 2.5]])
    ingest("actual", "hours.csv", "2026-05-01", "2026-05-01")
    query = """require 'app/db.php'; require 'app/reports.php';
    $r=loadReport(database(),'summary','2026-05-01','2026-05-01',[]);
    echo json_encode(metrics($r['all'],$r['actual'],$r['scheduled']));"""
    import json
    result = json.loads(run("-r", query))
    assert result == dict(hours=2.5, deliveries=1, hpd=2.5, dials=None,
                          dph=None, scheduled=None, events=2), result
    for view in ["summary", "performance", "trends", "clients"]:
        html = run("-r", """$_GET=['view'=>$argv[1],'from'=>'2026-05-01','to'=>'2026-05-01'];
                            require 'public/index.php';""", view)
        assert "<table>" in html and 'role="alert"' not in html and "Warning:" not in html
print("PASS: snapshot replay, rollback, older deliveries, classification, time joins and four views.")
