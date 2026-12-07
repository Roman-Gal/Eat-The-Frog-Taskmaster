ALTER TABLE telegram_link ADD COLUMN approved_at BIGINT;
ALTER TABLE telegram_link ADD COLUMN browser_code VARCHAR(4);
CREATE TABLE telegram_browser_login (
 token_hash VARCHAR(64) PRIMARY KEY, browser_code VARCHAR(4) NOT NULL,
 telegram_id VARCHAR(32), user_id VARCHAR(32) REFERENCES app_user(id), credential_version INTEGER,
 expires_at BIGINT NOT NULL, approved_at BIGINT, consumed_at BIGINT
);
CREATE TABLE telegram_bot_update (
 update_id BIGINT PRIMARY KEY, created_at BIGINT NOT NULL
);
CREATE INDEX telegram_bot_update_created ON telegram_bot_update(created_at);
