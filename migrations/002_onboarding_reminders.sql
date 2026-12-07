ALTER TABLE task ADD COLUMN remind_at BIGINT;
ALTER TABLE task ADD COLUMN reminder_telegram INTEGER NOT NULL DEFAULT 0;
ALTER TABLE task ADD COLUMN reminder_email INTEGER NOT NULL DEFAULT 0;
ALTER TABLE task ADD COLUMN reminder_revision INTEGER NOT NULL DEFAULT 0;
CREATE TABLE notification_preference (
 user_id VARCHAR(32) PRIMARY KEY REFERENCES app_user(id),
 telegram_paused INTEGER NOT NULL DEFAULT 0, email_paused INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE notification_delivery (
 id VARCHAR(32) PRIMARY KEY, user_id VARCHAR(32) NOT NULL REFERENCES app_user(id),
 task_id VARCHAR(32) NOT NULL REFERENCES task(id), reminder_revision INTEGER NOT NULL,
 channel VARCHAR(16) NOT NULL CHECK(channel IN ('telegram','email')), recipient VARCHAR(254) NOT NULL,
 scheduled_at BIGINT NOT NULL, next_attempt_at BIGINT NOT NULL,
 state VARCHAR(16) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
 lease_until BIGINT NOT NULL DEFAULT 0, lease_token VARCHAR(32),
 delivered_at BIGINT, last_error VARCHAR(64), created_at BIGINT NOT NULL,
 UNIQUE(task_id, reminder_revision, channel)
);
CREATE INDEX notification_due ON notification_delivery(state, next_attempt_at, lease_until);
CREATE INDEX notification_task ON notification_delivery(task_id, reminder_revision);
