DELETE FROM ibexa_content_bookmark
WHERE id NOT IN (
    SELECT MAX(id)
    FROM ibexa_content_bookmark
    GROUP BY user_id, node_id
);
-- ibexa:sql-statement-separator
DROP INDEX IF EXISTS ibexa_content_bookmark_user_location;
-- ibexa:sql-statement-separator
CREATE UNIQUE INDEX ibexa_content_bookmark_user_location_uidx ON ibexa_content_bookmark (user_id, node_id);
