ALTER TABLE board_column ADD COLUMN system_key VARCHAR(16) CHECK(system_key IN ('new','done','failed'));
CREATE UNIQUE INDEX column_system_key ON board_column(board_id, system_key) WHERE system_key IS NOT NULL;
ALTER TABLE task ADD COLUMN reminder_repeat_minutes INTEGER NOT NULL DEFAULT 0 CHECK(reminder_repeat_minutes IN (0,5,15,30,60));
ALTER TABLE notification_delivery ADD COLUMN delivery_count INTEGER NOT NULL DEFAULT 0;
