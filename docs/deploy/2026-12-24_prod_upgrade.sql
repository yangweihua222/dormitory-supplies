-- ============================================================
-- 国际学院前台系统 · 2026-12-24 生产库升级脚本
-- 目标库：120.46.2.212 上的 qiantai（MySQL 8.0.32 / utf8mb4_0900_ai_ci）
-- 执行方式：用 Navicat 连上 qiantai 后整段执行，或逐条执行
-- 说明：本脚本只做「建表 + 补迁移记录 + 菜单改名」，不改动任何业务数据
-- 【2026-12-24 补充】共享空间已下线，本脚本中的 shared_files 建表与迁移登记
--   已被 docs/deploy/2026-12-24_shared_cleanup.sql 撤销，请勿再单独重跑第 2、3 步
-- ============================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------
-- 1) 菜单改名：工作记录 -> 工作日志（key 不变，仍是 work-record）
--    生产 menus.id=26 当前 label='工作记录'
-- ------------------------------------------------------------
UPDATE `menus` SET `label` = '工作日志'
WHERE `key` = 'work-record' AND `label` = '工作记录';

-- ------------------------------------------------------------
-- 2) 新建「共享空间」附件表 shared_files
--    对应迁移：2026_12_23_010000_create_shared_files_table.php
--    生产库目前无此表，必须执行
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `shared_files` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uploader_id` bigint unsigned DEFAULT NULL COMMENT '上传人',
  `title` varchar(150) NOT NULL COMMENT '展示标题',
  `original_name` varchar(255) NOT NULL COMMENT '原始文件名',
  `file_type` varchar(20) NOT NULL COMMENT 'image/video/document/archive',
  `mime_type` varchar(120) DEFAULT NULL COMMENT 'MIME 类型',
  `size` bigint unsigned NOT NULL DEFAULT '0' COMMENT '字节大小',
  `path` varchar(255) NOT NULL COMMENT '相对存储路径',
  `description` varchar(500) DEFAULT NULL COMMENT '备注说明',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `shared_files_created_at_index` (`created_at`),
  KEY `shared_files_uploader_id_index` (`uploader_id`),
  CONSTRAINT `shared_files_uploader_id_foreign`
    FOREIGN KEY (`uploader_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='共享空间文件';

-- ------------------------------------------------------------
-- 3) 补登记 4 条迁移记录，避免以后执行 php artisan migrate 时重复建表/加列
--    注意：以下 3 组 ALTER 字段在生产库「已存在」，无需再执行 DDL：
--      - env_cleanings: cleaning_company, cleaning_count, amount, disinfection_area, disinfection_content
--      - personal_summaries: photo_type
--      - visitor_records: id_card_photo
--    当前 production migrations 最大 batch = 3，这里统一用 batch = 4
-- ------------------------------------------------------------
INSERT IGNORE INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_22_010000_add_details_to_env_cleanings_table', 4),
  ('2026_12_22_020000_add_photo_type_to_personal_summaries_table', 4),
  ('2026_12_22_030000_add_id_card_photo_to_visitor_records_table', 4),
  ('2026_12_23_010000_create_shared_files_table', 4);

-- ------------------------------------------------------------
-- 4) 执行后核验（可选）
-- ------------------------------------------------------------
-- SELECT id, label FROM menus WHERE `key` = 'work-record';        -- 应为「工作日志」
-- SHOW TABLES LIKE 'shared_files';                                -- 应返回 1 行
-- SELECT migration FROM migrations ORDER BY id DESC LIMIT 4;      -- 应看到上面 4 条
-- SELECT COUNT(*) FROM migrations;                                -- 应为 34
