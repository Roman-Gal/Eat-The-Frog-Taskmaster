CREATE TABLE task_series (
 id VARCHAR(32) PRIMARY KEY, board_id VARCHAR(32) NOT NULL REFERENCES board(id),
 frequency VARCHAR(12) NOT NULL CHECK(frequency IN ('daily','weekly','monthly','yearly')),
 anchor_local VARCHAR(16) NOT NULL, timezone VARCHAR(64) NOT NULL, template_json TEXT NOT NULL,
 next_index INTEGER NOT NULL, next_occurrence_at BIGINT NOT NULL, next_generate_at BIGINT NOT NULL,
 active INTEGER NOT NULL DEFAULT 1, version INTEGER NOT NULL DEFAULT 1, created_at BIGINT NOT NULL
);
CREATE INDEX series_due ON task_series(active, next_generate_at);
ALTER TABLE task ADD COLUMN series_id VARCHAR(32) REFERENCES task_series(id);
ALTER TABLE task ADD COLUMN occurrence_at BIGINT;
CREATE UNIQUE INDEX task_occurrence ON task(series_id, occurrence_at) WHERE series_id IS NOT NULL;
