-- Events with a "sessions" repeater (date, time, room), stored the way ACF stores it. MariaDB (uses its sequence tables).
CREATE TABLE wp_posts (ID bigint unsigned NOT NULL PRIMARY KEY, post_date datetime NOT NULL, post_type varchar(20) NOT NULL, post_status varchar(20) NOT NULL, KEY type_status_date (post_type, post_status, post_date, ID));
CREATE TABLE wp_postmeta (meta_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_id bigint unsigned NOT NULL DEFAULT 0, meta_key varchar(255), meta_value longtext, KEY post_id (post_id), KEY meta_key (meta_key(191))) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;
CREATE TABLE event_sessions (post_id bigint unsigned NOT NULL, row_no smallint unsigned NOT NULL, starts_at datetime NOT NULL, room varchar(50) NOT NULL, PRIMARY KEY (post_id, row_no), KEY starts_at (starts_at, post_id));
INSERT INTO wp_posts SELECT seq, '2025-01-01' + INTERVAL seq MINUTE, 'event', 'publish' FROM seq_1_to_100000;
-- Five sessions for each event: a date in 2026 and a start time between 10:00 and 21:30.
INSERT INTO event_sessions SELECT p.seq, r.seq, '2026-01-01' + INTERVAL FLOOR(RAND(1) * 365) DAY + INTERVAL 600 + 30 * FLOOR(RAND(2) * 24) MINUTE, ELT(1 + FLOOR(RAND(3) * 3), 'Main stage', 'Cellar', 'Yard') FROM seq_1_to_100000 p JOIN seq_0_to_4 r;
-- The same sessions as ACF writes them: a value row and a field key row for every sub-field.
INSERT INTO wp_postmeta (post_id, meta_key, meta_value)
SELECT s.post_id, CONCAT(IF(k.seq = 1, '_', ''), 'sessions_', s.row_no, '_', ELT(f.seq, 'date', 'time', 'room')),
  IF(k.seq = 1, CONCAT('field_', ELT(f.seq, 'date', 'time', 'room')), ELT(f.seq, DATE_FORMAT(s.starts_at, '%Y%m%d'), TIME_FORMAT(TIME(s.starts_at), '%H:%i:%s'), s.room))
FROM event_sessions s JOIN seq_1_to_3 f JOIN seq_0_to_1 k ORDER BY s.post_id, s.row_no;
-- The repeater's own two rows, and 17 other fields: 66 rows for each event in total.
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT ID, 'sessions', '5' FROM wp_posts;
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT ID, '_sessions', 'field_sessions' FROM wp_posts;
INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT p.ID, CONCAT(IF(k.seq = 1, '_', ''), 'field_', f.seq), IF(k.seq = 1, CONCAT('field_', f.seq), FLOOR(RAND(4) * 10000)) FROM wp_posts p JOIN seq_1_to_17 f JOIN seq_0_to_1 k;
ANALYZE TABLE wp_posts, wp_postmeta, event_sessions;
