-- Ekhaya Scents operational controls: configurable delivery, stock holds, owner access and wholesale resellers.
-- Apply to the isolated staging branch only after review. No shipping rates are seeded:
-- the owner must configure actual delivery and collection prices before checkout can be enabled.

CREATE TABLE IF NOT EXISTS store_admin_users (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL UNIQUE REFERENCES store_customers(id) ON DELETE RESTRICT,
  role TEXT NOT NULL CHECK (role IN ('owner','admin','support')),
  status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_shipping_methods (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code TEXT NOT NULL UNIQUE,
  label TEXT NOT NULL,
  service_type TEXT NOT NULL CHECK (service_type IN ('delivery','collection')),
  amount_cents BIGINT NOT NULL CHECK (amount_cents >= 0),
  estimated_min_days INTEGER CHECK (estimated_min_days IS NULL OR estimated_min_days >= 0),
  estimated_max_days INTEGER CHECK (estimated_max_days IS NULL OR estimated_max_days >= estimated_min_days),
  is_active BOOLEAN NOT NULL DEFAULT FALSE,
  sort_order INTEGER NOT NULL DEFAULT 100,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS store_shipping_methods_active_idx ON store_shipping_methods(is_active,sort_order);

CREATE TABLE IF NOT EXISTS store_inventory_reservations (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  order_id BIGINT NOT NULL REFERENCES store_orders(id) ON DELETE RESTRICT,
  variant_id BIGINT NOT NULL REFERENCES store_product_variants(id) ON DELETE RESTRICT,
  quantity INTEGER NOT NULL CHECK (quantity > 0),
  expires_at TIMESTAMPTZ NOT NULL,
  released_at TIMESTAMPTZ,
  converted_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE(order_id,variant_id)
);
CREATE INDEX IF NOT EXISTS store_inventory_reservations_live_idx
  ON store_inventory_reservations(variant_id,expires_at)
  WHERE released_at IS NULL AND converted_at IS NULL;

CREATE TABLE IF NOT EXISTS store_wholesale_resellers (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  customer_id BIGINT NOT NULL UNIQUE REFERENCES store_customers(id) ON DELETE RESTRICT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','suspended')),
  business_name TEXT,
  business_registration TEXT,
  approved_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_wholesale_prices (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  reseller_id BIGINT NOT NULL REFERENCES store_wholesale_resellers(id) ON DELETE CASCADE,
  variant_id BIGINT NOT NULL REFERENCES store_product_variants(id) ON DELETE RESTRICT,
  price_cents BIGINT NOT NULL CHECK (price_cents >= 0),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  UNIQUE(reseller_id,variant_id)
);

CREATE TABLE IF NOT EXISTS store_wholesale_order_requests (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  reseller_id BIGINT NOT NULL REFERENCES store_wholesale_resellers(id) ON DELETE RESTRICT,
  status TEXT NOT NULL DEFAULT 'submitted' CHECK (status IN ('submitted','under_review','approved','rejected','fulfilled','cancelled')),
  customer_note TEXT,
  owner_note TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS store_wholesale_order_request_items (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  request_id BIGINT NOT NULL REFERENCES store_wholesale_order_requests(id) ON DELETE CASCADE,
  variant_id BIGINT NOT NULL REFERENCES store_product_variants(id) ON DELETE RESTRICT,
  quantity INTEGER NOT NULL CHECK (quantity > 0),
  quoted_unit_price_cents BIGINT CHECK (quoted_unit_price_cents IS NULL OR quoted_unit_price_cents >= 0)
);
CREATE INDEX IF NOT EXISTS store_wholesale_requests_status_idx ON store_wholesale_order_requests(status,created_at DESC);
