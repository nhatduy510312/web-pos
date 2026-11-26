-- Chạy trên database POS trước khi cập nhật Báo cáo tiền chi theo tháng.
CREATE TABLE IF NOT EXISTS expense_online_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    paid_date DATE NOT NULL,
    item_name VARCHAR(150) NOT NULL,
    supplier VARCHAR(150) NOT NULL DEFAULT '',
    order_reference VARCHAR(100) NOT NULL DEFAULT '',
    amount DECIMAL(12,2) NOT NULL,
    note VARCHAR(1000) NOT NULL DEFAULT '',
    created_by INT NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_expense_online_request (request_key),
    KEY idx_expense_online_date (paid_date, deleted_at),
    CONSTRAINT fk_expense_online_user FOREIGN KEY (created_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
