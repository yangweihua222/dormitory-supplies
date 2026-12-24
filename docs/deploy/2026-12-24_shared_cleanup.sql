-- ============================================================
-- 国际学院前台系统 · 共享空间下线清理脚本
-- 目标库：120.46.2.212 上的 qiantai（MySQL 8.0.32）
-- 背景：个人中心「共享空间」删除，原位改为「值班日历」只读月历卡片
-- 说明：只删 shared_files 表与其迁移登记，不改动任何业务数据
-- 执行方式：用 Navicat 连上生产 qiantai 整段执行
-- ============================================================

SET NAMES utf8mb4;

-- 1) 删除共享空间附件表（含其外键、索引；表内为共享空间上传的文件，随功能一并下线）
DROP TABLE IF EXISTS `shared_files`;

-- 2) 删除对应的迁移登记，避免 migrations 表里残留已删除迁移的记录
DELETE FROM `migrations` WHERE `migration` = '2026_12_23_010000_create_shared_files_table';

-- 3) 执行后核验（可选）
-- SHOW TABLES LIKE 'shared_files';                          -- 应返回 0 行
-- SELECT COUNT(*) AS mig_cnt FROM migrations;              -- 应由 34 变为 33
-- SELECT migration FROM migrations ORDER BY id DESC LIMIT 4;
