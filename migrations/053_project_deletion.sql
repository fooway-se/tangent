ALTER TABLE projects ADD COLUMN purge_after DATETIME NULL;
ALTER TABLE projects ADD KEY ix_projects_purge_after (purge_after, workspace_id, id);
