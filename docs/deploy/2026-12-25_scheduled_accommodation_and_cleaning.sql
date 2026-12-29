-- 退宿/调宿计划任务化 + 房间保洁拍照闭环（2026-12-25）
-- 仅新增字段与索引，不回填历史数据（历史已退宿房间与一直空房不触发待保洁图标）
-- 执行前请备份；MySQL 5.7 / 8.0 兼容

ALTER TABLE `accommodations`
  ADD COLUMN `checkout_finalized_at` datetime NULL COMMENT '退宿办结时间（定时任务或人工办理，幂等标记）' AFTER `check_out_at`,
  ADD COLUMN `planned_transfer_at` date NULL COMMENT '计划调宿日期' AFTER `checkout_finalized_at`,
  ADD COLUMN `planned_room_id` bigint unsigned NULL COMMENT '计划调宿目标房间' AFTER `planned_transfer_at`,
  ADD COLUMN `planned_bed_no` int unsigned NULL COMMENT '计划调宿目标床位' AFTER `planned_room_id`,
  ADD COLUMN `transfer_finalized_at` datetime NULL COMMENT '计划调宿办结时间（幂等标记）' AFTER `planned_bed_no`,
  ADD INDEX `accommodations_checkout_finalized_at_index` (`checkout_finalized_at`),
  ADD INDEX `accommodations_planned_transfer_at_index` (`planned_transfer_at`);

ALTER TABLE `rooms`
  ADD COLUMN `last_vacated_at` datetime NULL COMMENT '最近一次全员退宿腾空时间（触发待保洁）';

ALTER TABLE `room_cleanings`
  ADD COLUMN `room_id` bigint unsigned NULL COMMENT '关联房源 id（拍照网图保洁）' AFTER `room_no`,
  ADD COLUMN `photos` json NULL COMMENT '保洁拍照文件名列表' AFTER `room_id`,
  ADD INDEX `room_cleanings_room_id_index` (`room_id`);

-- 定时任务是 Laravel 调度命令，需在 212 服务器 crontab 已配置 schedule:run 的前提下自动生效：
--   qiantai:execute-scheduled-accommodations  每日 06:30
-- 手动试跑：php artisan qiantai:execute-scheduled-accommodations
