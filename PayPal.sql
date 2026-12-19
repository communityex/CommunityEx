-- Separate attempts keep a sandbox or cancelled order from becoming a live sale.
CREATE TABLE IF NOT EXISTS shop_paypal (
    id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES shop_orders, member INTEGER NOT NULL REFERENCES users,
    mode TEXT NOT NULL CHECK(mode IN ('sandbox','live')), merchant TEXT NOT NULL,
    state TEXT NOT NULL CHECK(state IN ('ready','starting','open','capturing','pending','expired','paid','review')),
    amount INTEGER NOT NULL CHECK(amount BETWEEN 1 AND 99999999),
    currency TEXT NOT NULL CHECK(currency IN ('USD','GBP','EUR')),
    reference TEXT NOT NULL UNIQUE, checkout TEXT, intent TEXT,
    paid_total INTEGER CHECK(paid_total IS NULL OR paid_total=amount),
    expires INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, updated INTEGER NOT NULL,
    UNIQUE(mode,checkout), UNIQUE(mode,intent)
);
CREATE INDEX IF NOT EXISTS paypal_orders ON shop_paypal(order_id,id DESC);
CREATE UNIQUE INDEX IF NOT EXISTS paypal_current ON shop_paypal(order_id) WHERE state<>'expired';

CREATE TABLE IF NOT EXISTS shop_paypal_events (
    mode TEXT NOT NULL, event TEXT NOT NULL, payment INTEGER NOT NULL REFERENCES shop_paypal,
    kind TEXT NOT NULL, processed INTEGER NOT NULL,
    PRIMARY KEY(mode,event,payment)
);
PRAGMA user_version=20;
