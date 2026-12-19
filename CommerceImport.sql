-- Private historical records only. No provider credentials or live billing
-- identifiers. *_id columns belong to the source, member/product are local.
-- Preserve exact decimal strings without guessing a currency's minor units.
CREATE TABLE IF NOT EXISTS commerce_history (
    id INTEGER PRIMARY KEY,
    kind TEXT NOT NULL CHECK(kind IN ('customer','spend','invoice','item','transaction','purchase','donation','goal')),
    source_id INTEGER NOT NULL CHECK(source_id>0),
    part INTEGER NOT NULL DEFAULT 0 CHECK(part>=0),
    source_member INTEGER,
    member INTEGER REFERENCES users ON DELETE SET NULL,
    product INTEGER REFERENCES shop_products ON DELETE SET NULL,
    invoice_id INTEGER, purchase_id INTEGER, product_id INTEGER, goal_id INTEGER,
    label TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT '',
    currency TEXT NOT NULL DEFAULT '', amount TEXT, tax TEXT, refunded TEXT, discount TEXT, credit TEXT,
    quantity INTEGER, created INTEGER NOT NULL DEFAULT 0, paid INTEGER, expires INTEGER,
    UNIQUE(kind,source_id,part)
);
CREATE INDEX IF NOT EXISTS commerce_history_member ON commerce_history(member,created DESC,id DESC);
CREATE INDEX IF NOT EXISTS commerce_history_source ON commerce_history(source_member,id);
CREATE INDEX IF NOT EXISTS commerce_history_invoice ON commerce_history(invoice_id);
CREATE INDEX IF NOT EXISTS commerce_history_purchase ON commerce_history(purchase_id);
CREATE INDEX IF NOT EXISTS commerce_history_product ON commerce_history(product);
