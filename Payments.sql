-- One row per hosted attempt, with a new reference only after verified
-- expiry. The browser URL and webhook body are never stored in this table.
CREATE TABLE IF NOT EXISTS shop_payments (
    id INTEGER PRIMARY KEY,
    order_id INTEGER NOT NULL REFERENCES shop_orders,
    member INTEGER NOT NULL REFERENCES users,
    mode TEXT NOT NULL CHECK(mode IN ('test','live')),
    amount INTEGER NOT NULL CHECK(amount BETWEEN 1 AND 99999999),
    currency TEXT NOT NULL CHECK(currency IN ('USD','GBP','EUR')),
    tax_enabled INTEGER NOT NULL CHECK(tax_enabled IN (0,1)),
    tax INTEGER, paid_total INTEGER,
    state TEXT NOT NULL CHECK(state IN ('ready','starting','open','paid','expired')),
    reference TEXT NOT NULL UNIQUE,
    checkout TEXT UNIQUE, intent TEXT UNIQUE, event TEXT UNIQUE,
    created INTEGER NOT NULL, updated INTEGER NOT NULL, expires INTEGER,
    CHECK(state NOT IN ('open','paid') OR checkout IS NOT NULL),
    CHECK((state='paid' AND intent IS NOT NULL AND event IS NOT NULL AND
        typeof(tax)='integer' AND tax>=0 AND (tax_enabled=1 OR tax=0) AND
        typeof(paid_total)='integer' AND paid_total=amount+tax AND paid_total<=99999999)
        OR (state<>'paid' AND tax IS NULL AND paid_total IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS shop_payment_active ON shop_payments(order_id) WHERE state<>'expired';
CREATE INDEX IF NOT EXISTS shop_payment_attempt ON shop_payments(order_id,id DESC);
