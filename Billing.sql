-- A plan is a renewable membership offer. Each checkout preserves its own terms.
CREATE TABLE IF NOT EXISTS billing_plans (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 0 CHECK(active IN(0,1)), price INTEGER NOT NULL CHECK(price BETWEEN 30 AND 99999999),
    currency TEXT NOT NULL CHECK(currency IN ('USD','GBP','EUR')), cadence TEXT NOT NULL CHECK(cadence IN ('day','week','month','year')),
    interval_count INTEGER NOT NULL DEFAULT 1 CHECK(interval_count BETWEEN 1 AND 36),
    revision INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL, updated INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS billing_customers (
    member INTEGER NOT NULL REFERENCES users, mode TEXT NOT NULL CHECK(mode IN ('test','live')),
    customer TEXT, reference TEXT NOT NULL UNIQUE, created INTEGER NOT NULL,
    PRIMARY KEY(member,mode), UNIQUE(mode,customer)
);
CREATE TABLE IF NOT EXISTS billing_subscriptions (
    id INTEGER PRIMARY KEY, plan INTEGER NOT NULL REFERENCES billing_plans, member INTEGER NOT NULL REFERENCES users,
    mode TEXT NOT NULL CHECK(mode IN ('test','live')), customer TEXT NOT NULL, reference TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL, price INTEGER NOT NULL, currency TEXT NOT NULL, cadence TEXT NOT NULL,
    interval_count INTEGER NOT NULL, revision INTEGER NOT NULL, tax_enabled INTEGER NOT NULL CHECK(tax_enabled IN(0,1)),
    state TEXT NOT NULL, checkout TEXT UNIQUE, subscription TEXT UNIQUE, price_id TEXT,
    expires INTEGER NOT NULL, paid_until INTEGER NOT NULL DEFAULT 0, period_end INTEGER NOT NULL DEFAULT 0,
    cancel_at_period_end INTEGER NOT NULL DEFAULT 0, last_event INTEGER NOT NULL DEFAULT 0,
    created INTEGER NOT NULL, updated INTEGER NOT NULL, FOREIGN KEY(mode,customer) REFERENCES billing_customers(mode,customer)
);
CREATE UNIQUE INDEX IF NOT EXISTS billing_open_plan ON billing_subscriptions(member,mode,plan)
    WHERE state NOT IN ('expired','canceled','incomplete_expired');
CREATE INDEX IF NOT EXISTS billing_list ON billing_subscriptions(member,mode,id DESC);
CREATE TABLE IF NOT EXISTS billing_invoices (
    invoice TEXT PRIMARY KEY, charge TEXT UNIQUE, intent TEXT UNIQUE, entry INTEGER NOT NULL REFERENCES billing_subscriptions, state TEXT NOT NULL,
    total INTEGER NOT NULL, tax INTEGER NOT NULL DEFAULT 0, currency TEXT NOT NULL,
    starts INTEGER NOT NULL, ends INTEGER NOT NULL, created INTEGER NOT NULL, updated INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS billing_history ON billing_invoices(entry,created DESC);
CREATE TABLE IF NOT EXISTS billing_events (
    event TEXT PRIMARY KEY, entry INTEGER NOT NULL REFERENCES billing_subscriptions, kind TEXT NOT NULL,
    created INTEGER NOT NULL, processed INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS billing_event_entry ON billing_events(entry);
PRAGMA user_version=20;
