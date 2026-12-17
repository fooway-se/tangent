DELETE events
FROM inbox_events events
INNER JOIN issues ON issues.workspace_id = events.workspace_id AND issues.id = events.issue_id
WHERE issues.deleted_at IS NOT NULL;

DELETE FROM issues WHERE deleted_at IS NOT NULL;
