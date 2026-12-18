DELETE FROM ezcontentbrowsebookmark
WHERE id NOT IN (
    SELECT MAX(id)
    FROM ezcontentbrowsebookmark
    GROUP BY user_id, node_id
);
-- ibexa:sql-statement-separator
CREATE UNIQUE INDEX ezcontentbrowsebookmark_user_location_uidx ON ezcontentbrowsebookmark (user_id, node_id);
-- ibexa:sql-statement-separator
DROP INDEX IF EXISTS ezcontentbrowsebookmark_user_location;
