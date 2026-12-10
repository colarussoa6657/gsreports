CREATE TABLE IF NOT EXISTS snapshots (
 campaign TEXT, kind TEXT, stamp TEXT, PRIMARY KEY(campaign, kind)
);
CREATE TABLE IF NOT EXISTS contacts (
 campaign TEXT, contact TEXT, PRIMARY KEY(campaign, contact)
);
CREATE TABLE IF NOT EXISTS events (
 campaign TEXT, event TEXT, contact TEXT, caller TEXT, username TEXT,
 day TEXT, code TEXT, PRIMARY KEY(campaign, event)
);
CREATE INDEX IF NOT EXISTS event_dates ON events(day,campaign,caller);
CREATE TABLE IF NOT EXISTS clients (
 client TEXT PRIMARY KEY, status TEXT, type TEXT, manager TEXT, start TEXT,
 adjustment REAL, fee REAL, deliverable_type TEXT
);
CREATE TABLE IF NOT EXISTS callers (caller TEXT PRIMARY KEY, label TEXT, status TEXT);
CREATE TABLE IF NOT EXISTS aliases (campaign TEXT PRIMARY KEY, client TEXT);
CREATE TABLE IF NOT EXISTS contracts (
 client TEXT, billed TEXT, month TEXT, hours REAL, carry REAL, total REAL,
 PRIMARY KEY(client,billed,month)
);
CREATE TABLE IF NOT EXISTS rules (
 campaign TEXT, code TEXT, dial INTEGER, delivery INTEGER, PRIMARY KEY(campaign,code)
);
CREATE TABLE IF NOT EXISTS time_entries (
 kind TEXT, id TEXT, day TEXT, client TEXT, caller TEXT, hours REAL,
 PRIMARY KEY(kind,id)
);
CREATE INDEX IF NOT EXISTS time_dates ON time_entries(day,client,caller);
CREATE TABLE IF NOT EXISTS coverage (kind TEXT PRIMARY KEY, first TEXT, last TEXT);
CREATE TABLE IF NOT EXISTS sheet_rows (
 source TEXT, row_number INTEGER, data TEXT NOT NULL, warning TEXT,
 PRIMARY KEY(source,row_number)
);
CREATE TABLE IF NOT EXISTS sheet_sources (source TEXT PRIMARY KEY, url TEXT NOT NULL);
