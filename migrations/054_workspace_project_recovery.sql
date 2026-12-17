CREATE TABLE IF NOT EXISTS workspace_deletion_project_moves (
    workspace_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    destination_workspace_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (workspace_id, project_id),
    CONSTRAINT fk_workspace_deletion_move_workspace FOREIGN KEY (workspace_id)
        REFERENCES workspaces (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
