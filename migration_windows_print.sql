-- One Windows print station for the POS.
CREATE TABLE IF NOT EXISTS pos_print_station (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    token_hash CHAR(64) CHARACTER SET ascii DEFAULT NULL,
    printers TEXT DEFAULT NULL,
    counter_printer VARCHAR(255) DEFAULT NULL,
    bakery_printer VARCHAR(255) DEFAULT NULL,
    last_seen DATETIME DEFAULT NULL,
    last_cleanup DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO pos_print_station (id) VALUES (1);

CREATE TABLE IF NOT EXISTS pos_print_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    batch CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    destination ENUM('counter', 'bakery') NOT NULL,
    printer VARCHAR(255) NOT NULL,
    payload MEDIUMTEXT DEFAULT NULL,
    state ENUM('queued', 'claimed', 'sent', 'failed') NOT NULL DEFAULT 'queued',
    created_at DATETIME NOT NULL,
    claimed_at DATETIME DEFAULT NULL,
    error_message VARCHAR(255) DEFAULT NULL,
    UNIQUE KEY uq_pos_print_batch_destination (batch, destination),
    KEY idx_pos_print_state_created (state, created_at, id),
    KEY idx_pos_print_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
