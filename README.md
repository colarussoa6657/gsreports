# GenSales reporting

PHP 8.1+ and PDO SQLite. Four internal reports share the same event, labor and contract definitions. SQLite keeps this standalone until the CRM database engine and authentication interface are available. No external packages or browser services are required.

## Run locally

Mount or sync the private export folder to a local path. Point the importer at that path. Keep the CSVs outside the repository and outside the web root.

```sh
php bin/import.php snapshots "/path/to/export"
php -S 127.0.0.1:8080 -t public
```

Open http://127.0.0.1:8080 and select dates covered by the export. Caller reports initially show yesterday. Raw activity is available immediately. Where a result code has no approved classification, the affected dial or deliverable figure shows a dash. Missing time coverage also shows a dash. The totals use unrounded pooled numerators and denominators.

Only serve the public directory. For shared deployment place it behind the CRM login or authenticated reverse proxy. The standalone viewer has no login of its own. Give the importer write access to the database directory and the web process read access. Set `GSREPORTS_DB` to change the database file (default `var/reporting.sqlite`). Use the same setting for both processes. Set PHP's timezone to the team's reporting timezone. Snapshot dates use local CRM wall-clock dates.

## Nightly import

Run the snapshot command after each completed delivery using the server scheduler. A partial success or failed upload should never be published as a finished CSV. Stage outside the watched directory and rename completed files into place. The command chooses the newest dated Full and Full_Hist separately for each campaign, rejects malformed data transactionally, and ignores files older than a stored snapshot. It treats each file as a complete replacement for that campaign and kind; replaying a file is safe. Campaigns absent from a delivery keep their previous snapshot. Confirm cumulative export scope for every campaign before cutover.

Only contact IDs, event IDs, caller IDs/names, event dates and result codes are retained from the CRM. The reports do not require contact addresses, emails or call notes.

## Reference and labor inputs

Export each Google Sheets tab as a CSV. The following imports take complete replacement files per input type. Extra columns are ignored. Back up the database before replacing production inputs.

```sh
php bin/import.php clients "/private/clients.csv"
php bin/import.php callers "/private/callers.csv"
php bin/import.php contracts "/private/contract-hours.csv"
php bin/import.php aliases "/private/campaign-aliases.csv"
php bin/result-codes.php > "/private/result-rules.csv"
# Review and fill in the classifications, then import the complete rules file.
php bin/import.php rules "/private/result-rules.csv"
```

| Type | Required CSV headers |
| --- | --- |
| clients | Client, Status, Type, Account Manager, Campaign Start Date, Adjusted Hours, Fee, Deliverable Type |
| callers | User ID, Caller, Caller Status |
| contracts | Client, Bill Date, Contract Month, Contract Month Hours, Carryover Hours, Total Month Hours |
| aliases | Campaign, Client |
| rules | Campaign, ResultCode, Dial, Deliverable |
| actual or scheduled | EntryID, Date, Client, UserID, Hours |

Aliases map the exact campaign token in the CRM filename to a client name from the sheets. Identical names match automatically. Labor uses the same client name and CRM user ID. Rule flags accept 1, 0, or blank (unknown). An optional result code of * supplies an explicitly approved campaign default independently for each flag. More specific nonblank flags override it. The result-code inventory lists observed codes, frequencies and their explicit flags; preserve any deliberate wildcard rows when regenerating it.

Convert old time records and new scheduler records into one normalized actual-hours ledger, with durable entry IDs, daily worked hours and campaign assignments. Split overnight or multi-client entries before import. Scheduled shifts use a separate ledger. Include the complete history to retain on each replacement. Declare the dates for which the input covers **all** relevant callers and clients. An empty covered day means zero hours. Keep the end date at the last complete day.

```sh
php bin/import.php actual "/private/worked.csv" 2026-01-01 2026-12-09
php bin/import.php scheduled "/private/scheduled.csv" 2026-01-01 2026-12-31
```

## Report definitions and reconciliation

- Caller Summary groups by caller ID. Caller Performance adds a caller scatterplot, client detail and month-level productivity. Hover over a point to see the caller and both rates.
- Monthly Trends allocates the full contracted hours to the contract month. Worked and scheduled hours follow entry dates. The unadjusted variance is explicitly labeled. Tableau's adjusted headline and its treatment of partial months still need confirmation.
- Client Overview uses bill date through the as-of day to select the current cycle. It shows first/last bill, recorded cycles, fee, contract hours, signed adjustment, hours and production. The prospective next bill date and a second fee measure visible in Tableau need billing rules before implementation. Contract hours use the Contract Month Hours column. Carryover and Total Month Hours are stored separately for reconciliation.
- Historical filters use the supplied current client/caller roster. Rates with zero denominators are undefined. Missing client history suppresses pooled CRM metrics conservatively; raw records by campaign can be inspected through the result-code inventory.
- Compare a client across one billing cycle and one full day across SDRs before switching reporting sources. The dashboard does not yet reproduce Tableau-specific bubble/color thresholds, click actions, or an independently verified adjusted balance.

Run the importer regression and report checks with `python3 tests/check.py` (set `PHP_BIN` if the PHP CLI is outside PATH).

## XAMPP developer setup

Open the app on localhost and choose **Import VanillaSoft exports**. Paste the local export folder path. Setup creates the database and opens Caller Summary on the latest activity day. The browser setup accepts requests only from the local computer. Keep exports outside htdocs. The Apache .htaccess rule blocks direct database downloads when overrides are enabled; for shared hosting put GSREPORTS_DB outside the document root.

The same setup page saves the three stable Google Sheets links in the local database. Private links and source data stay outside Git. For private sheets supply a current Google Sheets read-only OAuth access token via GSREPORTS_GOOGLE_TOKEN in the importing process. Set up token renewal in the scheduler before enabling unattended refresh. Alternatively import exported CSVs using the commands above. Run php bin/refresh-sheets.php to refresh all three saved sources atomically. Access from ChatGPT does not grant XAMPP a Google login.

For custom SQL reports, events holds one history event per campaign and ID; contacts holds snapshot contact IDs. sheet_rows retains source reference rows as JSON with row_number and warning. Normalized clients, callers and contracts support joins. Rows with unreadable fields or duplicate keys are retained for review and excluded from normalized totals (first valid row wins). Inspect SELECT source,row_number,warning FROM sheet_rows WHERE warning IS NOT NULL before using contract totals. Import aliases to map filename tokens onto client names. Start from dailyFacts in app/reports.php for client/caller/day activity and labor.
