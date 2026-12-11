-- Markets (phase 7): the world market's stock per good, player listings and trade deals between two empires.

-- What the world market holds of each good in a round; refilled every hour.
CREATE TABLE IF NOT EXISTS world_market (
    round_id INT UNSIGNED NOT NULL,
    resource VARCHAR(32) NOT NULL,
    stock BIGINT NOT NULL,
    updated_at BIGINT NOT NULL,
    PRIMARY KEY (round_id, resource),
    CONSTRAINT fk_world_market_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A player's listing: goods held back from the seller until sold, cancelled or expired. amount is what is left.
CREATE TABLE IF NOT EXISTS market_orders (
    order_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    seller_id INT UNSIGNED NOT NULL,
    resource VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    -- money per unit
    price INT UNSIGNED NOT NULL,
    listed_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    -- set when sold out, cancelled or expired
    closed_at BIGINT NULL,
    KEY idx_market_orders_book (round_id, resource, closed_at, price),
    KEY idx_market_orders_seller (seller_id, closed_at),
    KEY idx_market_orders_expiry (closed_at, expires_at),
    CONSTRAINT fk_market_orders_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_market_orders_seller FOREIGN KEY (seller_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A direct offer of goods for goods; what the proposer gives is held back until the deal closes.
CREATE TABLE IF NOT EXISTS trade_deals (
    deal_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    round_id INT UNSIGNED NOT NULL,
    from_id INT UNSIGNED NOT NULL,
    to_id INT UNSIGNED NOT NULL,
    -- resource => amount, as JSON
    gives TEXT NOT NULL,
    wants TEXT NOT NULL,
    -- pending, accepted, declined, withdrawn or expired
    status VARCHAR(16) NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    closed_at BIGINT NULL,
    KEY idx_trade_deals_from (from_id, status),
    KEY idx_trade_deals_to (to_id, status),
    KEY idx_trade_deals_expiry (status, expires_at),
    CONSTRAINT fk_trade_deals_round FOREIGN KEY (round_id) REFERENCES rounds (round_id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_deals_from FOREIGN KEY (from_id) REFERENCES empires (empire_id) ON DELETE CASCADE,
    CONSTRAINT fk_trade_deals_to FOREIGN KEY (to_id) REFERENCES empires (empire_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
