CREATE TABLE IF NOT EXISTS enquiries (
 id BIGSERIAL PRIMARY KEY,
 reference VARCHAR(40) NOT NULL UNIQUE,
 customer_name VARCHAR(160) NOT NULL,
 phone VARCHAR(40) NOT NULL,
 delivery_area VARCHAR(160) NOT NULL,
 notes TEXT NOT NULL DEFAULT '',
 items JSONB NOT NULL,
 product_total NUMERIC(12,2) NOT NULL CHECK(product_total >= 0),
 status VARCHAR(30) NOT NULL DEFAULT 'new',
 created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS enquiries_created_at_idx ON enquiries(created_at DESC);
CREATE INDEX IF NOT EXISTS enquiries_status_idx ON enquiries(status);
