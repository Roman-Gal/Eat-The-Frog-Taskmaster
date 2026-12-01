CREATE TABLE app_user (
 id VARCHAR(32) PRIMARY KEY, email VARCHAR(254) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, timezone VARCHAR(64) NOT NULL,
 email_verified_at BIGINT, created_at BIGINT NOT NULL, credential_version INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE workspace (
 id VARCHAR(32) PRIMARY KEY, owner_id VARCHAR(32) NOT NULL REFERENCES app_user(id), name VARCHAR(120) NOT NULL
);
CREATE INDEX workspace_owner ON workspace(owner_id);
CREATE TABLE board (
 id VARCHAR(32) PRIMARY KEY, workspace_id VARCHAR(32) NOT NULL REFERENCES workspace(id),
 title VARCHAR(120) NOT NULL, revision INTEGER NOT NULL DEFAULT 1, created_at BIGINT NOT NULL
);
CREATE TABLE board_column (
 id VARCHAR(32) PRIMARY KEY, board_id VARCHAR(32) NOT NULL REFERENCES board(id),
 title VARCHAR(80) NOT NULL, position INTEGER NOT NULL, UNIQUE(id, board_id)
);
CREATE INDEX board_workspace ON board(workspace_id, created_at);
CREATE INDEX column_board ON board_column(board_id, position);
CREATE TABLE task (
 id VARCHAR(32) PRIMARY KEY, board_id VARCHAR(32) NOT NULL REFERENCES board(id), column_id VARCHAR(32) NOT NULL,
 title VARCHAR(240) NOT NULL, description TEXT NOT NULL, priority VARCHAR(12) NOT NULL CHECK(priority IN ('low','normal','high')),
 due_at BIGINT, checklist TEXT NOT NULL, position INTEGER NOT NULL, version INTEGER NOT NULL DEFAULT 1,
 archived_at BIGINT, created_at BIGINT NOT NULL,
 FOREIGN KEY(column_id, board_id) REFERENCES board_column(id, board_id)
);
CREATE INDEX task_board ON task(board_id, archived_at, column_id, position);
CREATE TABLE auth_token (
 token_hash VARCHAR(64) PRIMARY KEY, user_id VARCHAR(32) NOT NULL REFERENCES app_user(id),
 purpose VARCHAR(16) NOT NULL, expires_at BIGINT NOT NULL, used_at BIGINT
);
CREATE INDEX auth_token_user ON auth_token(user_id, purpose);
CREATE TABLE access_token (
 token_hash VARCHAR(64) PRIMARY KEY, user_id VARCHAR(32) NOT NULL REFERENCES app_user(id), expires_at BIGINT NOT NULL
);
CREATE TABLE external_identity (
 id VARCHAR(32) PRIMARY KEY, user_id VARCHAR(32) NOT NULL REFERENCES app_user(id),
 provider VARCHAR(16) NOT NULL, provider_user_id VARCHAR(32) NOT NULL,
 UNIQUE(provider, provider_user_id), UNIQUE(user_id, provider)
);
CREATE TABLE telegram_link (
 token_hash VARCHAR(64) PRIMARY KEY, user_id VARCHAR(32) NOT NULL REFERENCES app_user(id),
 telegram_id VARCHAR(32), telegram_name VARCHAR(120), expires_at BIGINT NOT NULL, consumed_at BIGINT
);
CREATE TABLE rate_limit (
 bucket VARCHAR(64) PRIMARY KEY, hits INTEGER NOT NULL, resets_at BIGINT NOT NULL
);
CREATE TABLE mail_outbox (
 id VARCHAR(32) PRIMARY KEY, recipient VARCHAR(254) NOT NULL, subject VARCHAR(200) NOT NULL,
 body TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, available_at BIGINT NOT NULL,
 delivered_at BIGINT, lease_until BIGINT NOT NULL DEFAULT 0
);
