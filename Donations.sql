-- A disabled, unconfigured Donate page is the installation default.
CREATE TABLE IF NOT EXISTS donation_settings (
    id INTEGER PRIMARY KEY CHECK(id=1),
    enabled INTEGER NOT NULL DEFAULT 0 CHECK(enabled IN (0,1)),
    title TEXT NOT NULL DEFAULT 'Donate', message TEXT NOT NULL DEFAULT '',
    currency TEXT NOT NULL DEFAULT 'USD' CHECK(currency IN ('USD','GBP','EUR')),
    goal INTEGER NOT NULL DEFAULT 0 CHECK(goal BETWEEN 0 AND 9999999999),
    campaign INTEGER NOT NULL DEFAULT 1, revision INTEGER NOT NULL DEFAULT 1
);
INSERT OR IGNORE INTO donation_settings(id) VALUES(1);

-- An edit to the underlying product requires renewed administrator selection.
CREATE TABLE IF NOT EXISTS donation_products (
    product INTEGER PRIMARY KEY REFERENCES shop_products, revision INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS donation_plans (
    plan INTEGER PRIMARY KEY REFERENCES billing_plans, revision INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS donation_items (
    item INTEGER PRIMARY KEY REFERENCES shop_items, campaign INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS donations_campaign ON donation_items(campaign);

-- Freeze attribution inside the normal cart transaction. Designated products
-- count from either catalog entry point. No browser field selects a campaign.
CREATE TRIGGER IF NOT EXISTS donation_attribution AFTER INSERT ON shop_items
WHEN NEW.days=0 AND NEW.price>0
BEGIN
    INSERT INTO donation_items(item,campaign)
    SELECT NEW.id,d.campaign FROM donation_settings d
        JOIN donation_products s ON s.product=NEW.product
        JOIN shop_products p ON p.id=s.product AND p.revision=s.revision
        JOIN shop_orders o ON o.id=NEW.order_id
    WHERE d.enabled=1 AND o.state='submitted' AND o.currency=d.currency
        AND p.access IN ('public','members') AND p.currency=d.currency
        AND p.days=0 AND p.price=NEW.price;
END;
PRAGMA user_version=20;
