-- Необязательная свободная категория цитаты (обновление с предыдущего релиза).
ALTER TABLE quotes ADD COLUMN category TEXT NOT NULL DEFAULT '' CHECK (length(category) <= 40);
ALTER TABLE quotes ADD COLUMN category_fold TEXT NOT NULL DEFAULT '';

CREATE INDEX idx_quotes_status_category_published ON quotes (status, category_fold, published_at DESC, id DESC);
CREATE INDEX idx_quotes_category_fold ON quotes (category_fold);
