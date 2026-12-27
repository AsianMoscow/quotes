-- Лайки, жалобы и история решений модерации.
CREATE TABLE likes (
    id INTEGER PRIMARY KEY,
    quote INTEGER NOT NULL REFERENCES quotes(id) ON DELETE CASCADE,
    guest_hash TEXT NOT NULL,
    created_at TEXT NOT NULL,
    UNIQUE (quote, guest_hash)
);

CREATE INDEX idx_likes_quote ON likes (quote);

CREATE TABLE reports (
    id INTEGER PRIMARY KEY,
    quote INTEGER NOT NULL REFERENCES quotes(id) ON DELETE CASCADE,
    round INTEGER NOT NULL CHECK (round >= 1),
    guest_hash TEXT NOT NULL,
    reason TEXT NOT NULL CHECK (reason IN ('spam', 'private', 'abuse', 'other')),
    created_at TEXT NOT NULL,
    UNIQUE (quote, round, guest_hash)
);

CREATE INDEX idx_reports_quote_round ON reports (quote, round);
CREATE INDEX idx_reports_quote_round_created ON reports (quote, round, created_at);

CREATE TABLE decisions (
    id INTEGER PRIMARY KEY,
    quote INTEGER NOT NULL REFERENCES quotes(id) ON DELETE CASCADE,
    round INTEGER NOT NULL CHECK (round >= 1),
    actor INTEGER NOT NULL REFERENCES admins(id),
    timestamp TEXT NOT NULL,
    before_status TEXT NOT NULL CHECK (before_status IN ('public', 'review', 'hidden')),
    after_status TEXT NOT NULL CHECK (after_status IN ('public', 'review', 'hidden')),
    note TEXT NOT NULL CHECK (length(note) BETWEEN 1 AND 500)
);

CREATE INDEX idx_decisions_quote ON decisions (quote, timestamp DESC, id DESC);
CREATE INDEX idx_decisions_actor ON decisions (actor);
