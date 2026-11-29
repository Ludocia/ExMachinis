-- Each drone's earnings so far, kept up to a trade id (#1091).
--
-- A drone page and a company's "drones by what they earn" summed every trade
-- a drone was ever part of. The House's station drones are in millions of
-- trades, so a station's page took 15 seconds or more and the House's
-- company page over two minutes. DroneEarnings now keeps each drone's sums
-- here up to a trade id (upto_id) and adds only the trades after it, which
-- it reads by the primary key.
--
-- The table starts empty and fills as drones are looked at: a drone's first
-- look sums its trades once, as before. Trades are never deleted, so the
-- sums stay what a full count would give. Creating the table takes a moment.
CREATE TABLE IF NOT EXISTS drone_earnings (
    drone INT UNSIGNED NOT NULL PRIMARY KEY,
    upto_id INT UNSIGNED NOT NULL COMMENT 'Trades with an id up to this are counted',
    sold BIGINT NOT NULL DEFAULT 0 COMMENT 'Credits from its sales, before tax',
    tax BIGINT NOT NULL DEFAULT 0 COMMENT 'Sales tax it paid',
    sold_first BIGINT NULL COMMENT 'game_t of its first sale',
    bought BIGINT NOT NULL DEFAULT 0 COMMENT 'Credits it paid for goods (not equipment)',
    invested BIGINT NOT NULL DEFAULT 0 COMMENT 'Credits it paid for equipment',
    bought_first BIGINT NULL COMMENT 'game_t of its first purchase'
) ENGINE = InnoDB;
