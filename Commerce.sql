-- Catalog prices and order totals use integer minor units. A null price is
-- an incomplete draft. A null stock count means no inventory tracking.
CREATE TABLE IF NOT EXISTS shop_products (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL CHECK(length(name) BETWEEN 1 AND 160),
    description TEXT NOT NULL DEFAULT '',
    category TEXT NOT NULL DEFAULT '' CHECK(length(category)<=120),
    access TEXT NOT NULL DEFAULT 'hidden' CHECK(access IN ('hidden','members','public')),
    currency TEXT NOT NULL CHECK(currency IN ('USD','GBP','EUR')),
    price INTEGER CHECK(price BETWEEN 0 AND 9999999999),
    stock INTEGER CHECK(stock IS NULL OR stock>=0),
    days INTEGER NOT NULL DEFAULT 0 CHECK(days BETWEEN 0 AND 3650),
    created INTEGER NOT NULL, updated INTEGER NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
    source_id INTEGER UNIQUE, source_prices TEXT, source_plan INTEGER NOT NULL DEFAULT 0,
    CHECK(access='hidden' OR price IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS shop_catalog ON shop_products(access,category,name,id);

CREATE TABLE IF NOT EXISTS shop_cart (
    member INTEGER REFERENCES users ON DELETE CASCADE,
    product INTEGER REFERENCES shop_products,
    quantity INTEGER NOT NULL CHECK(quantity BETWEEN 1 AND 99),
    revision INTEGER NOT NULL, token TEXT NOT NULL,
    PRIMARY KEY(member,product)
);

CREATE TABLE IF NOT EXISTS shop_orders (
    id INTEGER PRIMARY KEY,
    member INTEGER NOT NULL REFERENCES users,
    state TEXT NOT NULL CHECK(state IN ('submitted','confirmed','completed','cancelled','declined')),
    currency TEXT NOT NULL CHECK(currency IN ('USD','GBP','EUR')),
    total INTEGER NOT NULL CHECK(total>=0),
    created INTEGER NOT NULL, updated INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS shop_member_orders ON shop_orders(member,id DESC);
CREATE INDEX IF NOT EXISTS shop_order_queue ON shop_orders(state,id DESC);

-- Snapshot the accepted terms. Future product edits cannot rewrite history.
CREATE TABLE IF NOT EXISTS shop_items (
    id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES shop_orders,
    product INTEGER NOT NULL REFERENCES shop_products,
    name TEXT NOT NULL, price INTEGER NOT NULL CHECK(price>=0),
    quantity INTEGER NOT NULL CHECK(quantity BETWEEN 1 AND 99),
    days INTEGER NOT NULL CHECK(days BETWEEN 0 AND 3650),
    UNIQUE(order_id,product)
);
CREATE INDEX IF NOT EXISTS shop_order_product ON shop_items(product,order_id);

-- A membership is an administrative record of a manually fulfilled term.
-- No grant, permission, download or group relation is created here.
CREATE TABLE IF NOT EXISTS shop_memberships (
    item INTEGER PRIMARY KEY REFERENCES shop_items,
    member INTEGER NOT NULL REFERENCES users,
    product INTEGER NOT NULL REFERENCES shop_products,
    starts INTEGER NOT NULL, expires INTEGER NOT NULL CHECK(expires>starts),
    ended INTEGER
);
CREATE INDEX IF NOT EXISTS shop_member_terms ON shop_memberships(member,product,expires DESC);
CREATE INDEX IF NOT EXISTS shop_expiry ON shop_memberships(expires DESC);
