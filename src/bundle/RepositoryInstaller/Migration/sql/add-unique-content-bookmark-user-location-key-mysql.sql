DELETE older
FROM ibexa_content_bookmark older
INNER JOIN ibexa_content_bookmark newer ON newer.user_id = older.user_id
    AND newer.node_id = older.node_id
    AND newer.id > older.id;
-- ibexa:sql-statement-separator
ALTER TABLE ibexa_content_bookmark
    ADD UNIQUE INDEX ibexa_content_bookmark_user_location_uidx (user_id, node_id),
    DROP INDEX ibexa_content_bookmark_user_location;
