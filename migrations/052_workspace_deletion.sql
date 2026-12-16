ALTER TABLE workspaces ADD COLUMN purge_after DATETIME NULL;
ALTER TABLE workspaces ADD KEY ix_workspaces_purge_after (purge_after, id);

-- Public authentication buckets must survive deletion of the configured workspace.
ALTER TABLE rate_limits DROP FOREIGN KEY fk_rate_limits_workspace;
