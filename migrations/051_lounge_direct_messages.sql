CREATE TABLE IF NOT EXISTS dm_conversations (
    workspace_id BIGINT UNSIGNED NOT NULL,
    channel_id BIGINT UNSIGNED NOT NULL,
    user_one_id BIGINT UNSIGNED NOT NULL,
    user_two_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (workspace_id, channel_id),
    UNIQUE KEY uq_dm_conversations_pair (workspace_id, user_one_id, user_two_id),
    CONSTRAINT ck_dm_conversations_ordered_pair CHECK (user_one_id < user_two_id),
    CONSTRAINT fk_dm_conversations_channel FOREIGN KEY (workspace_id, channel_id)
        REFERENCES channels (workspace_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_dm_conversations_user_one FOREIGN KEY (workspace_id, user_one_id)
        REFERENCES users (workspace_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_dm_conversations_user_two FOREIGN KEY (workspace_id, user_two_id)
        REFERENCES users (workspace_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
