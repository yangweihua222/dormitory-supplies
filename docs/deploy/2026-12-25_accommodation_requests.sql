-- 住宿两段式：新增「预操作单」表（仅执行一次）
-- 对应迁移：database/migrations/2026_12_25_020000_create_accommodation_requests_table.php
CREATE TABLE IF NOT EXISTS accommodation_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  type ENUM('checkin','transfer','checkout') NOT NULL COMMENT '预操作类型',
  accommodation_id BIGINT UNSIGNED NULL COMMENT '关联在住记录（预调宿/预退宿）',
  student_no VARCHAR(50) NOT NULL,
  name VARCHAR(50) NOT NULL,
  gender ENUM('male','female') NULL,
  from_room_id BIGINT UNSIGNED NULL COMMENT '原房间（预调宿/预退宿）',
  from_room_no VARCHAR(50) NULL,
  room_id BIGINT UNSIGNED NULL COMMENT '目标房间（预入住/预调宿）；预退宿时为原房间',
  room_no VARCHAR(50) NULL,
  bed_no TINYINT UNSIGNED NULL COMMENT '目标床位号',
  status ENUM('pending','processed') NOT NULL DEFAULT 'pending',
  processed_at TIMESTAMP NULL,
  processed_by BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_by_name VARCHAR(50) NULL,
  created_at TIMESTAMP NULL,
  updated_at TIMESTAMP NULL,
  INDEX idx_ar_status_type (status, type),
  INDEX idx_ar_student_no (student_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='住宿预操作单（房源管理创建，住宿办理执行）';

-- 登记迁移记录，避免后续重复建表
INSERT INTO migrations (migration, batch)
SELECT '2026_12_25_020000_create_accommodation_requests_table', COALESCE(MAX(batch), 0) + 1 FROM migrations
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_25_020000_create_accommodation_requests_table');
