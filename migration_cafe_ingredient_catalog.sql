SET NAMES utf8mb4;

-- Chạy sau các migration Mua hàng và Báo cáo tiền chi. Các khoản chi cũ giữ nguyên.
ALTER TABLE purchase_entries ADD COLUMN IF NOT EXISTS raw_ingredient_id INT UNSIGNED NULL;
ALTER TABLE expense_online_orders
    ADD COLUMN IF NOT EXISTS raw_ingredient_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS ingredient_quantity DECIMAL(15,6) NULL,
    ADD COLUMN IF NOT EXISTS ingredient_unit VARCHAR(30) NULL;
ALTER TABLE cash_expenses
    ADD COLUMN IF NOT EXISTS raw_ingredient_id INT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS ingredient_quantity DECIMAL(15,6) NULL,
    ADD COLUMN IF NOT EXISTS ingredient_unit VARCHAR(30) NULL;

CREATE TABLE IF NOT EXISTS cafe_raw_ingredients (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    name_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    unit VARCHAR(30) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cafe_raw_ingredient_name (name_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Danh sách ban đầu lấy các nguyên liệu thô rõ ràng đang dùng trong công thức Cafe.
-- Thêm/sửa các nguyên liệu còn lại trong Hàng hóa > Nguyên liệu > Nguyên liệu thô.
INSERT IGNORE INTO cafe_raw_ingredients (name, name_key, unit)
SELECT seed.name, seed.name_key, seed.unit FROM (
    SELECT 'Đường' AS name, SHA2('đường', 256) AS name_key, 'kg' AS unit
    UNION ALL SELECT 'Đường vàng', SHA2('đường vàng', 256), 'kg'
    UNION ALL SELECT 'Đường trắng', SHA2('đường trắng', 256), 'kg'
    UNION ALL SELECT 'Đường đen', SHA2('đường đen', 256), 'kg'
    UNION ALL SELECT 'Hạt cà phê', SHA2('hạt cà phê', 256), 'kg'
    UNION ALL SELECT 'Sữa đặc', SHA2('sữa đặc', 256), 'hộp'
    UNION ALL SELECT 'Sữa tươi', SHA2('sữa tươi', 256), 'l'
    UNION ALL SELECT 'Sữa dừa', SHA2('sữa dừa', 256), 'l'
    UNION ALL SELECT 'Rich cao', SHA2('rich cao', 256), 'hộp'
    UNION ALL SELECT 'Rich lùn', SHA2('rich lùn', 256), 'hộp'
    UNION ALL SELECT 'Bột cacao', SHA2('bột cacao', 256), 'g'
    UNION ALL SELECT 'Bột whipping', SHA2('bột whipping', 256), 'g'
    UNION ALL SELECT 'Bột sữa', SHA2('bột sữa', 256), 'g'
    UNION ALL SELECT 'Matcha', SHA2('matcha', 256), 'g'
    UNION ALL SELECT 'Mật ong', SHA2('mật ong', 256), 'ml'
    UNION ALL SELECT 'Cốt dừa', SHA2('cốt dừa', 256), 'ml'
    UNION ALL SELECT 'Chanh', SHA2('chanh', 256), 'quả'
    UNION ALL SELECT 'Chanh dây tươi', SHA2('chanh dây tươi', 256), 'quả'
    UNION ALL SELECT 'Cam tươi', SHA2('cam tươi', 256), 'kg'
    UNION ALL SELECT 'Trà olong rang', SHA2('trà olong rang', 256), 'g'
    UNION ALL SELECT 'Trà Olong', SHA2('trà olong', 256), 'g'
    UNION ALL SELECT 'Trà lài olong', SHA2('trà lài olong', 256), 'g'
    UNION ALL SELECT 'Nước lọc', SHA2('nước lọc', 256), 'l'
    UNION ALL SELECT 'Muối', SHA2('muối', 256), 'g'
    UNION ALL SELECT 'Sữa chua', SHA2('sữa chua', 256), 'hộp'
    UNION ALL SELECT 'Khoai tây', SHA2('khoai tây', 256), 'kg'
    UNION ALL SELECT 'Trứng', SHA2('trứng', 256), 'quả'
    UNION ALL SELECT 'Tương ớt', SHA2('tương ớt', 256), 'chai'
    UNION ALL SELECT 'Mayonnaise', SHA2('mayonnaise', 256), 'chai'
    UNION ALL SELECT 'Mì tôm', SHA2('mì tôm', 256), 'gói'
) AS seed WHERE NOT EXISTS (SELECT 1 FROM cafe_raw_ingredients);
