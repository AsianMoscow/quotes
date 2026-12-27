-- Общие для процессов счётчики лимитов (фиксированное окно).
CREATE TABLE rate_limits (
    bucket TEXT NOT NULL,
    action TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    count INTEGER NOT NULL CHECK (count >= 0),
    PRIMARY KEY (bucket, action)
) WITHOUT ROWID;

CREATE INDEX idx_rate_limits_action_window ON rate_limits (action, window_start);
