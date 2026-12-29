-- 入室安全检查：新增「房间卫生」5 项评分等级与综合等级字段（仅执行一次）
-- 对应迁移：database/migrations/2026_12_25_010000_add_hygiene_fields_to_safety_checks_table.php
ALTER TABLE safety_checks
  ADD COLUMN hygiene_items JSON NULL COMMENT '房间卫生5项评分等级（key=>excellent/good/pass/fail）' AFTER rectify_measure,
  ADD COLUMN hygiene_grade VARCHAR(20) NULL COMMENT '房间卫生综合等级（5项分值求平均后四舍五入）' AFTER hygiene_items;

-- 登记迁移记录，避免后续全量 migrate 重复加列
INSERT INTO migrations (migration, batch)
SELECT '2026_12_25_010000_add_hygiene_fields_to_safety_checks_table', COALESCE(MAX(batch), 0) + 1 FROM migrations;
