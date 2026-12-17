DELETE older
FROM ezcontentbrowsebookmark older
INNER JOIN ezcontentbrowsebookmark newer ON newer.user_id = older.user_id
    AND newer.node_id = older.node_id
    AND newer.id > older.id;
-- ibexa:sql-statement-separator
ALTER TABLE ezcontentbrowsebookmark
    DROP INDEX ezcontentbrowsebookmark_user_location,
    ADD UNIQUE INDEX ezcontentbrowsebookmark_user_location_uidx (user_id, node_id);
