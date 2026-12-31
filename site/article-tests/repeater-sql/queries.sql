-- Events with a session on 3 November 2026 at 18:00 or later: the 20 newest. Each query runs 3 times; the profile lists the times.
-- Run it before and after indexes.sql.
SET profiling = 1;

-- 1. Two LIKE conditions, as WP_Query writes them. Also returns events whose date and time are on different rows.
SELECT p.ID FROM wp_posts p JOIN wp_postmeta d ON d.post_id = p.ID JOIN wp_postmeta t ON t.post_id = p.ID WHERE p.post_type = 'event' AND p.post_status = 'publish' AND d.meta_key LIKE 'sessions_%_date' AND d.meta_value = '20261103' AND t.meta_key LIKE 'sessions_%_time' AND t.meta_value >= '18:00:00' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
SELECT p.ID FROM wp_posts p JOIN wp_postmeta d ON d.post_id = p.ID JOIN wp_postmeta t ON t.post_id = p.ID WHERE p.post_type = 'event' AND p.post_status = 'publish' AND d.meta_key LIKE 'sessions_%_date' AND d.meta_value = '20261103' AND t.meta_key LIKE 'sessions_%_time' AND t.meta_value >= '18:00:00' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
SELECT p.ID FROM wp_posts p JOIN wp_postmeta d ON d.post_id = p.ID JOIN wp_postmeta t ON t.post_id = p.ID WHERE p.post_type = 'event' AND p.post_status = 'publish' AND d.meta_key LIKE 'sessions_%_date' AND d.meta_value = '20261103' AND t.meta_key LIKE 'sessions_%_time' AND t.meta_value >= '18:00:00' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;

-- 2. The same row, and every key by name.
SELECT p.ID FROM wp_posts p JOIN wp_postmeta d ON d.post_id = p.ID JOIN wp_postmeta t ON t.post_id = p.ID AND t.meta_key = REPLACE(d.meta_key, '_date', '_time') WHERE p.post_type = 'event' AND p.post_status = 'publish' AND d.meta_key IN ('sessions_0_date', 'sessions_1_date', 'sessions_2_date', 'sessions_3_date', 'sessions_4_date') AND d.meta_value = '20261103' AND t.meta_value >= '18:00:00' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
SELECT p.ID FROM wp_posts p JOIN wp_postmeta d ON d.post_id = p.ID JOIN wp_postmeta t ON t.post_id = p.ID AND t.meta_key = REPLACE(d.meta_key, '_date', '_time') WHERE p.post_type = 'event' AND p.post_status = 'publish' AND d.meta_key IN ('sessions_0_date', 'sessions_1_date', 'sessions_2_date', 'sessions_3_date', 'sessions_4_date') AND d.meta_value = '20261103' AND t.meta_value >= '18:00:00' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
SELECT p.ID FROM wp_posts p JOIN wp_postmeta d ON d.post_id = p.ID JOIN wp_postmeta t ON t.post_id = p.ID AND t.meta_key = REPLACE(d.meta_key, '_date', '_time') WHERE p.post_type = 'event' AND p.post_status = 'publish' AND d.meta_key IN ('sessions_0_date', 'sessions_1_date', 'sessions_2_date', 'sessions_3_date', 'sessions_4_date') AND d.meta_value = '20261103' AND t.meta_value >= '18:00:00' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;

-- 3. A table with one row for each session.
SELECT p.ID FROM wp_posts p JOIN event_sessions s ON s.post_id = p.ID WHERE p.post_type = 'event' AND p.post_status = 'publish' AND s.starts_at >= '2026-11-03 18:00:00' AND s.starts_at < '2026-11-04' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
SELECT p.ID FROM wp_posts p JOIN event_sessions s ON s.post_id = p.ID WHERE p.post_type = 'event' AND p.post_status = 'publish' AND s.starts_at >= '2026-11-03 18:00:00' AND s.starts_at < '2026-11-04' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;
SELECT p.ID FROM wp_posts p JOIN event_sessions s ON s.post_id = p.ID WHERE p.post_type = 'event' AND p.post_status = 'publish' AND s.starts_at >= '2026-11-03 18:00:00' AND s.starts_at < '2026-11-04' GROUP BY p.ID ORDER BY p.post_date DESC LIMIT 20;

SHOW PROFILES;

-- How many events each one finds: 1181, 475 and 475.
SELECT COUNT(DISTINCT d.post_id) AS two_likes FROM wp_postmeta d JOIN wp_postmeta t ON t.post_id = d.post_id WHERE d.meta_key LIKE 'sessions_%_date' AND d.meta_value = '20261103' AND t.meta_key LIKE 'sessions_%_time' AND t.meta_value >= '18:00:00';
SELECT COUNT(DISTINCT d.post_id) AS same_row FROM wp_postmeta d JOIN wp_postmeta t ON t.post_id = d.post_id AND t.meta_key = REPLACE(d.meta_key, '_date', '_time') WHERE d.meta_key IN ('sessions_0_date', 'sessions_1_date', 'sessions_2_date', 'sessions_3_date', 'sessions_4_date') AND d.meta_value = '20261103' AND t.meta_value >= '18:00:00';
SELECT COUNT(DISTINCT post_id) AS own_table FROM event_sessions WHERE starts_at >= '2026-11-03 18:00:00' AND starts_at < '2026-11-04';
