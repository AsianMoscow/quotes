-- Ядро: администраторы и цитаты.
CREATE TABLE admins (
    id INTEGER PRIMARY KEY,
    login TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL,
    active INTEGER NOT NULL DEFAULT 1 CHECK (active IN (0, 1)),
    created_at TEXT NOT NULL
);

CREATE TABLE quotes (
    id INTEGER PRIMARY KEY,
    body TEXT NOT NULL CHECK (length(body) BETWEEN 1 AND 3000),
    body_fold TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT '' CHECK (length(source) <= 120),
    source_fold TEXT NOT NULL DEFAULT '',
    published_at TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'public' CHECK (status IN ('public', 'review', 'hidden')),
    round INTEGER NOT NULL DEFAULT 1 CHECK (round >= 1),
    submission_id TEXT NOT NULL UNIQUE
);

CREATE INDEX idx_quotes_status_published ON quotes (status, published_at DESC, id DESC);
