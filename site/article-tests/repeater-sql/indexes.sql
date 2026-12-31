-- The kind of indexes that performance plugins add.
ALTER TABLE wp_postmeta ADD KEY post_key (post_id, meta_key(100), meta_id), ADD KEY key_value (meta_key(100), meta_value(32), post_id);
ANALYZE TABLE wp_postmeta;
