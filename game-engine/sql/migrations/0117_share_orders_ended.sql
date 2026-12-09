-- Share orders that ended because their company did (#1122), and how many
-- a standing order asked for (#1121).
--
-- When a company closes or ends, its players' standing share orders go
-- (WindUp). Players found an order gone and had to search for why. The
-- wind-up now keeps a line for each here, and "since you last looked" says
-- which order ended and why.
CREATE TABLE IF NOT EXISTS share_orders_ended (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    side CHAR(4) NOT NULL COMMENT 'buy or sell',
    units INT NOT NULL,
    price INT NOT NULL,
    cause VARCHAR(32) NULL COMMENT 'The company''s end_cause',
    game_t BIGINT NOT NULL COMMENT 'When it ended',
    KEY share_orders_ended_user (user_id, game_t)
) ENGINE = InnoDB;

-- And how many a standing share order asked for (#1121), so an order can
-- read "filled 3 of 5". NULL for orders placed before this.
SET @has := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'player_share_orders' AND column_name = 'asked');
SET @sql := IF(@has = 0, 'ALTER TABLE player_share_orders ADD COLUMN asked INT NULL COMMENT ''Units the order asked for when placed''', 'DO 0');
PREPARE s FROM @sql;
EXECUTE s;
DEALLOCATE PREPARE s;
